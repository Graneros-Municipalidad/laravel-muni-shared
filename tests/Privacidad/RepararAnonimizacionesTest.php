<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Console\RepararAnonimizacionesCommand;
use Muni\Shared\Privacidad\InmutabilidadEnBaseDeDatos;
use Muni\Shared\Privacidad\MedioDeConsentimiento;
use Muni\Shared\Privacidad\Modelos\EntradaBitacora;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Privacidad\Textos;
use Muni\Shared\Tests\TestCase;

/**
 * Las anonimizaciones hechas antes del arreglo de la ventana dejaron dos
 * rastros: evidencias con la referencia de grupo puesta (el reloj cruzó el
 * segundo entre anonimizar() y desvincular()) y filas agrupadas con la hora
 * exacta de la anonimización en `updated_at`/`resuelta_en`. El comando los
 * repara sin tocar `created_at` ni `ocurrido_en`.
 */
beforeEach(function () {
    // Mismo criterio que InmutabilidadEnBaseDeDatosTest: en MariaDB el DROP
    // TRIGGER hace commit implícito y se lleva puesta la transacción de
    // RefreshDatabase, contaminando las pruebas siguientes. Sembrar el estado
    // dañado exige quitar el guardia, así que este archivo solo corre en SQLite.
    if (TestCase::hayMariaDb()) {
        $this->markTestSkipped('Sembrar y reparar exige quitar el guardia: en MariaDB el DDL rompe la transacción de la suite.');
    }

    config(['privacidad.sistema' => 'discapacidad']);

    $this->r = Str::random(32);
    $this->q = Str::random(32);

    $bitacora = fn (array $fila) => array_merge([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => null,
        'datos' => '{}',
        'user_id' => null,
    ], $fila);

    // El estado dañado se siembra con el guardia quitado, como lo dejó la
    // versión anterior: el trigger no permite fabricarlo por UPDATE.
    InmutabilidadEnBaseDeDatos::desproteger(DB::connection());

    // La historia de una persona, de hace 3 días, tocada en la anonimización.
    DB::table('privacidad_bitacora')->insert([
        $bitacora(['evento' => 'solicitud.registrada', 'titular_ref' => $this->r, 'ocurrido_en' => '2026-10-29 09:00:00', 'created_at' => '2026-10-29 09:00:00', 'updated_at' => '2026-11-01 14:23:05']),
        $bitacora(['evento' => 'solicitud.acogida', 'titular_ref' => $this->r, 'ocurrido_en' => '2026-10-29 09:30:00', 'created_at' => '2026-10-29 09:30:00', 'updated_at' => '2026-11-01 14:23:05']),
    ]);
    DB::table('privacidad_solicitudes')->insert([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-10-29 09:00:00',
        'vence_en' => '2026-11-28 09:00:00',
        'resuelta_en' => '2026-11-01 14:23:05',
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-10-29 09:00:00',
        'updated_at' => '2026-11-01 14:23:05',
    ]);

    // La evidencia filtrada: nació en la anonimización y quedó con la referencia.
    DB::table('privacidad_bitacora')->insert(
        $bitacora(['evento' => 'retencion.aplicada', 'titular_ref' => $this->r, 'ocurrido_en' => '2026-11-01 14:23:05', 'created_at' => '2026-11-01 14:23:05', 'updated_at' => '2026-11-01 14:23:05']),
    );

    // Un grupo sano de otra persona: evidencia sin referencia, marcas al día.
    DB::table('privacidad_bitacora')->insert([
        $bitacora(['evento' => 'solicitud.registrada', 'titular_ref' => $this->q, 'ocurrido_en' => '2026-10-20 09:00:00', 'created_at' => '2026-10-20 09:00:00', 'updated_at' => '2026-10-25 00:00:00']),
        $bitacora(['evento' => 'supresion.aplicada', 'ocurrido_en' => '2026-10-25 11:00:00', 'created_at' => '2026-10-25 11:00:00', 'updated_at' => '2026-10-25 11:00:00']),
    ]);

    InmutabilidadEnBaseDeDatos::proteger(DB::connection());

    $this->volcado = fn () => collect(['privacidad_bitacora', 'privacidad_solicitudes', 'privacidad_consentimientos', 'privacidad_informaciones', 'privacidad_bloqueos'])
        ->mapWithKeys(fn (string $tabla) => [$tabla => DB::table($tabla)->orderBy('id')->get()->map(fn ($fila) => (array) $fila)->all()])
        ->all();

    // Un grupo con SU propia frontera, para que las pruebas de la ventana
    // puedan hablar de meses antes y de meses después sin depender de la
    // frontera de noviembre del `beforeEach`.
    $this->grupo = function (string $frontera, array $solicitud): int {
        $ref = Str::random(32);

        DB::table('privacidad_bitacora')->insert([
            'sistema' => 'discapacidad',
            'evento' => 'retencion.aplicada',
            'titular_type' => 'persona',
            'titular_id' => null,
            'titular_ref' => $ref,
            'datos' => '{}',
            'user_id' => null,
            'ocurrido_en' => $frontera,
            'created_at' => $frontera,
            'updated_at' => $frontera,
        ]);

        return DB::table('privacidad_solicitudes')->insertGetId(array_merge([
            'sistema' => 'discapacidad',
            'titular_type' => 'persona',
            'titular_id' => null,
            'titular_ref' => $ref,
            'tipo' => 'supresion',
            'estado' => 'acogida',
            'recibida_en' => '2026-06-01 09:00:00',
            'vence_en' => '2026-07-31 09:00:00',
            'detalle' => '[suprimido al anonimizar]',
            'verificacion_identidad' => '{}',
        ], $solicitud));
    };
});

