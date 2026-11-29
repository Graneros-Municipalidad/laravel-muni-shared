<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\CategoriaDato;

/**
 * El borrador del registro de actividades de tratamiento.
 *
 * El documento tiene dos mitades y la frontera entre las dos es lo más
 * importante de esta clase:
 *
 * - Los bloques `auto:` se GENERAN: modelos, finalidades, retención y
 *   medidas. Se vuelven a escribir cada vez que corre el comando y `--check`
 *   avisa cuando quedaron viejos.
 * - Las secciones humanas (responsable, titulares, destinatarios,
 *   transferencias, plazos legales, justificación de datos sensibles) NO se
 *   generan: son afirmaciones jurídicas que ningún código puede deducir, y
 *   deducirlas sería inventar. Salen con la constante
 *   `POR COMPLETAR POR EL RESPONSABLE` y las completa quien responde por el
 *   sistema.
 *
 * Por eso `fusionar()` reemplaza SOLO lo que está entre los marcadores: el
 * texto que escribió una persona se conserva byte a byte aunque el comando se
 * corra mil veces.
 *
 * Y por eso nada de lo que sale de acá es una afirmación jurídica: el
 * documento declara de dónde viene cada dato (el código, la tabla de
 * finalidades, `routes/console.php`) y remite a la norma vigente sin citarla,
 * porque la norma se cita cuando la confirma quien responde por el sistema.
 */
final class GeneradorDeRegistro
{
    /**
     * Lo que no se puede deducir del código y tiene que escribir una persona.
     */
    public const PENDIENTE = 'POR COMPLETAR POR EL RESPONSABLE';

    /**
     * La nota que aparece bajo cada título de sección.
     *
     * El texto de la ley cambia y este documento no puede saber cuándo: la
     * nota le dice a quien lo revise que tiene que contrastarlo con la norma
     * vigente, sin citarla acá (un número de artículo en un borrador técnico
     * queda viejo sin avisar).
     */
    private const NOTA = '_Verificar contra el texto vigente._';

    /**
     * Una cita de artículo de la ley.
     *
     * El documento no puede citar artículos: un número de artículo en un
     * borrador técnico queda viejo sin avisar, y el plan lo prohíbe de forma
     * absoluta. La forma es la que se usa en la ley chilena («art. 5»,
     * «artículo 5»): «arte» o «parte» no son citas y no se tocan.
     */
    private const CITA_DE_ARTICULO = '/\bart(ículo|\.)\s*\d/iu';

    /**
     * @param  array<string, mixed>  $rat  el JSON de `privacidad:rat --json`
     */
    public function __construct(
        private readonly ExploradorDeModelos $explorador,
        private readonly array $rat,
        private readonly ?string $consola,
    ) {}

    /**
     * Los modelos ya descubiertos, para no explorarlos dos veces.
     *
     * @var list<ModeloDescrito>|null
     */
    private ?array $modelos = null;

    /**
     * Los cuatro bloques que se generan, sin los marcadores.
     *
     * @return array<string, string>
     */
    public function bloques(): array
    {
        return [
            'modelos' => $this->bloqueModelos(),
            'finalidades' => $this->bloqueFinalidades(),
            'retencion' => $this->bloqueRetencion(),
            'medidas' => $this->bloqueMedidas(),
        ];
    }

    /**
     * El documento completo, con los marcadores y el contenido de cada bloque.
     */
    public function plantilla(): string
    {
        $sistema = (string) config('privacidad.sistema');
        $bloques = $this->bloques();

        $documento = "# Registro de actividades de tratamiento: {$sistema}\n\n";
        $documento .= "> Borrador técnico generado desde el código; no constituye el registro de actividades de tratamiento hasta su validación jurídica.\n\n";
        $documento .= $this->seccionHumana('1. Responsable y delegado');
        $documento .= $this->seccionAutomatica('2. Modelos, tablas y categorías', 'modelos', $bloques['modelos']);
        $documento .= $this->seccionAutomatica('3. Finalidades y bases de licitud', 'finalidades', $bloques['finalidades']);
        $documento .= $this->seccionAutomatica('4. Retención y eliminación programada', 'retencion', $bloques['retencion']);
        $documento .= $this->seccionHumana('5. Titulares y destinatarios');
        $documento .= $this->seccionHumana('6. Transferencias y plazos legales');
        $documento .= $this->seccionHumana('7. Datos sensibles: justificación');
        $documento .= $this->seccionAutomatica('8. Medidas técnicas con evidencia', 'medidas', $bloques['medidas']);

        return $documento;
    }

