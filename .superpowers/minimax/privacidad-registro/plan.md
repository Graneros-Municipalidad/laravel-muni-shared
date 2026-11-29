# Plan: `privacidad:registro`, generador de docs/registro-tratamiento.md (laravel-muni-shared)

## Estado del repo
- Worktree `~/ai-worktrees/privacidad-registro/laravel-muni-shared`, rama `feature/privacidad-registro-20261128` desde `origin/develop` (0e6bbcc). Trabajar SOLO ahí.
- Commits con `git commit --only -- <rutas>`. Nunca `--no-verify`, nunca tocar `.githooks/`, sin tags ni versión.
- Paquete (no app): PHP ^8.3, illuminate ^11|^12|^13, Pest ^3|^4, Testbench. `phpstan.neon` = nivel 5 sobre `src` (el del repo manda). Pint con `pint.json`.
- Alcance acordado por César: SOLO el generador. El simulacro de restauración y la integración al scaffold NO entran.

## Diagnóstico
1. `src/Privacidad/Console/ExportarRatCommand.php` (`privacidad:rat {--json}`): ya emite `sistema`, `responsable`, `finalidades[]` (`codigo`, `nombre`, `base_licitud` valor del enum, `norma_habilitante`, `excepcion_dato_sensible`, `activa`, `plazo_retencion_meses`, `categorias_datos`, `encargados`), `advertencias`. Con `PRIVACIDAD_SISTEMA` vacío devuelve exit 1. Incluye `generado_en` (timestamp): el generador NUNCA debe imprimirlo (rompería `--check`).
2. `src/Privacidad/CategoriaDato.php` (enum, `etiqueta()`, `esSensible()`) y `src/Privacidad/BaseLicitud.php` (enum, `etiqueta()`): se reutilizan, no se duplican.
3. Casts que significan «cifrado en reposo»: `Muni\Shared\Casts\EncryptedSeguro`, `Muni\Shared\Privacidad\CifradoCast` (con o sin sufijo `:array`) y el nativo `encrypted` (`encrypted:array`, `encrypted:collection`, `encrypted:object`, `encrypted:json`...).
4. `src/MuniSharedServiceProvider.php:101-110`: los comandos se registran dentro de `if ($this->app->runningInConsole())`; ahí va el nuevo.
5. `config/privacidad.php`: no se toca. Las claves nuevas se leen con `config('privacidad.registro.X', <defecto>)` sin declararlas en el archivo.
6. `tests/TestCase.php`: Testbench + SQLite en memoria + RefreshDatabase; carga las migraciones de privacidad (tabla de finalidades). `tests/Privacidad/ExportarRatTest.php` muestra cómo crear una `Finalidad` y usar `Artisan::call`/`Artisan::output`.
7. La «tabla fija» de categorías por nombre de columna NO existe en el spec (solo dice «categorías sugeridas por el nombre de columna»). Se define abajo, conservadora, y queda documentada en el informe para validación.

## Patrones de diseño (Refactoring Guru)
¿Amerita un patrón? No. Razón: es un generador de documento con una plantilla fija y cuatro bloques; no hay familias de algoritmos intercambiables ni jerarquías que justifiquen Strategy, Template Method u otro. Se separa la lógica en clases pequeñas (value objects `ModeloDescrito`/`ColumnaDescrita`, explorador, generador) por testabilidad y para mantener el comando delgado, sin nombrar un patrón.

## Reglas legales (no negociables, el test las fija)
- Encabezado fijo literal, primera línea de contenido del documento: `> Borrador técnico generado desde el código; no constituye el registro de actividades de tratamiento hasta su validación jurídica.`
- Constante literal `POR COMPLETAR POR EL RESPONSABLE` (en negrita en el documento: `**POR COMPLETAR POR EL RESPONSABLE**`). Responsable, delegado, finalidad en lenguaje del titular, base de licitud y norma habilitante (si no vienen de `privacidad:rat`), titulares, destinatarios, transferencias, plazos legales y justificación de datos sensibles se escriben así y NUNCA se deducen.
- NO citar artículos de la ley (nada de «art. N» ni «artículo N»). Cada sección (`## N. ...`) lleva la nota `Verificar contra el texto vigente.` (el test busca «verificar contra el texto vigente», sin distinguir mayúsculas).
- Categorías deducidas por nombre de columna: siempre marcadas `sugerido: CONFIRMAR`.
- El documento NUNCA incluye valores de datos: se leen nombres de modelos, tablas y columnas; JAMÁS se hace `select` de filas.
- Sin timestamps ni nada no determinista dentro de los bloques `auto:` (si no, `--check` fallaría siempre). Orden alfabético estable.

