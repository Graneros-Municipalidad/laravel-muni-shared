<?php

namespace Muni\Shared\Privacidad\Registro;

use FilesystemIterator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Casts\EncryptedSeguro;
use Muni\Shared\Privacidad\CifradoCast;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * Los modelos del sistema, leídos del código y no de la base.
 *
 * Lee los archivos como TEXTO y nunca los incluye: un `require` de un modelo
 * ajeno al proceso que genera el documento ejecutaría código de la aplicación
 * (y sus efectos colaterales) dentro de un comando que solo tiene que leer un
 * directorio. Con el texto alcanza: el nombre de la clase y de la tabla están
 * en el archivo, y el resto se le pregunta al modelo ya cargado por el
 * autoloader de Composer.
 *
 * Y lo que se lee son NOMBRES: clases, tablas y columnas. Nunca una fila. El
 * registro de actividades de tratamiento describe el tratamiento, no muestra
 * los datos tratados.
 */
final class ExploradorDeModelos
{
    /**
     * Columnas que no dicen nada del tratamiento: las de infraestructura y las
     * de credenciales. `password` y `email_verified_at` además están cifradas
     * o hasheadas por diseño, así que declararlas acá sería inventar.
     */
    private const EXCLUIDAS = [
        'id',
        'created_at',
        'updated_at',
        'deleted_at',
        'remember_token',
        'password',
        'email_verified_at',
    ];

    /**
     * @param  list<string>  $directorios  dónde buscar los modelos
     */
    public function __construct(private readonly array $directorios) {}

    /**
     * @return list<string>
     */
    public function directorios(): array
    {
        return $this->directorios;
    }

    /**
     * Los modelos concretos del sistema, con sus columnas.
     *
     * @return list<ModeloDescrito>
     */
    public function descubrir(): array
    {
        $modelos = [];

        foreach ($this->archivos() as $archivo) {
            $clase = $this->claseDe($archivo);

            if ($clase === null || ! class_exists($clase)) {
                continue;
            }

            // Solo modelos de Eloquent: una clase cualquiera en el mismo
            // directorio no trata datos por el simple hecho de estar al lado.
            if (! is_subclass_of($clase, Model::class)) {
                continue;
            }

            if ((new ReflectionClass($clase))->isAbstract()) {
                continue;
            }

            $modelo = $this->instanciar($clase);

            if ($modelo === null) {
                continue;
            }

            $columnas = $this->columnasDe($modelo);

            // Un modelo sin columnas no aporta nada al documento: se documenta
            // lo que se trata, no lo que existe.
            if ($columnas === []) {
                continue;
            }

            $modelos[] = new ModeloDescrito($clase, $modelo->getTable(), $columnas);
        }

        // Orden alfabético: el documento es un archivo versionado y tiene que
        // ser idéntico en todas las máquinas, o `--check` daría falso positivo
        // por el orden en que el sistema de archivos entregó los archivos.
        usort(
            $modelos,
            fn (ModeloDescrito $a, ModeloDescrito $b): int => strcmp($a->clase, $b->clase),
        );

        return $modelos;
    }

