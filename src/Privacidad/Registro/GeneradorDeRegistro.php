<?php

namespace Muni\Shared\Privacidad\Registro;

use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\CategoriaDato;
use PhpToken;

/**
 * Arma el borrador del registro de actividades de tratamiento
 * (`docs/registro-tratamiento.md`).
 *
 * Divide el documento en dos clases de texto. Lo que el código puede decir
 * con certeza (modelos, finalidades declaradas, prunes agendados, medidas con
 * evidencia) va entre marcadores `<!-- auto:NOMBRE:inicio/fin -->` y se
 * regenera. Lo que solo el responsable puede decir (responsable, titulares,
 * destinatarios, transferencias, plazos legales, justificación de datos
 * sensibles) queda como POR COMPLETAR y, una vez escrito, nadie lo pisa.
 *
 * Reglas que el documento no rompe: no cita artículos de la ley (cada
 * sección pide verificar contra el texto vigente), no lleva valores de datos
 * ni de configuración, y no lleva nada que cambie entre corridas (sin fecha
 * de generación), para que `--check` en el CI solo falle cuando el código
 * cambió de verdad.
 */
final class GeneradorDeRegistro
{
    public const PENDIENTE = 'POR COMPLETAR POR EL RESPONSABLE';

    public const ENCABEZADO = '> Borrador técnico generado desde el código; no constituye el registro de actividades de tratamiento hasta su validación jurídica.';

    public const NOTA = '_Verificar contra el texto vigente._';

    /** Bloques que se regeneran, en el orden en que aparecen. */
    public const BLOQUES = ['modelos', 'finalidades', 'retencion', 'medidas'];

    /**
     * Cita de un artículo en cualquiera de sus formas habituales: «artículo 5»,
     * «articulo 5», «artículos 5 y 6», «art. 5», «Art 5», «arts. 5».
     */
    private const CITA_DE_ARTICULO = '/\bart(?:[íi]culos?|s?\.?)\s*\d/iu';

    /** @var list<ModeloDescrito>|null */
    private ?array $modelos = null;

    /** @var list<string>|null */
    private ?array $prunes = null;

    /**
     * @param  array<string, mixed>  $rat  Salida de `privacidad:rat --json`, ya decodificada.
     * @param  string|null  $consola  Ruta de `routes/console.php`; puede no existir.
     */
    public function __construct(
        private ExploradorDeModelos $explorador,
        private array $rat,
        private ?string $consola,
    ) {}

    /**
     * Contenido de cada bloque, sin sus marcadores.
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
     * Documento completo para un sistema que todavía no tiene registro.
     */
    public function plantilla(): string
    {
        $b = $this->bloques();
        $p = '**'.self::PENDIENTE.'**';
        $sistema = (string) ($this->rat['sistema'] ?? '');

        $secciones = [
            '# Registro de actividades de tratamiento: '.$sistema,
            self::ENCABEZADO,
            $this->seccion(1, 'Responsable y delegado', "Responsable del tratamiento, sus datos de contacto y delegado de protección de datos: {$p}"),
            $this->seccion(2, 'Modelos, tablas y categorías', $this->conMarcadores('modelos', $b['modelos'])),
            $this->seccion(3, 'Finalidades y bases de licitud', $this->conMarcadores('finalidades', $b['finalidades'])),
            $this->seccion(4, 'Retención y eliminación programada', $this->conMarcadores('retencion', $b['retencion'])),
            $this->seccion(5, 'Titulares y destinatarios', "Categorías de titulares: {$p}\n\nDestinatarios y encargados con su rol: {$p}"),
            $this->seccion(6, 'Transferencias y plazos legales', "Transferencias o comunicaciones a terceros: {$p}\n\nPlazos legales de conservación por categoría: {$p}"),
            $this->seccion(7, 'Datos sensibles: justificación', "Justificación de cada dato sensible que trata el sistema (las columnas marcadas como dato sensible en la sección 2): {$p}"),
            $this->seccion(8, 'Medidas técnicas con evidencia', $this->conMarcadores('medidas', $b['medidas'])),
        ];

        return implode("\n\n", $secciones)."\n";
    }

    /**
     * Reemplaza solo lo que hay entre cada par de marcadores y deja el resto
     * del documento byte a byte. Un bloque cuyo marcador falta no se agrega:
     * quien lo borró a mano lo decidió así, y `faltantes()` lo informa.
     */
    public function fusionar(string $existente): string
    {
        foreach ($this->bloques() as $nombre => $contenido) {
            $existente = (string) preg_replace_callback(
                $this->patron($nombre),
                fn (array $m): string => $m[1]."\n".$contenido."\n".$m[3],
                $existente,
                1,
            );
        }

        return $existente;
    }