## Diseño

### Estructura del documento (las secciones 5, 6 y 7 son humanas y llevan POR COMPLETAR)
```
# Registro de actividades de tratamiento: <sistema>
> Borrador técnico generado desde el código; ...(encabezado fijo)
## 1. Responsable y delegado            (humano) POR COMPLETAR
## 2. Modelos, tablas y categorías      <!-- auto:modelos:inicio --> ... <!-- auto:modelos:fin -->
## 3. Finalidades y bases de licitud    <!-- auto:finalidades:... -->
## 4. Retención y eliminación programada <!-- auto:retencion:... -->
## 5. Titulares y destinatarios         (humano) POR COMPLETAR
## 6. Transferencias y plazos legales   (humano) POR COMPLETAR
## 7. Datos sensibles: justificación    (humano) POR COMPLETAR
## 8. Medidas técnicas con evidencia    <!-- auto:medidas:... -->
```
Cada `## N.` seguido de la línea `_Verificar contra el texto vigente._`. El título H1 usa `config('privacidad.sistema')`.
Formato exacto de los marcadores: `<!-- auto:NOMBRE:inicio -->` y `<!-- auto:NOMBRE:fin -->`, cada uno en su línea.

### Clases nuevas en `src/Privacidad/Registro/` (namespace `Muni\Shared\Privacidad\Registro`)
- `ColumnaDescrita` (final readonly): `string $nombre`, `bool $cifrada`, `?CategoriaDato $categoria`.
- `ModeloDescrito` (final readonly): `string $clase`, `string $tabla`, `list<ColumnaDescrita> $columnas`.
- `CategoriasSugeridas::para(string $columna): ?CategoriaDato`. Se parte el nombre por `_` en tokens en minúscula y se busca el PRIMER token que esté en esta tabla fija (coincidencia por token completo, nunca por subcadena, para no marcar `trutas`):
  - Identificacion: `rut`, `run`, `dni`, `nombre`, `nombres`, `apellido`, `apellidos`, `pasaporte`
  - Contacto: `email`, `correo`, `telefono`, `celular`, `fono`, `direccion`, `domicilio`
  - Discapacidad: `discapacidad`, `credencial`, `pcd`
  - Salud: `diagnostico`, `salud`, `enfermedad`, `medicamento`, `licencia`
  - Biometricos: `huella`, `biometrico`, `biometria`, `facial`
  - OrigenEtnico: `etnia`, `etnico`, `indigena`
  - Socioeconomico: `socioeconomico`, `rsh`, `ingreso`, `ingresos`, `pension`
  - Creencias: `religion`, `creencia`
  - Afiliacion: `sindicato`, `afiliacion`
  Devuelve `null` si ningún token coincide.
- `ExploradorDeModelos`: `__construct(private array $directorios)`; `descubrir(): list<ModeloDescrito>`.
  - Recorre recursivamente cada directorio (`*.php`), lee el archivo como TEXTO (nunca `include`/`require`), extrae con regex `namespace X;` y `class Y` (ignora `abstract class`, `interface`, `trait`, `enum`), arma el FQCN y usa `class_exists($fqcn)` (autoload de composer). Conserva solo subclases concretas de `Illuminate\Database\Eloquent\Model`.
  - Instancia el modelo (`new $clase`), toma `getTable()` y `getCasts()`.
  - Columnas = unión de: columnas del esquema si `Schema::hasTable($tabla)` (con `Schema::getColumnListing`, envuelto en `try/catch (\Throwable)` que cae a vacío), claves de `getCasts()` y `getFillable()`. Excluye `id`, `created_at`, `updated_at`, `deleted_at`, `remember_token`, `password`, `email_verified_at`.
  - `cifrada` = el cast de la columna es `EncryptedSeguro::class`, `CifradoCast::class` (con o sin `:sufijo`) o empieza con `encrypted` (case-insensitive).
  - Ordena modelos por clase y columnas por nombre. Solo incluye modelos que tengan al menos una columna.