    /**
     * Una sección que escribe una persona: el título, la nota y el pendiente.
     */
    private function seccionHumana(string $titulo): string
    {
        return "## {$titulo}\n\n".self::NOTA."\n\n".$this->pendiente()."\n\n";
    }

    /**
     * Una sección que se regenera: el título, la nota y el bloque delimitado
     * por marcadores.
     */
    private function seccionAutomatica(string $titulo, string $nombre, string $contenido): string
    {
        return "## {$titulo}\n\n".self::NOTA."\n\n<!-- auto:{$nombre}:inicio -->\n{$contenido}\n<!-- auto:{$nombre}:fin -->\n\n";
    }

    /**
     * Reemplaza el contenido de los bloques en el documento existente y deja
     * todo lo demás byte a byte.
     *
     * Un bloque cuyos marcadores no están en el documento NO se agrega: el
     * archivo puede haber sido editado a mano con una estructura distinta, y
     * meterle un bloque encima del texto de una persona sería justo lo que
     * este comando no debe hacer. Los que falten se informan aparte.
     */
    public function fusionar(string $existente): string
    {
        $documento = $existente;

        foreach ($this->bloques() as $nombre => $contenido) {
            $inicio = "<!-- auto:{$nombre}:inicio -->";
            $fin = "<!-- auto:{$nombre}:fin -->";

            $desde = strpos($documento, $inicio);
            $hasta = strpos($documento, $fin);

            if ($desde === false || $hasta === false || $hasta < $desde) {
                continue;
            }

            $documento = substr($documento, 0, $desde + strlen($inicio))
                ."\n".$contenido."\n"
                .substr($documento, $hasta);
        }

        return $documento;
    }

    /**
     * Los bloques cuyo contenido quedó viejo, más los que no tienen marcadores.
     *
     * @return list<string>
     */
    public function desactualizados(string $existente): array
    {
        $desactualizados = [];

        foreach ($this->bloques() as $nombre => $contenido) {
            $inicio = "<!-- auto:{$nombre}:inicio -->";
            $fin = "<!-- auto:{$nombre}:fin -->";

            $desde = strpos($existente, $inicio);
            $hasta = strpos($existente, $fin);

            if ($desde === false || $hasta === false || $hasta < $desde) {
                $desactualizados[] = $nombre;

                continue;
            }

            $actual = trim(substr($existente, $desde + strlen($inicio), $hasta - $desde - strlen($inicio)));

            if ($actual !== trim($contenido)) {
                $desactualizados[] = $nombre;
            }
        }

        return $desactualizados;
    }

    /**
     * Los bloques cuyos marcadores no están en el documento.
     *
     * @return list<string>
     */
    public function faltantes(string $existente): array
    {
        $faltantes = [];

        foreach (array_keys($this->bloques()) as $nombre) {
            $inicio = "<!-- auto:{$nombre}:inicio -->";
            $fin = "<!-- auto:{$nombre}:fin -->";

            if (! str_contains($existente, $inicio) || ! str_contains($existente, $fin)) {
                $faltantes[] = $nombre;
            }
        }

        return $faltantes;
    }