it('sin --ejecutar solo cuenta, no publica referencias y no cambia nada', function () {
    $antes = ($this->volcado)();

    $this->artisan('privacidad:reparar-anonimizaciones')
        ->expectsOutputToContain('Evidencias con referencia filtrada: 1')
        ->expectsOutputToContain('Filas que salen de su grupo: 1')
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 3')
        ->expectsOutputToContain('Anonimizaciones registradas: 2')
        ->doesntExpectOutputToContain($this->r)
        ->doesntExpectOutputToContain($this->q)
        ->doesntExpectOutputToContain('Aplicado.')
        ->assertSuccessful();

    expect(($this->volcado)())->toBe($antes);
});

it('con --ejecutar saca la evidencia del grupo, trunca las marcas y deja constancia sin titular', function () {
    $grupoSano = DB::table('privacidad_bitacora')->where('titular_ref', $this->q)->get();

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Evidencias con referencia filtrada: 1')
        ->expectsOutputToContain('Filas que salen de su grupo: 1')
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 3')
        ->expectsOutputToContain('Aplicado.')
        ->doesntExpectOutputToContain($this->r)
        ->assertSuccessful();

    expect(DB::table('privacidad_bitacora')->where('evento', 'retencion.aplicada')->value('titular_ref'))->toBeNull()
        ->and(DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->count())->toBe(2);

    foreach (DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->get() as $fila) {
        expect($fila->updated_at)->toBe('2026-11-01 00:00:00');
    }

    $solicitud = DB::table('privacidad_solicitudes')->where('titular_ref', $this->r)->sole();
    expect($solicitud->resuelta_en)->toBe('2026-11-01 00:00:00')
        ->and($solicitud->updated_at)->toBe('2026-11-01 00:00:00')
        // created_at es evidencia: no se toca.
        ->and($solicitud->created_at)->toBe('2026-10-29 09:00:00');

    expect(DB::table('privacidad_bitacora')->where('titular_ref', $this->q)->get())->toEqual($grupoSano);

    $constancia = EntradaBitacora::where('evento', 'privacidad.anonimizaciones_reparadas')->sole();
    expect($constancia->titular_id)->toBeNull()
        ->and($constancia->titular_ref)->toBeNull()
        ->and($constancia->datos)->toBe(['filas_desagrupadas' => 1, 'marcas_truncadas' => 3]);

    // El guardia quedó puesto otra vez.
    expect(fn () => DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->update(['titular_ref' => null]))
        ->toThrow(QueryException::class);
});