    /**
     * Bloques cuyos marcadores no están en el documento.
     *
     * @return list<string>
     */
    public function faltantes(string $existente): array
    {
        return array_values(array_filter(
            self::BLOQUES,
            fn (string $nombre): bool => preg_match($this->patron($nombre), $existente) !== 1,
        ));
    }

    /**
     * Bloques cuyo contenido difiere del generado, más los que faltan.
     *
     * @return list<string>
     */
    public function desactualizados(string $existente): array
    {
        $distintos = [];

        foreach ($this->bloques() as $nombre => $contenido) {
            if (preg_match($this->patron($nombre), $existente, $m) !== 1 || trim($m[2]) !== trim($contenido)) {
                $distintos[] = $nombre;
            }
        }

        return $distintos;
    }

    private function seccion(int $n, string $titulo, string $cuerpo): string
    {
        return "## {$n}. {$titulo}\n\n".self::NOTA."\n\n".$cuerpo;
    }

    private function conMarcadores(string $nombre, string $contenido): string
    {
        return "<!-- auto:{$nombre}:inicio -->\n{$contenido}\n<!-- auto:{$nombre}:fin -->";
    }

    private function patron(string $nombre): string
    {
        return '/(<!-- auto:'.preg_quote($nombre, '/').':inicio -->)(.*?)(<!-- auto:'.preg_quote($nombre, '/').':fin -->)/s';
    }

    /**
     * @return list<ModeloDescrito>
     */
    private function modelos(): array
    {
        return $this->modelos ??= $this->explorador->descubrir();
    }

    private function bloqueModelos(): string
    {
        $modelos = $this->modelos();

        if ($modelos === []) {
            $dirs = implode(', ', array_map(fn (string $d): string => self::relativa($d), $this->explorador->directorios()));

            return "No se detectaron modelos en: {$dirs}.";
        }

        $partes = [];
        foreach ($modelos as $modelo) {
            $filas = ['| Columna | Categoría | Confirmación |', '|---|---|---|'];

            foreach ($modelo->columnas as $columna) {
                $cifrado = 'cifrado: '.($columna->cifrada ? 'sí' : 'no');
                $categoria = $columna->categoria;

                $celda = $categoria !== null ? $categoria->etiqueta().' (sugerido), '.$cifrado : 'sin categoría sugerida, '.$cifrado;
                $confirmacion = $categoria === null ? '—' : 'sugerido: CONFIRMAR'
                    .($categoria->esSensible() ? ' · dato sensible (sugerido): justificar en la sección 7' : '');

                $filas[] = '| '.self::celda($columna->nombre).' | '.$celda.' | '.$confirmacion.' |';
            }

            $partes[] = '### '.$modelo->nombreCorto().' (tabla `'.$modelo->tabla."`)\n\n".implode("\n", $filas);
        }

        $partes[] = 'Las columnas marcadas `cifrado: sí` usan cifrado en reposo.';

        return implode("\n\n", $partes);
    }

    private function bloqueFinalidades(): string
    {
        $finalidades = is_array($this->rat['finalidades'] ?? null) ? $this->rat['finalidades'] : [];
        $p = '**'.self::PENDIENTE.'**';

        if ($finalidades === []) {
            return "`privacidad:rat` no declara finalidades: {$p}";
        }

        $filas = [
            '| Código | Nombre | Base de licitud | Norma habilitante | Categorías | Retención (meses) | Estado | Finalidad en lenguaje del titular |',
            '|---|---|---|---|---|---|---|---|',
        ];

        foreach ($finalidades as $f) {
            $f = is_array($f) ? $f : [];
            $base = (string) ($f['base_licitud'] ?? '');
            $norma = trim((string) ($f['norma_habilitante'] ?? ''));
            $categorias = array_map(
                fn (mixed $c): string => CategoriaDato::tryFrom((string) $c)?->etiqueta() ?? (string) $c,
                is_array($f['categorias_datos'] ?? null) ? $f['categorias_datos'] : [],
            );
            $retencion = $f['plazo_retencion_meses'] ?? null;

            $filas[] = '| '.implode(' | ', [
                self::celda((string) ($f['codigo'] ?? '')),
                self::celda((string) ($f['nombre'] ?? '')),
                self::celda(BaseLicitud::tryFrom($base)?->etiqueta() ?? $base),
                // Una norma que cita un artículo no se copia: el documento no
                // da por buena una cita que nadie verificó contra el texto
                // vigente. Queda pendiente para el responsable.
                ($norma === '' || preg_match(self::CITA_DE_ARTICULO, $norma) === 1) ? $p : self::celda($norma),
                $categorias === [] ? '—' : self::celda(implode(', ', $categorias)),
                is_numeric($retencion) ? (string) $retencion : $p,
                ($f['activa'] ?? true) ? 'Vigente' : 'Dada de baja',
                $p,
            ]).' |';
        }

        return "Datos tomados de `privacidad:rat` (tabla de finalidades del sistema).\n\n".implode("\n", $filas);
    }