    /**
     * Los archivos PHP de los directorios configurados.
     *
     * @return list<string>
     */
    private function archivos(): array
    {
        $archivos = [];

        foreach ($this->directorios as $directorio) {
            if (! is_dir($directorio)) {
                continue;
            }

            try {
                $iterador = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directorio, FilesystemIterator::SKIP_DOTS),
                );

                foreach ($iterador as $archivo) {
                    /** @var SplFileInfo $archivo */
                    if ($archivo->isFile() && strtolower($archivo->getExtension()) === 'php') {
                        $archivos[] = $archivo->getPathname();
                    }
                }
            } catch (Throwable) {
                // Un directorio ilegible no es motivo para abortar el
                // documento: se sigue con los demás.
            }
        }

        $archivos = array_values(array_unique($archivos));
        sort($archivos);

        return $archivos;
    }

    /**
     * El FQCN de la clase que declara el archivo, o null si no declara una.
     *
     * Se leen el namespace y el nombre de la clase del texto. Las clases
     * abstractas se descartan acá: no se instancian, y un modelo abstracto no
     * tiene tabla propia que documentar.
     */
    private function claseDe(string $archivo): ?string
    {
        $contenido = @file_get_contents($archivo);

        if ($contenido === false) {
            return null;
        }

        if (! preg_match('/^\s*namespace\s+([^;]+);/m', $contenido, $namespace)) {
            return null;
        }

        // `abstract class`, `final class` y `readonly class` son la misma
        // declaración con modificadores: el grupo de los modificadores dice
        // si la clase es instanciable.
        if (! preg_match('/^\s*((?:(?:final|abstract|readonly)\s+)*)class\s+(\w+)/mi', $contenido, $clase)) {
            return null;
        }

        if (stripos($clase[1], 'abstract') !== false) {
            return null;
        }

        return trim($namespace[1]).'\\'.$clase[2];
    }

    /**
     * Instancia el modelo para preguntarle su tabla y sus casts.
     *
     * @param  class-string<Model>  $clase
     */
    private function instanciar(string $clase): ?Model
    {
        try {
            return new $clase;
        } catch (Throwable) {
            // Un modelo que no se puede instanciar (constructor con
            // argumentos, dependencia faltante) se salta: el documento sale
            // con los demás, no con una excepción.
            return null;
        }
    }

    /**
     * Las columnas del modelo: las del esquema si la tabla existe, más las
     * que el modelo declara en sus casts y en su `$fillable`.
     *
     * La unión de las tres es lo que evita el otro error de estos documentos:
     * una columna que el modelo usa pero que todavía no está en el esquema
     * (recién agregada, migración pendiente) es tan parte del tratamiento
     * como una que ya está en la base.
     *
     * @return list<ColumnaDescrita>
     */
    private function columnasDe(Model $modelo): array
    {
        $tabla = $modelo->getTable();
        $casts = $modelo->getCasts();

        $nombres = [];

        if (Schema::hasTable($tabla)) {
            try {
                foreach (Schema::getColumnListing($tabla) as $columna) {
                    $nombres[(string) $columna] = true;
                }
            } catch (Throwable) {
                // Un esquema que no se puede leer no invalida el modelo: sus
                // casts y su `$fillable` siguen diciendo lo que declaran.
            }
        }

        foreach (array_keys($casts) as $columna) {
            $nombres[(string) $columna] = true;
        }

        foreach ($modelo->getFillable() as $columna) {
            $nombres[(string) $columna] = true;
        }

        $columnas = [];

        foreach (array_keys($nombres) as $nombre) {
            if (in_array($nombre, self::EXCLUIDAS, true)) {
                continue;
            }

            $columnas[] = new ColumnaDescrita(
                $nombre,
                $this->esCifrada($casts[$nombre] ?? null),
                CategoriasSugeridas::para($nombre),
            );
        }

        usort(
            $columnas,
            fn (ColumnaDescrita $a, ColumnaDescrita $b): int => strcmp($a->nombre, $b->nombre),
        );

        return $columnas;
    }

    /**
     * Si la columna se cifra en reposo.
     *
     * Son tres formas de decirlo en el código de una app: el cast propio del
     * paquete, el `CifradoCast` (con o sin sufijo de formato) y el `encrypted`
     * nativo de Laravel. Las tres se reconocen; ninguna más, porque un cast
     * que no sea de cifrado no se puede dar por cifrado.
     */
    private function esCifrada(mixed $cast): bool
    {
        if (! is_string($cast)) {
            return false;
        }

        $cast = trim($cast);

        if ($cast === EncryptedSeguro::class || $cast === CifradoCast::class) {
            return true;
        }

        if (str_starts_with($cast, CifradoCast::class.':')) {
            return true;
        }

        // El `encrypted` nativo de Laravel: `encrypted`, `encrypted:array`,
        // `encrypted:collection`, `encrypted:object`, `encrypted:json`…
        return str_starts_with(strtolower($cast), 'encrypted');
    }
}
