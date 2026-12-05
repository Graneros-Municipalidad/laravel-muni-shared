<?php

namespace Muni\Shared\Privacidad\Console;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as Cache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Privacidad\Bitacora;
use Muni\Shared\Privacidad\InmutabilidadEnBaseDeDatos;
use Throwable;

/**
 * Repara las anonimizaciones hechas antes de que la frontera de
 * `Bitacora::desvincular()` se fijara al empezar la transacción.
 *
 * Dejaron dos rastros que vuelven a enlazar a una persona con su grupo de filas
 * huérfanas:
 *
 * 1. Evidencias (`retencion.aplicada`, `supresion.aplicada`) con la referencia
 *    de grupo puesta: si el reloj cruzaba un segundo entre anonimizar() y
 *    desvincular(), la evidencia caía en la «historia previa». Esa fila lleva
 *    la hora exacta de la anonimización, la misma de `personas.updated_at`.
 *    Se le suelta la referencia a ella y a todo lo de su grupo escrito desde
 *    ese segundo, que es lo que la ventana correcta habría dejado afuera.
 * 2. Marcas finas en filas agrupadas: `updated_at` y `resuelta_en` con la hora
 *    de la anonimización. Se truncan al día; el día es el hecho auditable.
 *
 * Lo que se trunca es lo que la anonimización TOCÓ, y la pregunta se hace
 * sobre la marca, no sobre `created_at`: una fila agrupada puede recibir
 * marcas finas después (una solicitud que se resuelve tres meses más tarde) o
 * tener marcas de antes (un hecho de negocio de otro día), y ninguna de las
 * dos es rastro de la anonimización. La ventana es la de la anonimización: el
 * día de su frontera, hasta la frontera misma.
 *
 * LA FRONTERA SE PUEDE RECONSTRUIR. El grupo de una anonimización se
 * reconoce por su evidencia, pero hay un caso en que la evidencia no está: si
 * el reloj cruzó un segundo entre `acoger()` y el registro de la evidencia,
 * esa evidencia nació dentro de la ventana, `desvincular()` la barrió y la
 * dejó sin `titular_ref`. El grupo queda entonces sin frontera, y sin frontera
 * la fila se saltaba entera con su sello exacto —la misma hora que queda en
 * `personas.updated_at`—, que es justo la correlación que la 1.27.1 vino a
 * cortar. La frontera se recupera por el vínculo que la propia evidencia
 * dejó: `datos->solicitud_id` dice qué solicitud resolvió, y esa solicitud
 * conserva el `titular_ref` de su grupo. Ver `fronterasReconstruidas()`.
 *
 * `created_at` y `ocurrido_en` no se tocan: son evidencia, y `ocurrido_en` la
 * protege el trigger. `personas.updated_at` tampoco: vive en el esquema del
 * consumidor, que este paquete no conoce; por eso solo se cuentan las
 * anonimizaciones registradas, para que cada sistema sepa si tiene que truncar
 * las suyas.
 *
 * Igual que `privacidad:cifrar-texto-libre`: sin `--ejecutar` solo simula y
 * cuenta, y es idempotente —una segunda corrida no encuentra nada—. La salida
 * son solo conteos: una referencia o un id en el log del despliegue sería
 * justo el enlace que esto existe para cortar.
 *
 * `--ejecutar` toma un candado, como `privacidad:cifrar-texto-libre`: mientras
 * repara, el trigger de inmutabilidad de la bitácora está quitado, y dos
 * corridas a la vez podrían volver a ponerlo una mientras la otra todavía lo
 * necesita quitado, o dejar la bitácora sin guardia más tiempo del necesario.
 *
 * El guardia que se quita es el de `privacidad_bitacora` y solo ese —soltar la
 * referencia de grupo es la única escritura que el trigger prohíbe, y la
 * única que este comando hace a través de él—, y se repone en un `try/catch`
 * propio: si la reposición falla, la bitácora legal no puede quedar sin
 * guardia en silencio, así que el comando lo dice fuerte y sale con error.
 */
class RepararAnonimizacionesCommand extends Command
{
    protected $signature = 'privacidad:reparar-anonimizaciones {--ejecutar : Aplica la reparación de verdad}';

    protected $description = 'Saca del grupo las evidencias de anonimización con referencia filtrada y trunca al día las marcas finas de lo agrupado';

    /** Nombre del candado que impide dos corridas `--ejecutar` a la vez. */
    public const CANDADO = 'privacidad:reparar-anonimizaciones';