it('con --ejecutar pone el piso de created_at y una segunda corrida no encuentra marcas', function () {
    InmutabilidadEnBaseDeDatos::desproteger(DB::connection());
    DB::table('privacidad_solicitudes')->insert([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-11-01 09:00:00',
        'vence_en' => '2026-11-30 09:00:00',
        'resuelta_en' => '2026-11-01 13:37:21',
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-11-01 09:40:10',
        'updated_at' => '2026-11-01 13:37:21',
    ]);
    InmutabilidadEnBaseDeDatos::proteger(DB::connection());

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 4')
        ->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('created_at', '2026-11-01 09:40:10')->sole();
    expect($solicitud->resuelta_en)->toBe('2026-11-01 09:40:10')
        ->and($solicitud->updated_at)->toBe('2026-11-01 09:40:10');

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 0')
        ->assertSuccessful();
});

it('repara el piso que la version anterior dejo a medianoche y sigue siendo idempotente', function () {
    InmutabilidadEnBaseDeDatos::desproteger(DB::connection());
    DB::table('privacidad_solicitudes')->insert([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-11-01 09:00:00',
        'vence_en' => '2026-11-30 09:00:00',
        'resuelta_en' => '2026-11-01 00:00:00',
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-11-01 09:40:10',
        'updated_at' => '2026-11-01 00:00:00',
    ]);
    InmutabilidadEnBaseDeDatos::proteger(DB::connection());

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 4')
        ->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('created_at', '2026-11-01 09:40:10')->sole();
    expect($solicitud->resuelta_en)->toBe('2026-11-01 09:40:10')
        ->and($solicitud->updated_at)->toBe('2026-11-01 09:40:10');

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 0')
        ->assertSuccessful();
});

it('no trunca las marcas finas históricas nuevas de las tablas agrupadas', function () {
    $finalidad = Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'atencion',
        'nombre' => 'Atención de casos',
        'base_licitud' => BaseLicitud::Consentimiento,
    ]);
    $texto = app(Textos::class)->publicar('aviso_recoleccion', 'Sus datos se tratan para…');
    $revocadoEn = now()->subDays(30)->setTime(10, 23, 47);
    $levantadoEn = $revocadoEn->copy()->addHour()->addSeconds(13);
    $entregadoEn = $revocadoEn->copy()->addHours(2)->addSeconds(29);
    $creado = '2026-10-01 09:00:00';

    $consentimientoId = DB::table('privacidad_consentimientos')->insertGetId([
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'finalidad_id' => $finalidad->getKey(),
        'vigente_clave' => null,
        'otorgado_en' => $creado,
        'revocado_en' => $revocadoEn,
        'medio' => MedioDeConsentimiento::FirmaPapel->value,
        'otorgado_por' => 'titular',
        'user_id' => null,
        'ip_hash' => null,
        'created_at' => $creado,
        'updated_at' => $creado,
    ]);
    $informacionId = DB::table('privacidad_informaciones')->insertGetId([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'texto_id' => $texto->getKey(),
        'entregado_en' => $entregadoEn,
        'medio' => MedioDeConsentimiento::FirmaPapel->value,
        'user_id' => null,
        'ip_hash' => null,
        'created_at' => $creado,
        'updated_at' => $creado,
    ]);
    $bloqueoId = DB::table('privacidad_bloqueos')->insertGetId([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'finalidad_id' => $finalidad->getKey(),
        'solicitud_id' => null,
        'motivo' => 'motivo cifrado de prueba',
        'desde' => $creado,
        'levantado_en' => $levantadoEn,
        'levantado_motivo' => null,
        'user_id' => null,
        'user_levanta_id' => null,
        'created_at' => $creado,
        'updated_at' => $creado,
    ]);

    $antes = [
        'consentimiento' => DB::table('privacidad_consentimientos')->where('id', $consentimientoId)->first(),
        'informacion' => DB::table('privacidad_informaciones')->where('id', $informacionId)->first(),
        'bloqueo' => DB::table('privacidad_bloqueos')->where('id', $bloqueoId)->first(),
    ];

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    expect(DB::table('privacidad_consentimientos')->where('id', $consentimientoId)->first())->toEqual($antes['consentimiento'])
        ->and(DB::table('privacidad_informaciones')->where('id', $informacionId)->first())->toEqual($antes['informacion'])
        ->and(DB::table('privacidad_bloqueos')->where('id', $bloqueoId)->first())->toEqual($antes['bloqueo']);
});