- `GeneradorDeRegistro`: `__construct(ExploradorDeModelos $explorador, array $rat, ?string $consola)`.
  - `bloques(): array<string,string>` con las claves `modelos`, `finalidades`, `retencion`, `medidas` (contenido Markdown SIN marcadores).
  - `plantilla(): string` documento completo (con los marcadores y el contenido de cada bloque).
  - `fusionar(string $existente): string`: reemplaza SOLO lo que hay entre cada par de marcadores presentes y deja todo lo demás byte a byte. Un bloque cuyo marcador falta en el existente no se agrega (lo informa `faltantes()`).
  - `desactualizados(string $existente): list<string>`: nombres de bloques cuyo contenido difiere del generado, más los marcadores ausentes.
  - Contenido de cada bloque:
    - `modelos`: por modelo `### <clase corta> (tabla \`<tabla>\`)` y tabla Markdown `| Columna | Categoría | Confirmación |`. Celda categoría: `<etiqueta> (sugerido), cifrado: sí|no` si hay categoría; `sin categoría sugerida, cifrado: sí|no` si no. Confirmación: `sugerido: CONFIRMAR` si hay categoría, `—` si no. Si la categoría `esSensible()` añadir en la celda de Confirmación ` · dato sensible (sugerido): justificar en la sección 7`. Pie: «Las columnas marcadas `cifrado: sí` usan cifrado en reposo.» Sin modelos: «No se detectaron modelos en: <directorios relativos>.»
    - `finalidades` (desde `$rat['finalidades']`, el JSON de `privacidad:rat --json`): tabla `| Código | Nombre | Base de licitud | Norma habilitante | Categorías | Retención (meses) | Estado | Finalidad en lenguaje del titular |`. Base = `BaseLicitud::tryFrom($f['base_licitud'])?->etiqueta() ?? $f['base_licitud']`; Norma = `norma_habilitante` o la constante; Categorías = etiquetas vía `CategoriaDato::tryFrom` unidas por coma; Retención = valor o constante; Estado Vigente/Dada de baja; la última columna SIEMPRE la constante. Línea previa: «Datos tomados de `privacidad:rat` (tabla de finalidades del sistema).» Sin finalidades: la constante y la frase «`privacidad:rat` no declara finalidades».
    - `retencion`: de `$consola` (ruta de `routes/console.php`, puede ser null o inexistente). Se parte el contenido en sentencias por `;`, se conservan las que contengan `prune` (sin distinguir mayúsculas) y `schedule`, se colapsan espacios y se listan como viñetas en código. Sin ninguna: «No se detectó ningún prune programado en `routes/console.php`.» Más la línea: «Los plazos legales de conservación van en la sección 6.»
    - `medidas`: tabla `| Medida | Evidencia |` con comprobaciones (cada una da texto de evidencia o `sin evidencia detectada`; NUNCA valores de configuración):
      1. «Cifrado en reposo de columnas»: evidencia `N columnas cifradas en M modelos` (si N>0).
      2. «Respaldo cifrado»: evidencia `config backup.backup.password configurada` si `trim((string) config('backup.backup.password', '')) !== ''`.
      3. «Retención automática agendada»: `privacidad.retencion.hora configurada` si no está vacía, o `prune programado en routes/console.php` si hubo sentencias.
      4. «Registro de actividad (auditoría)»: `config/activitylog.php presente` si `file_exists(config_path('activitylog.php'))`.
      5. «Disco de evidencia ARCOP configurado»: `privacidad.disco_evidencia configurado` si no está vacío.
  - Las rutas que se mencionan en el documento son relativas a `base_path()`, nunca absolutas.
- `Console/RegistroTratamientoCommand.php`: firma `privacidad:registro {--escribir : Escribe docs/registro-tratamiento.md} {--check : Sale 1 si los bloques generados están desactualizados}`.
  - Ruta del archivo: `config('privacidad.registro.ruta', base_path('docs/registro-tratamiento.md'))`; directorios de modelos: `config('privacidad.registro.modelos', [app_path('Models')])`; consola: `config('privacidad.registro.consola', base_path('routes/console.php'))`.
  - El RAT se obtiene con `Artisan::call('privacidad:rat', ['--json' => true])` + `Artisan::output()` + `json_decode` (reutiliza el comando; no se reimplementa). Si el sistema está vacío (`privacidad.sistema` en blanco) → `$this->error(...)` y exit 2 (no hay documento válido sin sistema).
  - Sin flags: imprime la plantilla completa por stdout, no escribe, exit 0.
  - `--escribir`: si el archivo no existe, crea el directorio y escribe la plantilla; si existe, escribe `fusionar($existente)` (texto humano intacto). Si faltan marcadores, `warn` listándolos (exit 0). Imprime «Registro escrito en <ruta relativa>.».
  - `--check`: archivo ausente → exit 1 con mensaje; si `desactualizados()` no está vacío → exit 1 listando los nombres de bloque; si no → exit 0.
  - `--escribir` con `--check` a la vez → error de uso, exit 2.
  - Nunca imprime valores de datos; solo nombres.
