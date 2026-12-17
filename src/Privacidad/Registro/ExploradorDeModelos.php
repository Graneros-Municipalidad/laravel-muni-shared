<?php

namespace Muni\Shared\Privacidad\Registro;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Casts\EncryptedSeguro;
use Muni\Shared\Privacidad\CifradoCast;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Descubre los modelos Eloquent del sistema y describe sus columnas.
 *
 * Lee NOMBRES (de clases, tablas y columnas), nunca filas: el registro de
 * tratamiento no puede convertirse en una copia de los datos que describe.
 * Los archivos se leen como texto, no con `include`: un archivo de la carpeta
 * que no sea una clase no se ejecuta solo por estar ahí.
 */
final class ExploradorDeModelos
{
    /** Columnas técnicas que no son datos de un titular. */
    private const EXCLUIDAS = ['id', 'created_at', 'updated_at', 'deleted_at', 'remember_token', 'password', 'email_verified_at'];

    /**
     * @param  list<string>  $directorios
     */
    public function __construct(private array $directorios) {}

    /**
     * @return list<string>
     */
    public function directorios(): array
    {
        return $this->directorios;
    }

    /**
     * @return list<ModeloDescrito>
     */
    public function descubrir(): array
    {
        $modelos = [];

        foreach ($this->clases() as $clase) {
            /** @var Model $modelo */
            $modelo = new $clase;
            $columnas = $this->columnasDe($modelo);

            if ($columnas !== []) {
                $modelos[$clase] = new ModeloDescrito($clase, $modelo->getTable(), $columnas);
            }
        }

        ksort($modelos);

        return array_values($modelos);
    }

    /**
     * @return list<class-string<Model>>
     */
    private function clases(): array
    {
        $clases = [];

        foreach ($this->directorios as $directorio) {
            if (! is_dir($directorio)) {
                continue;
            }

            $archivos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directorio, RecursiveDirectoryIterator::SKIP_DOTS));

            /** @var SplFileInfo $archivo */
            foreach ($archivos as $archivo) {
                if ($archivo->isFile() && $archivo->getExtension() === 'php') {
                    $clase = $this->claseDeclarada((string) file_get_contents($archivo->getPathname()));

                    if ($clase !== null && $this->esModeloConcreto($clase)) {
                        $clases[] = $clase;
                    }
                }
            }
        }

        return array_values(array_unique($clases));
    }

    /**
     * FQCN de la clase que declara el archivo, o null si no declara una clase
     * concreta (abstracta, interfaz, trait o enum).
     */
    private function claseDeclarada(string $codigo): ?string
    {
        if (! preg_match('/^\s*(?:final\s+|readonly\s+)*class\s+(\w+)/m', $codigo, $clase)) {
            return null;
        }

        $namespace = preg_match('/^\s*namespace\s+([\w\\\\]+)\s*;/m', $codigo, $ns) ? $ns[1].'\\' : '';

        return $namespace.$clase[1];
    }

    /**
     * @phpstan-assert-if-true class-string<Model> $clase
     */
    private function esModeloConcreto(string $clase): bool
    {
        if (! class_exists($clase) || ! is_subclass_of($clase, Model::class)) {
            return false;
        }

        return ! (new ReflectionClass($clase))->isAbstract();
    }

    /**
     * @return list<ColumnaDescrita>
     */
    private function columnasDe(Model $modelo): array
    {
        $casts = $modelo->getCasts();

        $nombres = array_merge($this->columnasDelEsquema($modelo), array_keys($casts), $modelo->getFillable());
        $nombres = array_values(array_diff(array_unique($nombres), self::EXCLUIDAS));
        sort($nombres);

        return array_map(fn (string $nombre): ColumnaDescrita => new ColumnaDescrita(
            $nombre,
            $this->esCifrado($casts[$nombre] ?? null),
            CategoriasSugeridas::para($nombre),
        ), $nombres);
    }

    /**
     * @return list<string>
     */
    private function columnasDelEsquema(Model $modelo): array
    {
        // Sin base, o sin la tabla todavía, el registro se arma con lo que
        // declara el modelo: no es motivo para no generar el borrador. Se usa
        // la conexión del propio modelo, que puede no ser la por omisión.
        try {
            $esquema = Schema::connection($modelo->getConnectionName());

            return $esquema->hasTable($modelo->getTable())
                ? array_values(array_map('strval', $esquema->getColumnListing($modelo->getTable())))
                : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function esCifrado(mixed $cast): bool
    {
        if (! is_string($cast) || $cast === '') {
            return false;
        }

        $base = explode(':', $cast, 2)[0];

        return $base === EncryptedSeguro::class
            || $base === CifradoCast::class
            || str_starts_with(mb_strtolower($cast), 'encrypted');
    }
}