    /** Vencimiento del candado: libera solo si el proceso muere sin soltarlo. */
    private const CANDADO_SEGUNDOS = 3600;

    /** @var list<string> */
    private const EVIDENCIAS = ['retencion.aplicada', 'supresion.aplicada'];

    /**
     * La única tabla cuyo guardia hay que quitar: soltar la referencia de
     * grupo es un cambio de un valor a NULL, y el trigger lo prohíbe (la
     * referencia se escribe una sola vez y no se borra).
     *
     * `privacidad_textos` NO entra acá: este comando no escribe en esa tabla,
     * así que su guardia no tiene por qué caerse ni un segundo.
     */
    private const TABLA_CON_GUARDIA = 'privacidad_bitacora';

    /**
     * Cuántas veces se intenta reponer el guardia antes de rendirse.
     *
     * Un fallo transitorio —una conexión que se cae, un deadlock— no puede
     * dejar la bitácora legal sin guardia: se reintenta y, si aun así no se
     * repone, el comando avisa y sale con error.
     */
    private const INTENTOS_GUARDIA = 3;

    /**
     * Marcas que este comando sí puede reparar de versiones anteriores.
     *
     * Se comparan con la FRONTERA de la anonimización, no con `created_at`:
     * solo se trunca lo que la anonimización rozó. Aun así la lista es corta,
     * porque `Bitacora::MARCAS_FINAS` incluye marcas que la anonimización
     * nunca estampó (`revocado_en`, `levantado_en`, `entregado_en`): no hay
     * nada histórico que reparar en ellas, y truncarlas sería bajar al día la
     * hora real de revocaciones y entregas legítimas de meses atrás.
     *
     * @var list<string>
     */
    private const MARCAS_REPARABLES = ['updated_at', 'resuelta_en'];

    public function handle(Bitacora $bitacora, Cache $cache): int
    {
        $ejecutar = (bool) $this->option('ejecutar');

        if (! $ejecutar) {
            $this->warn('Modo simulación: no se modificará ninguna fila. Usar --ejecutar para reparar.');

            return $this->reparar($bitacora, ejecutar: false);
        }

        // Candado solo en el camino que escribe: la simulación no quita el
        // guardia y siempre se puede mirar. Se toma ANTES de contar, para que
        // lo contado sea lo que se aplica. `store()` devuelve el Repository,
        // que NO es LockProvider: quien sabe de candados es el store de abajo.
        $store = $cache->store()->getStore();
        $candado = $store instanceof LockProvider
            ? $store->lock(self::CANDADO, self::CANDADO_SEGUNDOS)
            : null;

        if ($candado !== null && ! $candado->get()) {
            $this->error('Ya hay una reparación en curso.');

            return self::FAILURE;
        }

        try {
            return $this->reparar($bitacora, ejecutar: true);
        } finally {
            $candado?->release();
        }
    }

    private function reparar(Bitacora $bitacora, bool $ejecutar): int
    {
        $fronteras = $this->fronteras();
        $aSoltar = $this->filasQueSalenDeSuGrupo($fronteras);
        $aTruncar = $this->marcasFinas($fronteras);

        $evidencias = count($fronteras['evidencias']);
        $filas = array_sum(array_map('count', $aSoltar));
        $marcas = count($aTruncar);

        $this->line("Evidencias con referencia filtrada: {$evidencias}");
        $this->line("Filas que salen de su grupo: {$filas}");
        $this->line("Marcas de tiempo a truncar al día: {$marcas}");

        $anonimizaciones = DB::table('privacidad_bitacora')->whereIn('evento', self::EVIDENCIAS)->count();
        $this->line("Anonimizaciones registradas: {$anonimizaciones}");

        if ($anonimizaciones > 0) {
            $this->line(
                'El updated_at de las personas anonimizadas vive en el esquema de cada sistema y este comando no lo toca: '
                .'cada sistema tiene que truncarlo al día por su cuenta.',
            );
        }

        if (! $ejecutar) {
            return self::SUCCESS;
        }

        if ($filas + $marcas > 0) {
            if (! $this->aplicar($bitacora, $aSoltar, $aTruncar, $filas, $marcas)) {
                // El guardia de la bitácora no se pudo reponer. Los cambios se
                // aplicaron, pero la evidencia legal quedó sin trigger: eso se
                // dice con un error, no con un «Aplicado.». El aviso concreto
                // ya salió en reponerGuardia().
                return self::FAILURE;
            }
        }

        $this->info('Aplicado.');

        return self::SUCCESS;
    }

