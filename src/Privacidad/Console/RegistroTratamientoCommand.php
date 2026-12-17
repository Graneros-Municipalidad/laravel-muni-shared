<?php

namespace Muni\Shared\Privacidad\Console;

use Illuminate\Console\Command;
use Muni\Shared\Privacidad\Registro\ExploradorDeModelos;
use Muni\Shared\Privacidad\Registro\GeneradorDeRegistro;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Genera el borrador técnico del registro de actividades de tratamiento en
 * `docs/registro-tratamiento.md`.
 *
 * Sin opciones lo imprime. Con `--escribir` lo crea o, si ya existe, regenera
 * solo los bloques automáticos y deja intacto lo que escribió el responsable.
 * Con `--check` sale 1 si los bloques automáticos quedaron atrás del código
 * (un modelo o un cast nuevo), para que el CI lo detecte.
 *
 * Configuración opcional (no se declara en `config/privacidad.php`):
 * `privacidad.registro.ruta`, `privacidad.registro.modelos` (lista de
 * carpetas) y `privacidad.registro.consola`.
 */
class RegistroTratamientoCommand extends Command
{
    protected $signature = 'privacidad:registro
        {--escribir : Escribe docs/registro-tratamiento.md}
        {--check : Sale 1 si los bloques generados están desactualizados}';

    protected $description = 'Genera el borrador del registro de actividades de tratamiento desde el código';

    public function handle(): int
    {
        if ($this->option('escribir') && $this->option('check')) {
            $this->error('Usa --escribir o --check, no los dos a la vez.');

            return 2;
        }

        // Sin sistema identificado no hay documento válido: el título y las
        // finalidades dependen de él.
        if (trim((string) config('privacidad.sistema')) === '') {
            $this->error('Falta PRIVACIDAD_SISTEMA: sin sistema identificado no se puede generar el registro.');

            return 2;
        }

        $rat = $this->rat();
        if ($rat === null) {
            $this->error('privacidad:rat no entregó un JSON válido.');

            return 2;
        }

        $directorios = array_values(array_map('strval', (array) config('privacidad.registro.modelos', [app_path('Models')])));
        $consola = config('privacidad.registro.consola', base_path('routes/console.php'));
        $generador = new GeneradorDeRegistro(new ExploradorDeModelos($directorios), $rat, is_string($consola) ? $consola : null);

        $ruta = (string) config('privacidad.registro.ruta', base_path('docs/registro-tratamiento.md'));
        $relativa = GeneradorDeRegistro::relativa($ruta);

        if ($this->option('check')) {
            return $this->comprobar($generador, $ruta, $relativa);
        }

        if ($this->option('escribir')) {
            return $this->escribir($generador, $ruta, $relativa);
        }

        $this->output->write($generador->plantilla());

        return 0;
    }

    private function comprobar(GeneradorDeRegistro $generador, string $ruta, string $relativa): int
    {
        $existente = $this->leer($ruta);
        if ($existente === null) {
            $this->error("No existe {$relativa}: genéralo con `php artisan privacidad:registro --escribir`.");

            return 1;
        }

        $desactualizados = $generador->desactualizados($existente);
        if ($desactualizados !== []) {
            $this->error("{$relativa} está desactualizado en: ".implode(', ', $desactualizados).'. Regenéralo con `php artisan privacidad:registro --escribir`.');

            return 1;
        }

        $this->info("{$relativa} está al día.");

        return 0;
    }

    private function escribir(GeneradorDeRegistro $generador, string $ruta, string $relativa): int
    {
        if (file_exists($ruta)) {
            $existente = $this->leer($ruta);

            // Un archivo que existe pero no se puede leer no se trata como
            // vacío: escribir encima borraría lo que redactó el responsable.
            if ($existente === null) {
                $this->error("No se pudo leer {$relativa}; no se escribió nada.");

                return 1;
            }

            $faltantes = $generador->faltantes($existente);
            if ($faltantes !== []) {
                $this->warn('Faltan los marcadores de: '.implode(', ', $faltantes).'. Esos bloques no se regeneran.');
            }

            file_put_contents($ruta, $generador->fusionar($existente));
        } else {
            if (! is_dir(dirname($ruta))) {
                mkdir(dirname($ruta), 0755, true);
            }

            file_put_contents($ruta, $generador->plantilla());
        }

        $this->info("Registro escrito en {$relativa}.");

        return 0;
    }

    private function leer(string $ruta): ?string
    {
        if (! is_file($ruta) || ! is_readable($ruta)) {
            return null;
        }

        $contenido = file_get_contents($ruta);

        return $contenido === false ? null : $contenido;
    }

    /**
     * El RAT sale del propio `privacidad:rat --json`: no se reimplementa la
     * consulta de finalidades.
     *
     * Se corre con un búfer propio y no con `Artisan::call()`: esa llamada
     * anidada reemplaza el búfer de salida de la consola, y quien llamó a
     * `privacidad:registro` con `Artisan::call()` perdería el documento.
     *
     * @return array<string, mixed>|null
     */
    private function rat(): ?array
    {
        $buffer = new BufferedOutput;
        $this->getApplication()?->find('privacidad:rat')->run(new ArrayInput(['--json' => true]), $buffer);

        $datos = json_decode($buffer->fetch(), true);

        return is_array($datos) ? $datos : null;
    }
}