- Registrar `RegistroTratamientoCommand::class` en la lista de `commands([...])` del provider (junto a `ExportarRatCommand::class`).
- `CHANGELOG.md`: bajo `## [Sin publicar]` agregar `### Añadido` con una viñeta que describa `privacidad:registro` y las tres claves `privacidad.registro.*` opcionales. NO cambiar versión ni crear tag.

## Tarea 1: fixtures y tests de aceptación (ROJO)
Archivos a crear:
- `tests/Privacidad/Fixtures/Registro/Ciudadano.php`
- `tests/Privacidad/RegistroTratamientoTest.php`

`tests/Privacidad/Fixtures/Registro/Ciudadano.php`:
```php
<?php

namespace Muni\Shared\Tests\Privacidad\Fixtures\Registro;

use Illuminate\Database\Eloquent\Model;
use Muni\Shared\Casts\EncryptedSeguro;

class Ciudadano extends Model
{
    protected $table = 'ciudadanos_registro';

    protected $fillable = ['rut', 'nombre_completo', 'telefono', 'observaciones'];

    /** @var array<string, string> Casts que un test agrega para simular un modelo nuevo cifrado. */
    public static array $castsExtra = [];

    protected function casts(): array
    {
        return ['rut' => EncryptedSeguro::class, 'observaciones' => 'encrypted'] + self::$castsExtra;
    }
}
```