it('no trunca una resuelta_en futura al reparar las solicitudes agrupadas', function () {
    $futura = now()->addDays(2)->setTime(10, 23, 47);
    $id = DB::table('privacidad_solicitudes')->insertGetId([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $this->r,
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-10-01 09:00:00',
        'vence_en' => '2026-10-30 09:00:00',
        'resuelta_en' => $futura,
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-10-01 09:00:00',
        'updated_at' => '2026-10-01 09:00:00',
    ]);
    $antes = DB::table('privacidad_solicitudes')->where('id', $id)->first();

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    expect(DB::table('privacidad_solicitudes')->where('id', $id)->first())->toEqual($antes);
});

it('es idempotente: una segunda corrida no encuentra nada y no deja otra constancia', function () {
    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Evidencias con referencia filtrada: 0')
        ->expectsOutputToContain('Filas que salen de su grupo: 0')
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 0')
        ->assertSuccessful();

    expect(EntradaBitacora::where('evento', 'privacidad.anonimizaciones_reparadas')->count())->toBe(1);
});

it('si falla a mitad de camino no deja nada a medias y el guardia vuelve a quedar puesto', function () {
    // La constancia es lo último que se escribe dentro de la transacción: si
    // falla ahí, lo ya soltado y truncado tiene que volver atrás, y el trigger
    // tiene que quedar puesto aunque el comando reviente.
    EntradaBitacora::creating(function (EntradaBitacora $entrada) {
        if ($entrada->evento === 'privacidad.anonimizaciones_reparadas') {
            throw new RuntimeException('Falla simulada al dejar la constancia.');
        }
    });

    expect(fn () => $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->run())
        ->toThrow(RuntimeException::class);

    expect(DB::table('privacidad_bitacora')->where('evento', 'retencion.aplicada')->value('titular_ref'))->toBe($this->r);

    foreach (DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->where('evento', '!=', 'retencion.aplicada')->get() as $fila) {
        expect($fila->updated_at)->toBe('2026-11-01 14:23:05');
    }

    $solicitud = DB::table('privacidad_solicitudes')->where('titular_ref', $this->r)->sole();
    expect($solicitud->resuelta_en)->toBe('2026-11-01 14:23:05')
        ->and($solicitud->updated_at)->toBe('2026-11-01 14:23:05');

    expect(EntradaBitacora::where('evento', 'privacidad.anonimizaciones_reparadas')->count())->toBe(0);

    if (InmutabilidadEnBaseDeDatos::soporta(DB::connection()->getDriverName())) {
        expect(fn () => DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->update(['titular_ref' => null]))
            ->toThrow(QueryException::class);
    }
});

it('con el candado tomado por otra corrida no ejecuta, lo dice y no cambia nada', function () {
    $antes = ($this->volcado)();

    expect(Cache::lock(RepararAnonimizacionesCommand::CANDADO, 60, 'otra-corrida')->get())->toBeTrue();

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Ya hay una reparación en curso.')
        ->doesntExpectOutputToContain('Aplicado.')
        ->assertFailed();

    expect(($this->volcado)())->toBe($antes);
});

it('la simulación no toma el candado: siempre se puede mirar', function () {
    expect(Cache::lock(RepararAnonimizacionesCommand::CANDADO, 60, 'otra-corrida')->get())->toBeTrue();

    $this->artisan('privacidad:reparar-anonimizaciones')
        ->expectsOutputToContain('Evidencias con referencia filtrada: 1')
        ->assertSuccessful();
});

it('el candado se suelta al terminar la corrida', function () {
    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    expect(Cache::lock(RepararAnonimizacionesCommand::CANDADO, 60, 'otra-corrida')->get())->toBeTrue();
});

/**
 * LA MARCA CONTRA LA FRONTERA, NO `created_at`.
 *
 * La pregunta que el comando tiene que responder no es «¿esta fila nació
 * dentro de la anonimización?» sino «¿la anonimización TOCÓ esta marca?». Con
 * la pregunta equivocada, el comando borraba horas que no eran suyas: la
 * respuesta al vecino, escrita meses después, y los hechos de un día anterior.
 */