    private function bloqueRetencion(): string
    {
        $prunes = $this->prunes();

        $lista = $prunes === []
            ? 'No se detectó ningún prune programado en `routes/console.php`.'
            : "Prunes programados en `routes/console.php`:\n\n".implode("\n", array_map(fn (string $s): string => '- `'.str_replace('`', "'", $s).'`', $prunes));

        return $lista."\n\nLos plazos legales de conservación van en la sección 6.";
    }

    private function bloqueMedidas(): string
    {
        $modelos = $this->modelos();
        $columnas = array_sum(array_map(fn (ModeloDescrito $m): int => $m->columnasCifradas(), $modelos));
        $conCifrado = count(array_filter($modelos, fn (ModeloDescrito $m): bool => $m->columnasCifradas() > 0));
        $sin = 'sin evidencia detectada';

        $hora = trim((string) config('privacidad.retencion.hora', ''));

        $medidas = [
            'Cifrado en reposo de columnas' => $columnas > 0
                ? sprintf('%d %s en %d %s', $columnas, $columnas === 1 ? 'columna cifrada' : 'columnas cifradas', $conCifrado, $conCifrado === 1 ? 'modelo' : 'modelos')
                : $sin,
            'Respaldo cifrado' => trim((string) config('backup.backup.password', '')) !== '' ? 'config backup.backup.password configurada' : $sin,
            'Retención automática agendada' => match (true) {
                $hora !== '' => 'privacidad.retencion.hora configurada',
                $this->prunes() !== [] => 'prune programado en routes/console.php',
                default => $sin,
            },
            'Registro de actividad (auditoría)' => file_exists(config_path('activitylog.php')) ? 'config/activitylog.php presente' : $sin,
            'Disco de evidencia ARCOP configurado' => trim((string) config('privacidad.disco_evidencia', '')) !== '' ? 'privacidad.disco_evidencia configurado' : $sin,
        ];

        $filas = ['| Medida | Evidencia |', '|---|---|'];
        foreach ($medidas as $medida => $evidencia) {
            $filas[] = "| {$medida} | {$evidencia} |";
        }

        return implode("\n", $filas);
    }

    /**
     * Sentencias de `routes/console.php` que agendan un prune.
     *
     * Los comentarios se quitan antes de partir por `;`: un prune comentado
     * no está agendado y no puede figurar como medida.
     *
     * @return list<string>
     */
    private function prunes(): array
    {
        if ($this->prunes !== null) {
            return $this->prunes;
        }

        if ($this->consola === null || ! is_file($this->consola)) {
            return $this->prunes = [];
        }

        $codigo = '';
        foreach (PhpToken::tokenize((string) file_get_contents($this->consola)) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])) {
                $codigo .= $token->text;
            }
        }

        $sentencias = [];
        foreach (explode(';', $codigo) as $sentencia) {
            $sentencia = trim((string) preg_replace('/\s+/', ' ', $sentencia));

            if (stripos($sentencia, 'prune') !== false && stripos($sentencia, 'schedule') !== false) {
                $sentencias[] = $sentencia;
            }
        }

        return $this->prunes = $sentencias;
    }

    /**
     * Ruta relativa a la raíz del sistema: el documento se versiona y no
     * puede llevar rutas de la máquina donde se generó.
     */
    public static function relativa(string $ruta): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/');
        $ruta = str_replace('\\', '/', $ruta);

        if ($ruta === $base) {
            return '.';
        }

        if (str_starts_with($ruta, $base.'/')) {
            return substr($ruta, strlen($base) + 1);
        }

        // Fuera de la raíz: ruta relativa con `..`, nunca la absoluta.
        $desde = array_values(array_filter(explode('/', $base), fn (string $p): bool => $p !== ''));
        $hacia = array_values(array_filter(explode('/', $ruta), fn (string $p): bool => $p !== ''));

        $comun = 0;
        while (isset($desde[$comun], $hacia[$comun]) && $desde[$comun] === $hacia[$comun]) {
            $comun++;
        }

        return implode('/', array_merge(array_fill(0, count($desde) - $comun, '..'), array_slice($hacia, $comun)));
    }

    private static function celda(string $texto): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], $texto);
    }
}