    /**
     * Cada evidencia con referencia, como «referencia → segundo desde el que se
     * suelta». Si dos evidencias comparten referencia manda el segundo más
     * temprano: es el que deja más filas fuera, la dirección correcta para
     * equivocarse.
     *
     * Además, la frontera de los grupos cuya evidencia quedó SIN referencia:
     * esa evidencia nació dentro de la ventana de la anonimización, así que
     * `desvincular()` la barrió y la dejó sin `titular_ref`. El grupo queda
     * sin frontera directa, pero la frontera se puede RECONSTRUIR: la evidencia
     * dice en `datos->solicitud_id` qué solicitud resolvió, y esa solicitud
     * conserva el `titular_ref` de su grupo. Ver `fronterasReconstruidas()`.
     *
     * @return array{evidencias: list<int>, desde: array<string, CarbonInterface>, reconstruidas: array<string, CarbonInterface>}
     */
    private function fronteras(): array
    {
        $evidencias = [];
        $desde = [];

        $filas = DB::table('privacidad_bitacora')
            ->whereIn('evento', self::EVIDENCIAS)
            ->whereNotNull('titular_ref')
            ->get(['id', 'titular_ref', 'created_at']);

        foreach ($filas as $fila) {
            $evidencias[] = (int) $fila->id;
            $this->anotarFrontera(
                $desde,
                (string) $fila->titular_ref,
                Carbon::parse((string) $fila->created_at)->startOfSecond(),
            );
        }

        return [
            'evidencias' => $evidencias,
            'desde' => $desde,
            'reconstruidas' => $this->fronterasReconstruidas(),
        ];
    }

    /**
     * La frontera de los grupos cuya evidencia quedó sin referencia.
     *
     * El caso real, con el orden de `Supresiones::suprimirTodo()`: `acoger()`
     * sella la solicitud con la hora exacta de la anonimización, después se
     * registra la evidencia `supresion.aplicada`, después va `desvincular()`.
     * Si el reloj cruza un segundo entre `acoger()` y el registro, la evidencia
     * nace DENTRO de la ventana: `desvincular()` la barre y la deja sin
     * `titular_ref`. El grupo se queda sin evidencia con referencia —o sea,
     * sin frontera— y el comando ya no sabe qué anonimización lo agrupó.
     *
     * Sin frontera, la fila se saltaba entera y el sello exacto —la misma hora
     * que queda en `personas.updated_at`— sobrevivía: la correlación que la
     * 1.27.1 vino a cortar quedaba viva.
     *
     * La frontera se reconstruye por el vínculo que la propia evidencia dejó:
     * `datos->solicitud_id` dice qué solicitud resolvió, y esa solicitud
     * conserva el `titular_ref` de su grupo. El vínculo es EXACTO —no una
     * coincidencia de día ni de hora—, y solo existe donde hay daño: la
     * evidencia de una supresión siempre dice qué solicitud resolvíó, y la de
     * una retención no dice ninguna (y la retención no sella marcas finas con
     * la hora de la anonimización, así que no hay nada que reconstruir).
     *
     * La frontera reconstruida NO se usa para soltar referencias: soltar el
     * `titular_ref` de una fila desagrupa el caso, y eso solo está justificado
     * para lo que la evidencia con referencia demuestra mal agrupado —esa
     * evidencia se coló en el grupo—. Aquí la referencia se conserva y lo que
     * se repara es la hora.
     *
     * @return array<string, CarbonInterface>
     */
    private function fronterasReconstruidas(): array
    {
        // Las evidencias sin referencia que dicen qué solicitud resolvieron.
        $porSolicitud = [];

        $evidencias = DB::table('privacidad_bitacora')
            ->whereIn('evento', self::EVIDENCIAS)
            ->whereNull('titular_ref')
            ->get(['created_at', 'datos']);

        foreach ($evidencias as $evidencia) {
            $solicitudId = $this->solicitudDe($evidencia->datos);

            if ($solicitudId === null) {
                continue;
            }

            $porSolicitud[$solicitudId][] = $evidencia;
        }

        if ($porSolicitud === []) {
            return [];
        }

        // La solicitud que se anonimizó: su `titular_ref` es el del grupo.
        $refs = DB::table('privacidad_solicitudes')
            ->whereIn('id', array_keys($porSolicitud))
            ->pluck('titular_ref', 'id');

        $reconstruidas = [];

        foreach ($porSolicitud as $solicitudId => $delGrupo) {
            $ref = $refs[$solicitudId] ?? null;

            if ($ref === null) {
                continue;
            }

            foreach ($delGrupo as $evidencia) {
                $this->anotarFrontera(
                    $reconstruidas,
                    (string) $ref,
                    Carbon::parse((string) $evidencia->created_at)->startOfSecond(),
                );
            }
        }

        return $reconstruidas;
    }