it('no trunca una marca escrita después de la anonimización: la hora de la respuesta al vecino se conserva', function () {
    // Anonimización de agosto; la solicitud se resuelve en octubre, tres meses
    // después. Esa hora es CUÁNDO se le respondió al vecino: un dato auditable
    // del expediente, no un rastro de la anonimización.
    $id = ($this->grupo)('2026-08-01 10:00:00', [
        'resuelta_en' => '2026-10-15 10:23:47',
        'created_at' => '2026-07-01 09:00:00',
        'updated_at' => '2026-10-15 10:23:47',
    ]);

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 3')
        ->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('id', $id)->first();

    expect($solicitud->resuelta_en)->toBe('2026-10-15 10:23:47')
        ->and($solicitud->updated_at)->toBe('2026-10-15 10:23:47');
});

it('no trunca una marca de un día anterior a la anonimización: es un hecho de otro día', function () {
    // La fila se escribió en junio; la anonimización es de agosto. La hora de
    // junio no la correlaciona con la persona (su `updated_at` quedó truncado
    // al día de la anonimización), así que bajarla al día solo destruye dato.
    $id = ($this->grupo)('2026-08-01 10:00:00', [
        'resuelta_en' => '2026-06-15 14:07:33',
        'created_at' => '2026-06-01 09:00:00',
        'updated_at' => '2026-06-15 14:07:33',
    ]);

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('Marcas de tiempo a truncar al día: 3')
        ->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('id', $id)->first();

    expect($solicitud->resuelta_en)->toBe('2026-06-15 14:07:33')
        ->and($solicitud->updated_at)->toBe('2026-06-15 14:07:33');
});

/**
 * EL GRUPO SIN EVIDENCIA CON REFERENCIA.
 *
 * El caso real, con el orden exacto de `Supresiones::suprimirTodo()`:
 * `acoger()` sella la solicitud con la HORA EXACTA de la anonimización, después
 * se registra la evidencia `supresion.aplicada`, después va `desvincular()`. Si
 * el reloj cruza un segundo entre `acoger()` y el registro, esa evidencia nace
 * DENTRO de la ventana de la anonimización: `desvincular()` la barre y la deja
 * SIN `titular_ref`. El grupo se queda entonces sin ninguna evidencia con
 * referencia, o sea sin frontera recuperable.
 *
 * Con el criterio de «la marca contra la frontera», ese grupo entero se saltaba:
 * la fila conservaba el sello exacto —la misma hora que queda en
 * `personas.updated_at`— y la correlación que la 1.27.1 vino a cortar quedaba
 * viva.
 */
it('neutraliza la marca exacta de un grupo cuya evidencia nació dentro de la ventana sin referencia', function () {
    $ref = Str::random(32);

    $solicitudId = DB::table('privacidad_solicitudes')->insertGetId([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => $ref,
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-10-29 09:00:00',
        'vence_en' => '2026-11-28 09:00:00',
        // La hora EXACTA de la anonimización: lo que `acoger()` estampa.
        'resuelta_en' => '2026-11-01 14:23:05',
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-10-29 09:00:00',
        'updated_at' => '2026-11-01 14:23:05',
    ]);

    // La evidencia nació un segundo después: dentro de la ventana, así que
    // `desvincular()` la dejó sin `titular_ref`. Es la única pista de a qué
    // anonimización pertenece el grupo, y viaja en `datos->solicitud_id`.
    DB::table('privacidad_bitacora')->insert([
        'sistema' => 'discapacidad',
        'evento' => 'supresion.aplicada',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => null,
        'datos' => json_encode(['solicitud_id' => $solicitudId, 'finalidades' => ['registro_comunal']]),
        'user_id' => null,
        'ocurrido_en' => '2026-11-01 14:23:06',
        'created_at' => '2026-11-01 14:23:06',
        'updated_at' => '2026-11-01 14:23:06',
    ]);

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('id', $solicitudId)->first();

    expect($solicitud->resuelta_en)->toBe('2026-11-01 00:00:00')
        ->and($solicitud->updated_at)->toBe('2026-11-01 00:00:00')
        // La fila sigue en su grupo: la reparación no desagrupa.
        ->and($solicitud->titular_ref)->toBe($ref);
});