`tests/Privacidad/RegistroTratamientoTest.php`:
```php
<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Casts\EncryptedSeguro;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Tests\Privacidad\Fixtures\Registro\Ciudadano;

const PENDIENTE = 'POR COMPLETAR POR EL RESPONSABLE';

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/registro-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0700, true);
    $this->ruta = $this->dir.'/registro-tratamiento.md';
    $this->consola = $this->dir.'/console.php';
    Ciudadano::$castsExtra = [];

    config([
        'privacidad.sistema' => 'discapacidad',
        'privacidad.registro.ruta' => $this->ruta,
        'privacidad.registro.modelos' => [__DIR__.'/Fixtures/Registro'],
        'privacidad.registro.consola' => $this->consola,
    ]);
});

afterEach(function () {
    Ciudadano::$castsExtra = [];
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

/** Texto de la sección «## N.» hasta la siguiente. */
function seccion(string $doc, int $n): string
{
    preg_match('/^## '.$n.'\. .*?(?=^## \d+\. |\z)/ms', $doc, $m);

    return $m[0] ?? '';
}

function documento(): string
{
    Artisan::call('privacidad:registro');

    return Artisan::output();
}

it('marca un campo rut con EncryptedSeguro como identificación sugerida y cifrada', function () {
    $doc = documento();

    expect($doc)
        ->toContain('Identificación (sugerido), cifrado: sí')
        ->toContain('sugerido: CONFIRMAR')
        ->toContain('ciudadanos_registro')
        ->toContain('Ciudadano');
});

it('distingue el cast encrypted nativo y las columnas sin cifrar', function () {
    $doc = documento();

    expect($doc)
        ->toMatch('/\| observaciones \| sin categoría sugerida, cifrado: sí/')
        ->toMatch('/\| nombre_completo \| Identificación \(sugerido\), cifrado: no/')
        ->toMatch('/\| telefono \| Datos de contacto \(sugerido\), cifrado: no/');
});

it('las secciones 5, 6 y 7 quedan como POR COMPLETAR y la 1 también', function () {
    $doc = documento();

    foreach ([1, 5, 6, 7] as $n) {
        expect(seccion($doc, $n))->toContain('**'.PENDIENTE.'**');
    }
});

it('lleva el encabezado fijo y la nota de verificación en cada sección, sin citar artículos', function () {
    $doc = documento();

    expect($doc)->toContain('Borrador técnico generado desde el código; no constituye el registro de actividades de tratamiento hasta su validación jurídica');

    foreach (range(1, 8) as $n) {
        expect(strtolower(seccion($doc, $n)))->toContain('verificar contra el texto vigente');
    }

    expect($doc)->not->toMatch('/\bart(ículo|\.)\s*\d/iu');
});

it('el texto humano sobrevive a --escribir y los bloques auto se regeneran', function () {
    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(0);

    $doc = file_get_contents($this->ruta);
    $s1 = seccion($doc, 1);
    $doc = str_replace($s1, str_replace('**'.PENDIENTE.'**', 'Responsable: Alcaldía (texto humano).', $s1), $doc);
    $doc .= "\nNota humana al final.\n";
    $doc = preg_replace('/(<!-- auto:modelos:inicio -->).*?(<!-- auto:modelos:fin -->)/s', "$1\nBASURA\n$2", $doc);
    file_put_contents($this->ruta, $doc);

    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(0);

    $nuevo = file_get_contents($this->ruta);

    expect($nuevo)
        ->toContain('Responsable: Alcaldía (texto humano).')
        ->toContain('Nota humana al final.')
        ->not->toContain('BASURA')
        ->toContain('Identificación (sugerido), cifrado: sí');
});

it('--check da 0 recién escrito y 1 al agregar un cast', function () {
    Artisan::call('privacidad:registro', ['--escribir' => true]);

    expect(Artisan::call('privacidad:registro', ['--check' => true]))->toBe(0);

    Ciudadano::$castsExtra = ['telefono' => EncryptedSeguro::class];

    expect(Artisan::call('privacidad:registro', ['--check' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('modelos');
});

it('--check da 1 si el archivo no existe y 2 si se combina con --escribir', function () {
    expect(Artisan::call('privacidad:registro', ['--check' => true]))->toBe(1);
    expect(Artisan::call('privacidad:registro', ['--check' => true, '--escribir' => true]))->toBe(2);
});

it('falla con 2 si el sistema no está configurado', function () {
    config(['privacidad.sistema' => '']);

    expect(Artisan::call('privacidad:registro'))->toBe(2);
});

it('la salida y el archivo nunca contienen valores de las columnas', function () {
    Schema::create('ciudadanos_registro', function ($t) {
        $t->id();
        $t->string('rut')->nullable();
        $t->string('nombre_completo')->nullable();
        $t->string('telefono')->nullable();
        $t->text('observaciones')->nullable();
    });
    DB::table('ciudadanos_registro')->insert([
        'rut' => 'secreto-123',
        'nombre_completo' => 'valor-nombre-xyz',
        'telefono' => 'valor-fono-789',
        'observaciones' => 'valor-obs-456',
    ]);

    $doc = documento();
    Artisan::call('privacidad:registro', ['--escribir' => true]);
    $archivo = file_get_contents($this->ruta);

    foreach (['secreto-123', 'valor-nombre-xyz', 'valor-fono-789', 'valor-obs-456'] as $valor) {
        expect($doc)->not->toContain($valor);
        expect($archivo)->not->toContain($valor);
    }

    expect($doc)->toContain('| rut |');
});

it('toma finalidad, base y norma de privacidad:rat y deja el lenguaje del titular pendiente', function () {
    Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'registro_comunal',
        'nombre' => 'Registro comunal de personas con discapacidad',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley 20.422',
        'plazo_retencion_meses' => 120,
    ]);

    $s = seccion(documento(), 3);

    expect($s)
        ->toContain('registro_comunal')
        ->toContain('Ejercicio de funciones legales')
        ->toContain('Ley 20.422')
        ->toContain('120')
        ->toContain('**'.PENDIENTE.'**');
});

it('sin finalidades declaradas la sección 3 queda pendiente', function () {
    expect(seccion(documento(), 3))->toContain('**'.PENDIENTE.'**');
});

it('lista los prune programados de routes/console.php y avisa cuando no hay', function () {
    expect(seccion(documento(), 4))->toContain('No se detectó ningún prune programado');

    file_put_contents($this->consola, <<<'PHP'
<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [App\Models\Sesion::class]])->daily()->at('02:10');
Schedule::command('inspire')->hourly();
PHP);

    $s = seccion(documento(), 4);

    expect($s)->toContain('model:prune')->toContain('daily')->not->toContain('inspire');
});

it('las medidas técnicas citan evidencia y no valores de configuración', function () {
    config(['backup.backup.password' => 'clave-que-no-debe-salir', 'privacidad.retencion.hora' => '03:00']);

    $s = seccion(documento(), 8);

    expect($s)
        ->toContain('Cifrado en reposo de columnas')
        ->toContain('backup.backup.password configurada')
        ->toContain('privacidad.retencion.hora configurada')
        ->not->toContain('clave-que-no-debe-salir')
        ->not->toContain('03:00');
});
```
Comando de verificación de esta tarea (debe quedar ROJO por «comando no definido»): `vendor/bin/pest tests/Privacidad/RegistroTratamientoTest.php`.
Commit local: `git commit --only -- tests/Privacidad` con mensaje `test(privacidad): aceptación del generador privacidad:registro`.