    /**
     * Una ruta relativa a la raíz del sistema.
     *
     * El documento se versiona en el repositorio: una ruta absoluta ahí filtra
     * la estructura del servidor (y el nombre del proyecto en un servidor
     * compartido) a quien lea el repositorio.
     */
    public static function rutaRelativa(string $ruta): string
    {
        $base = self::segmentos(base_path());
        $destino = self::segmentos($ruta);

        while ($base !== [] && $destino !== [] && $base[0] === $destino[0]) {
            array_shift($base);
            array_shift($destino);
        }

        $relativa = implode('/', array_merge(array_fill(0, count($base), '..'), $destino));

        return $relativa === '' ? '.' : $relativa;
    }

    /**
     * La sección de modelos, tablas y categorías sugeridas.
     */
    private function bloqueModelos(): string
    {
        $modelos = $this->modelos();

        if ($modelos === []) {
            return 'No se detectaron modelos en: '.implode(', ', $this->directoriosRelativos()).'.';
        }

        $lineas = [];

        foreach ($modelos as $modelo) {
            $lineas[] = '### '.$this->nombreCorto($modelo->clase).' (tabla `'.$modelo->tabla.'`)';
            $lineas[] = '';
            $lineas[] = '| Columna | Categoría | Confirmación |';
            $lineas[] = '| --- | --- | --- |';

            foreach ($modelo->columnas as $columna) {
                $lineas[] = '| '.$columna->nombre.' | '.$this->celdaCategoria($columna).' | '.$this->celdaConfirmacion($columna).' |';
            }

            $lineas[] = '';
        }

        $lineas[] = 'Las columnas marcadas `cifrado: sí` usan cifrado en reposo.';

        return implode("\n", $lineas);
    }

    /**
     * La sección de finalidades, tomado de la tabla `privacidad_finalidades`.
     */
    private function bloqueFinalidades(): string
    {
        $finalidades = $this->rat['finalidades'] ?? null;

        if (! is_array($finalidades)) {
            return $this->pendiente()
                ."\n\nNo se pudo leer el RAT de `privacidad:rat`: esta sección queda pendiente hasta que se pueda.";
        }

        if ($finalidades === []) {
            return $this->pendiente()."\n\n`privacidad:rat` no declara finalidades.";
        }

        $lineas = ['Datos tomados de `privacidad:rat` (tabla de finalidades del sistema).', ''];
        $lineas[] = '| Código | Nombre | Base de licitud | Norma habilitante | Categorías | Retención (meses) | Estado | Finalidad en lenguaje del titular |';
        $lineas[] = '| --- | --- | --- | --- | --- | --- | --- | --- |';

        foreach ($finalidades as $finalidad) {
            if (! is_array($finalidad)) {
                continue;
            }

            $lineas[] = '| '.implode(' | ', [
                $this->celda($this->sinCitaDeArticulo((string) ($finalidad['codigo'] ?? ''))),
                $this->celda($this->sinCitaDeArticulo((string) ($finalidad['nombre'] ?? ''))),
                $this->celda($this->baseDeLicitud($finalidad)),
                $this->celda($this->normaHabilitante($finalidad)),
                $this->celda($this->categorias($finalidad)),
                $this->celda($this->retencion($finalidad)),
                $this->celda((bool) ($finalidad['activa'] ?? false) ? 'Vigente' : 'Dada de baja'),
                // La última columna NUNCA se deduce: cómo se le explica el
                // tratamiento al titular es una decisión jurídica y de
                // comunicación, no una consecuencia del código.
                $this->pendiente(),
            ]).' |';
        }

        return implode("\n", $lineas);
    }

    /**
     * La sección de retención: lo que el sistema agenda para borrar.
     */
    private function bloqueRetencion(): string
    {
        $sentencias = $this->sentenciasDePrune();

        if ($sentencias === []) {
            $lineas = ['No se detectó ningún prune programado en `routes/console.php`.'];
        } else {
            $lineas = [];

            foreach ($sentencias as $sentencia) {
                $lineas[] = '- `'.$sentencia.'`';
            }
        }

        $lineas[] = '';
        $lineas[] = 'Los plazos legales de conservación van en la sección 6.';

        return implode("\n", $lineas);
    }

