<?php

namespace Muni\Shared\Privacidad\Console;

use Illuminate\Console\Command;
use Muni\Shared\Privacidad\Registro\ExploradorDeModelos;
use Muni\Shared\Privacidad\Registro\GeneradorDeRegistro;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * El borrador del registro de actividades de tratamiento, generado desde el
 * código.
 *
 * El registro es lo primero que pide una fiscalización y lo que más trabajo
 * cuesta mantener a mano: se escribe una vez y queda viejo. Este comando lo
 * arma desde las tres fuentes que no mienten —los modelos del sistema, la
 * tabla de finalidades y `routes/console.php`— y deja las secciones que son
 * afirmaciones jurídicas en manos de quien responde por el sistema.
 *
 * `--check` existe para que el documento no se pudra: en el CI, o antes de
 * un commit, avisa si los bloques generados quedaron viejos. Sale con 1, que
 * es lo que un script puede comprobar sin leer el documento.
 */
class RegistroTratamientoCommand extends Command
{
    protected $signature = 'privacidad:registro
        {--escribir : Escribe el registro en docs/registro-tratamiento.md}
        {--check : Sale 1 si los bloques generados están desactualizados}';

    protected $description = 'Genera el borrador del registro de actividades de tratamiento del sistema';

    public function handle(): int
    {
        $escribir = (bool) $this->option('escribir');
        $revisar = (bool) $this->option('check');

        if ($escribir && $revisar) {
            $this->error('No se puede usar --escribir y --check a la vez: uno escribe el archivo y el otro lo compara.');

            return self::INVALID;
        }

        $sistema = trim((string) config('privacidad.sistema'));

        if ($sistema === '') {
            // Sin sistema no hay registro: un documento que no dice de qué
            // sistema habla no se puede ni archivar ni presentar. Y no se
            // adivina el nombre desde el código, porque el nombre del sistema
            // es una decisión de la municipalidad.
            $this->error('No hay sistema identificado. Configurá PRIVACIDAD_SISTEMA: un registro de actividades de tratamiento sin sistema no dice de quién habla.');

            return self::INVALID;
        }

        $generador = $this->generador();

        if ($revisar) {
            return $this->revisar($generador);
        }

        if ($escribir) {
            return $this->escribir($generador);
        }

        // Sin banderas el documento sale por pantalla y no se escribe nada:
        // el comando no toca el disco de la app sin que se lo pidan.
        $this->output->writeln($generador->plantilla(), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * Escribe el registro.
     *
     * Si el archivo no existe, se crea con la plantilla entera. Si existe, se
     * regeneran solo los bloques `auto:` y el texto humano queda intacto: un
     * `--escribir` de más no puede borrar lo que escribió una persona.
     */
    private function escribir(GeneradorDeRegistro $generador): int
    {
        $ruta = $this->ruta();

        if (! is_file($ruta)) {
            $directorio = dirname($ruta);

            if (! is_dir($directorio) && ! @mkdir($directorio, 0755, true) && ! is_dir($directorio)) {
                $this->error('No se pudo crear el directorio '.GeneradorDeRegistro::rutaRelativa($directorio).'.');

                return self::FAILURE;
            }

            $contenido = $generador->plantilla();
        } else {
            $existente = @file_get_contents($ruta);

            // Un archivo que no se puede leer NO se sobreescribe con un
            // contenido vacío: se sale con error. Perder el registro de un
            // sistema entero por un permiso mal puesto sería el peor
            // resultado posible de un comando que solo escribe un borrador.
            if ($existente === false) {
                $this->error('No se pudo leer '.GeneradorDeRegistro::rutaRelativa($ruta).'.');

                return self::FAILURE;
            }

            $faltantes = $generador->faltantes($existente);
            $contenido = $generador->fusionar($existente);

            foreach ($faltantes as $nombre) {
                $this->warn("El bloque «{$nombre}» no tiene marcadores en el archivo: no se actualizó.");
            }
        }

        if (@file_put_contents($ruta, $contenido) === false) {
            $this->error('No se pudo escribir '.GeneradorDeRegistro::rutaRelativa($ruta).'.');

            return self::FAILURE;
        }

        $this->info('Registro escrito en '.GeneradorDeRegistro::rutaRelativa($ruta).'.');

        return self::SUCCESS;
    }

    /**
     * Compara el archivo con lo que se generaría hoy.
     */
    private function revisar(GeneradorDeRegistro $generador): int
    {
        $ruta = $this->ruta();

        if (! is_file($ruta)) {
            $this->error('No existe '.GeneradorDeRegistro::rutaRelativa($ruta).'. Generalo con: php artisan privacidad:registro --escribir');

            return self::FAILURE;
        }

        $existente = @file_get_contents($ruta);

        if ($existente === false) {
            $this->error('No se pudo leer '.GeneradorDeRegistro::rutaRelativa($ruta).'.');

            return self::FAILURE;
        }

        $desactualizados = $generador->desactualizados($existente);

        if ($desactualizados !== []) {
            $this->error('El registro está desactualizado en los bloques: '.implode(', ', $desactualizados).'.');

            return self::FAILURE;
        }

        $this->info('El registro está al día.');

        return self::SUCCESS;
    }

    private function generador(): GeneradorDeRegistro
    {
        return new GeneradorDeRegistro(
            new ExploradorDeModelos($this->directoriosDeModelos()),
            $this->rat(),
            $this->consola(),
        );
    }

    /**
     * El RAT se le pide al comando que ya sabe exportarlo, en vez de volver a
     * consultar la tabla de finalidades: una sola fuente de verdad.
     *
     * No se usa `Artisan::call()` porque eso reemplaza el búfer de salida de
     * la consola —el que `Artisan::output()` devuelve— por el del comando
     * anidado, y el documento que este comando imprime se perdía. Con
     * `find()` + `run()` el comando anidado corre con su propio búfer y el de
     * afuera queda intacto.
     *
     * @return array<string, mixed>
     */
    private function rat(): array
    {
        $aplicacion = $this->getApplication();

        if ($aplicacion === null || ! $aplicacion->has('privacidad:rat')) {
            return [];
        }

        $buffer = new BufferedOutput;
        $entrada = new ArrayInput(['--json' => true]);
        $entrada->setInteractive(false);

        $aplicacion->find('privacidad:rat')->run($entrada, $buffer);

        $decodificado = json_decode(trim($buffer->fetch()), true);

        if (! is_array($decodificado)) {
            return [];
        }

        /** @var array<string, mixed> $rat */
        $rat = $decodificado;

        return $rat;
    }

    /**
     * @return list<string>
     */
    private function directoriosDeModelos(): array
    {
        $directorios = [];

        foreach ((array) config('privacidad.registro.modelos', [app_path('Models')]) as $directorio) {
            if (is_string($directorio) && $directorio !== '') {
                $directorios[] = $directorio;
            }
        }

        return $directorios;
    }

    private function ruta(): string
    {
        return (string) config('privacidad.registro.ruta', base_path('docs/registro-tratamiento.md'));
    }

    private function consola(): string
    {
        return (string) config('privacidad.registro.consola', base_path('routes/console.php'));
    }
}