/**
 * EL GRUPO SIN NINGUNA EVIDENCIA.
 *
 * Sin evidencia no hay frontera, y sin frontera no se sabe qué anonimización
 * agrupó la fila: truncar a ciegas bajaría al día la hora de un hecho de
 * negocio que puede ser de hace meses. La fila se deja como está.
 *
 * Es el otro lado del arreglo de arriba: la frontera se RECONSTRUYE cuando se
 * puede (por `datos->solicitud_id`), y cuando no se puede, la fila no se toca.
 */
it('no toca un grupo sin ninguna evidencia: sin frontera no hay ventana que aplicarle', function () {
    $id = DB::table('privacidad_solicitudes')->insertGetId([
        'sistema' => 'discapacidad',
        'titular_type' => 'persona',
        'titular_id' => null,
        'titular_ref' => Str::random(32),
        'tipo' => 'supresion',
        'estado' => 'acogida',
        'recibida_en' => '2026-10-29 09:00:00',
        'vence_en' => '2026-11-28 09:00:00',
        'resuelta_en' => '2026-11-01 14:23:05',
        'detalle' => '[suprimido al anonimizar]',
        'verificacion_identidad' => '{}',
        'created_at' => '2026-10-29 09:00:00',
        'updated_at' => '2026-11-01 14:23:05',
    ]);

    // Ninguna evidencia para este grupo: ni con referencia ni sin ella.
    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    $solicitud = DB::table('privacidad_solicitudes')->where('id', $id)->first();

    expect($solicitud->resuelta_en)->toBe('2026-11-01 14:23:05')
        ->and($solicitud->updated_at)->toBe('2026-11-01 14:23:05');
});

/**
 * EL GUARDIA DE LA BITÁCORA.
 *
 * Soltar la referencia de grupo es la única escritura que el trigger prohíbe,
 * así que hay que quitarlo para escribir a través de él. Lo que NO puede pasar
 * es que el trigger se quede caído sin que nadie lo diga: la bitácora legal
 * quedaría alterable en silencio.
 */
it('si la reposición del guardia falla una vez, la bitácora no queda sin trigger', function () {
    $fallos = 0;

    DB::connection()->beforeExecuting(function (string $query) use (&$fallos): void {
        if ($fallos === 0 && str_contains(strtoupper($query), 'CREATE TRIGGER')) {
            $fallos++;

            throw new RuntimeException('Falla simulada al reponer el guardia.');
        }
    });

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    // El guardia volvió: una alteración prohibida sigue siendo rechazada.
    expect(fn () => DB::table('privacidad_bitacora')->where('titular_ref', $this->r)->update(['titular_ref' => null]))
        ->toThrow(QueryException::class);
});

it('solo quita el guardia de la tabla que tiene que escribir a través de él', function () {
    // La ventana sin guardia es lo más chica posible: este comando escribe
    // únicamente en `privacidad_bitacora`, así que el guardia de
    // `privacidad_textos` no tiene por qué caerse ni un segundo.
    $drops = [];

    DB::connection()->beforeExecuting(function (string $query) use (&$drops): void {
        if (str_contains(strtoupper($query), 'DROP TRIGGER')) {
            $drops[] = $query;
        }
    });

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])->assertSuccessful();

    expect(implode(' ', $drops))
        ->toContain('privacidad_bitacora_inmutable_bu')
        ->not->toContain('privacidad_textos_inmutable_bu');
});

it('si la reposición del guardia falla siempre, lo dice fuerte y no sale con éxito', function () {
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains(strtoupper($query), 'CREATE TRIGGER')) {
            throw new RuntimeException('Falla simulada al reponer el guardia.');
        }
    });

    $this->artisan('privacidad:reparar-anonimizaciones', ['--ejecutar' => true])
        ->expectsOutputToContain('guardia')
        ->doesntExpectOutputToContain('Aplicado.')
        ->assertFailed();

    // Los cambios sí se aplicaron; lo que no se pudo reponer fue el guardia.
    expect(DB::table('privacidad_bitacora')->where('evento', 'retencion.aplicada')->value('titular_ref'))->toBeNull();
});