    /**
     * La sección de medidas técnicas con su evidencia.
     *
     * La evidencia dice SI hay medida, nunca CUÁL es su valor: la clave de
     * respaldo y la hora de retención son secretos de configuración, y un
     * documento que se versiona en el repositorio no puede llevarlos.
     */
    private function bloqueMedidas(): string
    {
        $cifradas = 0;
        $modelosConCifrado = 0;

        foreach ($this->modelos() as $modelo) {
            $cifradasDelModelo = 0;

            foreach ($modelo->columnas as $columna) {
                if ($columna->cifrada) {
                    $cifradas++;
                    $cifradasDelModelo++;
                }
            }

            // Los modelos que se cuentan son los que CIFRAN: la evidencia
            // dice en cuántos modelos hay cifrado en reposo. Contar todos los
            // modelos del sistema daba un número que no se podía leer
            // ("1 columnas cifradas en 10 modelos") y no probaba nada.
            if ($cifradasDelModelo > 0) {
                $modelosConCifrado++;
            }
        }

        $lineas = ['| Medida | Evidencia |', '| --- | --- |'];

        $lineas[] = '| Cifrado en reposo de columnas | '.($cifradas > 0
            ? $cifradas.' columnas cifradas en '.$modelosConCifrado.' modelos'
            : 'sin evidencia detectada').' |';

        $lineas[] = '| Respaldo cifrado | '.(trim((string) config('backup.backup.password', '')) !== ''
            ? 'config backup.backup.password configurada'
            : 'sin evidencia detectada').' |';

        if (trim((string) config('privacidad.retencion.hora', '')) !== '') {
            $evidencia = 'privacidad.retencion.hora configurada';
        } elseif ($this->sentenciasDePrune() !== []) {
            $evidencia = 'prune programado en routes/console.php';
        } else {
            $evidencia = 'sin evidencia detectada';
        }

        $lineas[] = '| Retención automática agendada | '.$evidencia.' |';

        $lineas[] = '| Registro de actividad (auditoría) | '.(file_exists(config_path('activitylog.php'))
            ? 'config/activitylog.php presente'
            : 'sin evidencia detectada').' |';

        $lineas[] = '| Disco de evidencia ARCOP configurado | '.(trim((string) config('privacidad.disco_evidencia', '')) !== ''
            ? 'privacidad.disco_evidencia configurado'
            : 'sin evidencia detectada').' |';

        return implode("\n", $lineas);
    }

    /**
     * Los modelos, explorados una sola vez.
     *
     * @return list<ModeloDescrito>
     */
    private function modelos(): array
    {
        if ($this->modelos === null) {
            $this->modelos = $this->explorador->descubrir();
        }

        return $this->modelos;
    }

    /**
     * @return list<string>
     */
    private function directoriosRelativos(): array
    {
        $relativos = [];

        foreach ($this->explorador->directorios() as $directorio) {
            $relativos[] = self::rutaRelativa($directorio);
        }

        return $relativos;
    }

    private function nombreCorto(string $clase): string
    {
        $posicion = strrpos($clase, '\\');

        return $posicion === false ? $clase : substr($clase, $posicion + 1);
    }

    private function celdaCategoria(ColumnaDescrita $columna): string
    {
        $cifrado = $columna->cifrada ? 'sí' : 'no';

        if ($columna->categoria === null) {
            return 'sin categoría sugerida, cifrado: '.$cifrado;
        }

        return $columna->categoria->etiqueta().' (sugerido), cifrado: '.$cifrado;
    }

    private function celdaConfirmacion(ColumnaDescrita $columna): string
    {
        if ($columna->categoria === null) {
            return '—';
        }

        $confirmacion = 'sugerido: CONFIRMAR';

        if ($columna->categoria->esSensible()) {
            // Un dato sensible no se declara por el nombre de la columna: se
            // declara por la ley que lo habilita. Se deja apuntado en la
            // sección 7, que es la que tiene que argumentarlo.
            $confirmacion .= ' · dato sensible (sugerido): justificar en la sección 7';
        }

        return $confirmacion;
    }