    /**
     * La solicitud que una evidencia dice haber resuelto, o null si no lo dice.
     *
     * `datos` se lee en PHP y no con una función de fecha del motor por lo
     * mismo que las marcas: la gramática de cada motor no escribe igual un
     * `json_extract`, y una fila con `datos` que no es JSON —porque alguien la
     * escribió a mano— revienta la consulta entera.
     */
    private function solicitudDe(mixed $datos): ?int
    {
        if (is_string($datos)) {
            $datos = json_decode($datos, true);
        }

        if (! is_array($datos)) {
            return null;
        }

        $solicitudId = $datos['solicitud_id'] ?? null;

        return is_numeric($solicitudId) ? (int) $solicitudId : null;
    }

    /**
     * Guarda la frontera de un grupo, y la más temprana si tiene varias.
     *
     * La más temprana es la que deja más filas fuera, la dirección correcta
     * para equivocarse.
     *
     * @param  array<string, CarbonInterface>  $fronteras
     */
    private function anotarFrontera(array &$fronteras, string $ref, CarbonInterface $segundo): void
    {
        if (! isset($fronteras[$ref]) || $segundo->lt($fronteras[$ref])) {
            $fronteras[$ref] = $segundo;
        }
    }

    /**
     * Ids, por tabla, de lo que la ventana correcta habría dejado fuera del
     * grupo: misma referencia y escrito desde el segundo de la evidencia.
     *
     * Una consulta por referencia y no un OR anidado: con cero referencias un
     * where agrupado vacío no filtra nada, y el UPDATE alcanzaría la tabla
     * entera.
     *
     * Solo la frontera DIRECTA: soltar el `titular_ref` de una fila desagrupa
     * el caso, y eso solo está justificado para lo que la evidencia con
     * referencia prueba —esa evidencia se coló en el grupo—. La frontera
     * reconstruida no suelta nada: repara la hora, no la agrupación.
     *
     * @param  array{evidencias: list<int>, desde: array<string, CarbonInterface>, reconstruidas: array<string, CarbonInterface>}  $fronteras
     * @return array<string, list<int>>
     */
    private function filasQueSalenDeSuGrupo(array $fronteras): array
    {
        $ids = [];

        foreach (Bitacora::tablas() as $tabla) {
            $ids[$tabla] = [];

            foreach ($fronteras['desde'] as $ref => $segundo) {
                foreach (DB::table($tabla)->where('titular_ref', $ref)->where('created_at', '>=', $segundo)->pluck('id') as $id) {
                    $ids[$tabla][] = (int) $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Filas agrupadas con alguna marca fina que no esté a las 00:00:00, y a qué
     * queda cada columna. Se cuentan FILAS, no columnas.
     *
     * LA MARCA CONTRA LA FRONTERA, no `created_at`: la pregunta que este
     * comando tiene que responder es «¿la anonimización TOCÓ esta marca?», y
     * la marca es lo que la anonimización escribe. La fila agrupada, en
     * cambio, puede recibir marcas finas después —una solicitud que se
     * resuelve tres meses más tarde, que es cuando se le responde al
     * vecino— o tener marcas de antes, de un hecho de negocio de otro día.
     * Ninguna de las dos es rastro de la anonimización, y truncarlas borra
     * dato auditable que el comando no tiene por qué tocar.
     *
     * La ventana es la de la anonimización:
     *
     * - `marca > frontera`: se escribió DESPUÉS. La anonimización escribió sus
     *   marcas antes de registrar su evidencia, así que una marca posterior es
     *   gestión legítima. Se conserva tal cual, con su hora.
     * - `marca < inicio del día de la frontera`: es de otro día. Lo único que
     *   la persona anonimizada conserva es el DÍA (su `updated_at` quedó
     *   truncado al día de la anonimización), así que una marca de otro día no
     *   la correlaciona: bajarla al día solo destruye dato.
     * - dentro de la ventana: la marca es de la anonimización (o de un hecho
     *   del mismo día) y se trunca al día, que es el hecho auditable.
     *
     * Riesgo residual, declarado para la EIPD: si la anonimización cruzó la
     * medianoche entre escribir su marca y registrar su evidencia, esa marca
     * queda del día anterior y no se trunca. Es una ventana de milisegundos
     * una vez cada tanto, y lo que queda es una hora suelta al lado del
     * `updated_at` de la persona, que en los datos anteriores a la 1.27.1
     * tampoco está truncado: el vínculo exacto sobrevive solo en ese caso. El
     * vínculo por el día —que es el que ya queda declarado— no cambia.
     *
     * Las que salen del grupo en el paso anterior no cuentan: dejan de estar
     * agrupadas, y su hora es la del hecho que registran. Se compara en PHP y
     * no con una función de fecha del motor por lo mismo que
     * `Bitacora::truncarMarcasFinas()`: DATE()/TIME() no se escriben igual en
     * SQLite que en MariaDB.
     *
     * LA FRONTERA PUEDE SER RECONSTRUIDA. Un grupo cuya evidencia nació dentro
     * de la ventana quedó sin evidencia con referencia, o sea sin frontera
     * directa; sin frontera, esa fila se saltaba entera y conservaba el sello
     * exacto de la anonimización —la misma hora que queda en
     * `personas.updated_at`—. La frontera se recupera del vínculo que la
     * evidencia dejó (`datos->solicitud_id` → el `titular_ref` de la
     * solicitud): ver `fronterasReconstruidas()`.
     *
     * La fila que sale del grupo en el paso anterior solo puede salir por la
     * frontera DIRECTA —la evidencia con referencia es la que prueba que el
     * grupo la agrupó mal—, así que la exclusión de arriba solo aplica a esa
     * frontera: con la reconstruida, ninguna fila del grupo sale de él y todas
     * sus marcas se juzgan por la ventana.
     *
     * @param  array{evidencias: list<int>, desde: array<string, CarbonInterface>, reconstruidas: array<string, CarbonInterface>}  $fronteras
     * @return list<array{tabla: string, id: int, valores: array<string, CarbonInterface>}>
     */
    private function marcasFinas(array $fronteras): array
    {
        $pendientes = [];

        foreach (Bitacora::tablas() as $tabla) {
            $columnas = array_values(array_filter(
                self::MARCAS_REPARABLES,
                fn (string $columna) => Schema::hasColumn($tabla, $columna),
            ));

            if ($columnas === []) {
                continue;
            }

            DB::table($tabla)
                ->whereNotNull('titular_ref')
                ->select(['id', 'titular_ref', 'created_at', ...$columnas])
                ->orderBy('id')
                ->chunkById(500, function ($filas) use ($tabla, $columnas, $fronteras, &$pendientes): void {
                    foreach ($filas as $fila) {
                        $directa = $fronteras['desde'][(string) $fila->titular_ref] ?? null;
                        $frontera = $directa ?? $fronteras['reconstruidas'][(string) $fila->titular_ref] ?? null;

                        // Sin frontera no se sabe qué anonimización agrupó esa
                        // fila: no se toca ninguna de sus marcas.
                        if ($frontera === null) {
                            continue;
                        }

                        // Las que salen del grupo en el paso anterior no
                        // cuentan: dejan de estar agrupadas, y su hora es la del
                        // hecho que registran.
                        if ($directa !== null && $fila->created_at !== null && Carbon::parse((string) $fila->created_at)->gte($frontera)) {
                            continue;
                        }

                        $valores = [];

                        foreach ($columnas as $columna) {
                            if ($fila->{$columna} === null) {
                                continue;
                            }

                            $marca = Carbon::parse((string) $fila->{$columna});

                            if ($marca->gt($frontera) || $marca->lt($frontera->copy()->startOfDay())) {
                                continue;
                            }

                            $creado = $fila->created_at === null ? null : Carbon::parse((string) $fila->created_at);
                            $objetivo = Bitacora::alDiaConPiso($marca, $creado);

                            if (! $marca->equalTo($objetivo)) {
                                $valores[$columna] = $objetivo;
                            }
                        }

                        if ($valores !== []) {
                            $pendientes[] = ['tabla' => $tabla, 'id' => (int) $fila->id, 'valores' => $valores];
                        }
                    }
                });
        }

        return $pendientes;
    }

    /**
     * Soltar `titular_ref` en la bitácora es justo lo que el trigger prohíbe
     * (valor → NULL): es la única escritura que lo pide, y por eso va entre
     * desproteger() y proteger(), con el finally para que el guardia vuelva
     * aunque algo falle. El DDL queda FUERA de la transacción porque en MariaDB
     * un DROP/CREATE TRIGGER hace commit implícito; los datos van dentro, para
     * que la reparación y su constancia queden juntas o no queden.
     *
     * El guardia que se quita es el de UNA tabla —`privacidad_bitacora`— y
     * solo ese: es la única que este comando escribe a través del trigger, y
     * `privacidad_textos` no tiene por qué quedarse sin guardia ni un segundo
     * mientras se repara.
     *
     * La ventana sin guardia no se puede achicar más sin romper el diseño: el
     * DDL tiene que quedar fuera de la transacción (en MariaDB hace commit
     * implícito) y los datos tienen que ir dentro (si no, la reparación y su
     * constancia dejan de ser una cosa sola). Lo que sí se puede es que la
     * reposición no falle en silencio, y eso lo hace `reponerGuardia()`.
     *
     * @param  array<string, list<int>>  $aSoltar
     * @param  list<array{tabla: string, id: int, valores: array<string, CarbonInterface>}>  $aTruncar
     */
    private function aplicar(Bitacora $bitacora, array $aSoltar, array $aTruncar, int $filas, int $marcas): bool
    {
        $conexion = DB::connection();
        $guardia = InmutabilidadEnBaseDeDatos::soporta($conexion->getDriverName());
        $reposto = true;

        if ($guardia) {
            InmutabilidadEnBaseDeDatos::desprotegerTabla($conexion, self::TABLA_CON_GUARDIA);
        }

        try {
            $conexion->transaction(function () use ($conexion, $bitacora, $aSoltar, $aTruncar, $filas, $marcas): void {
                foreach ($aSoltar as $tabla => $ids) {
                    foreach (array_chunk($ids, 500) as $lote) {
                        $conexion->table($tabla)->whereIn('id', $lote)->update(['titular_ref' => null]);
                    }
                }

                foreach ($aTruncar as $pendiente) {
                    $conexion->table($pendiente['tabla'])->where('id', $pendiente['id'])->update($pendiente['valores']);
                }

                // Sin titular y solo con conteos: la constancia de que se
                // reparó, sin decir de quién.
                $bitacora->registrarConstancia('privacidad.anonimizaciones_reparadas', [
                    'filas_desagrupadas' => $filas,
                    'marcas_truncadas' => $marcas,
                ]);
            });
        } finally {
            if ($guardia) {
                $reposto = $this->reponerGuardia($conexion);
            }
        }

        return $reposto;
    }

    /**
     * Repone el guardia de la bitácora y avisa si no se pudo.
     *
     * Sin esto, un fallo de la reposición dejaba la bitácora legal alterable
     * SIN QUE NADIE SE ENTERARA: el `finally` reventaba, el comando moría, y
     * el trigger se quedaba caído para siempre. Ahora el fallo se reintenta
     * (un corte de conexión no puede condenar a la evidencia) y, si aun así no
     * se repone, el comando lo dice fuerte, lo deja en el log y sale con
     * error: un guardia caído es cosa que un operador tiene que saber, no algo
     * que puede quedar en silencio.
     */
    private function reponerGuardia(Connection $conexion): bool
    {
        for ($intento = 1; $intento <= self::INTENTOS_GUARDIA; $intento++) {
            try {
                InmutabilidadEnBaseDeDatos::protegerTabla($conexion, self::TABLA_CON_GUARDIA);

                if ($intento > 1) {
                    logger()?->warning(
                        'El guardia de inmutabilidad de privacidad_bitacora se repuso recién al intento '.$intento.'.',
                    );
                }

                return true;
            } catch (Throwable $e) {
                logger()?->critical(
                    'No se pudo reponer el guardia de inmutabilidad de privacidad_bitacora '
                    .'(intento '.$intento.' de '.self::INTENTOS_GUARDIA.').',
                    ['exception' => $e],
                );

                if ($intento < self::INTENTOS_GUARDIA) {
                    usleep(250000);
                }
            }
        }

        $this->warn(
            'ATENCIÓN: los cambios SE APLICARON, pero el guardia de inmutabilidad de '.self::TABLA_CON_GUARDIA
            .' NO se pudo reponer: la bitácora legal quedó SIN trigger append-only, y cualquiera que pueda escribir '
            .'en ella puede alterarla sin que el motor lo rechace. Repónelo antes de seguir '
            .'(php artisan tinker → InmutabilidadEnBaseDeDatos::proteger(DB::connection())), '
            .'y revisa qué se pudo alterar mientras estuvo sin guardia.',
        );

        return false;
    }
}