## Tarea 2: implementación mínima (VERDE)
Crear las clases del apartado «Diseño» y registrar el comando en el provider. Seguir exactamente las firmas y formatos descritos; no agregar configuración ni dependencias a `composer.json`. Comentarios en español con el porqué, como el resto de `src/Privacidad`.
Comando de verificación: `vendor/bin/pest tests/Privacidad/RegistroTratamientoTest.php` y luego `vendor/bin/pest` (suite completa sin regresiones; los tests que requieren MariaDB se saltan solos).
Commit local: `git commit --only -- src/Privacidad/Registro src/Privacidad/Console/RegistroTratamientoCommand.php src/MuniSharedServiceProvider.php` con mensaje `feat(privacidad): comando privacidad:registro que genera el borrador del registro de tratamiento`.

## Tarea 3: calidad y CHANGELOG
- `vendor/bin/pint` sobre los archivos nuevos hasta que `vendor/bin/pint --test` pase.
- `vendor/bin/phpstan analyse --memory-limit=2G` en verde (nivel 5 del repo; no agregar entradas a `ignoreErrors`).
- Entrada en `CHANGELOG.md` bajo `## [Sin publicar]` (ver Diseño).
Commit: `git commit --only -- CHANGELOG.md <archivos corregidos por pint>` con mensaje `docs(privacidad): changelog de privacidad:registro`.
Comando de verificación: `vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=2G --no-progress && vendor/bin/pest`.

## Fuera de alcance
- `respaldo:extraer`, `respaldo:verificar`, `respaldo:conteos`, `tools/simulacro-restauracion.sh` y su workflow.
- Integración al scaffold (`docs/registro-tratamiento.md` generado y `RegistroTratamientoAlDiaTest`): requiere release del paquete.
- Cambiar versión, tag, release; editar `.githooks/`, `config/privacidad.php`, `composer.json`.
- Redactar contenido jurídico, citar artículos, deducir responsable/delegado/titulares/destinatarios/transferencias/plazos.

## Corrección del arquitecto (29-nov)
Causa del rojo de la ronda 3 (103 tests con «no such table: cache»): NO era un defecto del código. Durante la ronda 2 quedó una copia del archivo de entorno de ejemplo dentro del esqueleto de Testbench (`vendor/orchestra/testbench-core/laravel/`), que fija el store de caché en `database`. El arquitecto ya la borró; `vendor/` vuelve a estar como lo instala composer.
Instrucciones para esta tanda (no quitan ninguna exigencia del plan):
1. `tests/TestCase.php` está FUERA de alcance: descartar el cambio sin commit con `git checkout -- tests/TestCase.php`. No forzar `cache.default` ni `session.driver` en los tests.
2. PROHIBIDO crear, copiar o editar archivos dentro de `vendor/` (en particular archivos de entorno del esqueleto de Testbench) y PROHIBIDO lanzar `vendor/bin/testbench` o pruebas temporales contra una «app real». Solo los comandos de verificación del plan.
3. Quedan ACEPTADOS como parte del alcance los cambios pedidos por la revisión 2 y ya commiteados (c8ca3f8, e36aa53, f13dc60): una `norma_habilitante` que cite un artículo se reemplaza por la constante pendiente; «Cifrado en reposo de columnas» cuenta solo los modelos con alguna columna cifrada; el fixture `tests/Privacidad/Fixtures/Registro/Solicitud.php` (modelo sin cifrado) y los tests nuevos en `RegistroTratamientoTest.php`. `README.md` y `docs/privacidad/modulo.md` siguen fuera de alcance (ya revertidos).
4. Con el árbol limpio, registrar de nuevo EN VERDE con `verificar.sh` las tareas 1, 2 (test de aceptación y luego `vendor/bin/pest` completo), 3 y `final`. Si la suite completa vuelve a fallar por caché, NO tocar tests ajenos: escribir `bloqueo.md` con la evidencia.
5. No hay código nuevo que escribir salvo que una verificación falle por el propio generador.

PLAN_LISTO