    /**
     * @param  array<string, mixed>  $finalidad
     */
    private function baseDeLicitud(array $finalidad): string
    {
        $valor = (string) ($finalidad['base_licitud'] ?? '');

        return BaseLicitud::tryFrom($valor)?->etiqueta() ?? $this->sinCitaDeArticulo($valor);
    }

    /**
     * @param  array<string, mixed>  $finalidad
     */
    private function normaHabilitante(array $finalidad): string
    {
        $norma = trim((string) ($finalidad['norma_habilitante'] ?? ''));

        return $norma === '' ? $this->pendiente() : $this->sinCitaDeArticulo($norma);
    }

    /**
     * El texto de una celda, sin citas de artículos.
     *
     * Si el texto trae la cita, la celda entera pasa a pendiente: es
     * preferible un hueco honesto a una cita que nadie verificó. El texto
     * llega de la tabla de finalidades, donde nadie lo revisa al guardarlo.
     */
    private function sinCitaDeArticulo(string $valor): string
    {
        return preg_match(self::CITA_DE_ARTICULO, $valor) === 1
            ? $this->pendiente()
            : $valor;
    }

    /**
     * @param  array<string, mixed>  $finalidad
     */
    private function categorias(array $finalidad): string
    {
        $categorias = $finalidad['categorias_datos'] ?? [];

        if (! is_array($categorias)) {
            return '—';
        }

        $etiquetas = [];

        foreach ($categorias as $categoria) {
            $etiqueta = CategoriaDato::tryFrom((string) $categoria)?->etiqueta();

            if ($etiqueta !== null) {
                $etiquetas[] = $etiqueta;
            }
        }

        return $etiquetas === [] ? '—' : implode(', ', $etiquetas);
    }

    /**
     * @param  array<string, mixed>  $finalidad
     */
    private function retencion(array $finalidad): string
    {
        $meses = $finalidad['plazo_retencion_meses'] ?? null;

        if ($meses === null || $meses === '') {
            return $this->pendiente();
        }

        return (string) $meses;
    }

    /**
     * Las sentencias de `routes/console.php` que programan un prune.
     *
     * Se parte por `;` porque una sentencia de PHP termina ahí, y se filtran
     * las que mencionan `prune` y `schedule`: las dos cosas juntas son lo que
     * distingue «se borra algo automáticamente» de «se agenda algo».
     *
     * @return list<string>
     */
    private function sentenciasDePrune(): array
    {
        if ($this->consola === null || ! is_file($this->consola)) {
            return [];
        }

        $contenido = @file_get_contents($this->consola);

        if ($contenido === false) {
            return [];
        }

        $sentencias = [];

        foreach (preg_split('/;/', $contenido) ?: [] as $sentencia) {
            $colapsada = trim((string) preg_replace('/\s+/', ' ', $sentencia));

            if ($colapsada === '') {
                continue;
            }

            if (stripos($colapsada, 'prune') === false || stripos($colapsada, 'schedule') === false) {
                continue;
            }

            $sentencias[] = $colapsada;
        }

        return $sentencias;
    }

    private function pendiente(): string
    {
        return '**'.self::PENDIENTE.'**';
    }

    /**
     * Una celda de tabla de Markdown: sin barras verticales, sin saltos de
     * línea y sin saltos que rompan la tabla.
     */
    private function celda(string $valor): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $valor);
    }

    /**
     * @return list<string>
     */
    private static function segmentos(string $ruta): array
    {
        $segmentos = [];

        foreach (explode('/', str_replace('\\', '/', $ruta)) as $segmento) {
            if ($segmento !== '') {
                $segmentos[] = $segmento;
            }
        }

        return $segmentos;
    }
}
