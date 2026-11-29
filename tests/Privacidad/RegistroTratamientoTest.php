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

/**
 * La celda de una columna de la fila de una finalidad.
 *
 * Las columnas van en el orden de la tabla: 1 código, 2 nombre, 3 base de
 * licitud, 4 norma habilitante.
 */
function celdaDeFinalidad(string $doc, string $codigo, int $columna): string
{
    preg_match('/^\| '.preg_quote($codigo, '/').' \|.*$/m', $doc, $m);

    $celdas = array_map('trim', explode('|', $m[0] ?? ''));

    return $celdas[$columna] ?? '';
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

it('sustituye por pendiente una norma habilitante que cita un artículo', function () {
    // La norma viene de la tabla de finalidades y nadie la revisa al
    // guardarla: puede traer una cita de artículo. El documento no puede
    // citarla (un número de artículo en un borrador técnico queda viejo sin
    // avisar), así que la celda entera pasa a pendiente.
    Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'gestion_documentos',
        'nombre' => 'Gestión de documentos',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley de prueba, art. 1',
        'plazo_retencion_meses' => 24,
    ]);

    $doc = documento();

    expect($doc)
        ->not->toMatch('/\bart(ículo|\.)\s*\d/iu')
        ->not->toContain('Ley de prueba')
        ->and(celdaDeFinalidad($doc, 'gestion_documentos', 4))->toBe('**'.PENDIENTE.'**');
});

it('sustituye por pendiente una norma habilitante que cita un artículo escrito', function () {
    Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'gestion_certificados',
        'nombre' => 'Gestión de certificados',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley de prueba, artículo 1',
        'plazo_retencion_meses' => 24,
    ]);

    $doc = documento();

    expect($doc)
        ->not->toMatch('/\bart(ículo|\.)\s*\d/iu')
        ->not->toContain('Ley de prueba')
        ->and(celdaDeFinalidad($doc, 'gestion_certificados', 4))->toBe('**'.PENDIENTE.'**');
});

it('sustituye por pendiente el nombre de una finalidad que cita un artículo', function () {
    // El nombre de la finalidad lo escribe una persona y también puede
    // traer la cita: la regla es la misma para todo el texto que llega de
    // la tabla de finalidades.
    Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'tramites',
        'nombre' => 'Trámites del art. 2 de la ley',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley 20.422',
        'plazo_retencion_meses' => 24,
    ]);

    $doc = documento();

    expect($doc)
        ->not->toMatch('/\bart(ículo|\.)\s*\d/iu')
        ->and(celdaDeFinalidad($doc, 'tramites', 2))->toBe('**'.PENDIENTE.'**');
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

it('--escribir no trunca un archivo que no se puede leer', function () {
    // Un archivo ilegible (permisos mal puestos, unidad de red caída) no es
    // un documento vacío: si el comando lo tratara como tal, dejaría el
    // registro del sistema en blanco. Sale con error y no toca el archivo.
    file_put_contents($this->ruta, "contenido que no se puede perder\n");
    chmod($this->ruta, 0000);

    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('No se pudo leer');

    chmod($this->ruta, 0600);

    expect(file_get_contents($this->ruta))->toBe("contenido que no se puede perder\n");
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

it('cuenta en la evidencia solo los modelos que cifran algo', function () {
    // En el directorio de fixtures hay dos modelos: `Ciudadano` cifra dos
    // columnas y `Solicitud` no cifra ninguna. La evidencia dice en cuántos
    // modelos hay cifrado en reposo, no cuántos modelos hay en el sistema.
    $s = seccion(documento(), 8);

    expect($s)
        ->toContain('2 columnas cifradas en 1 modelo')
        ->not->toContain('2 columnas cifradas en 2 modelos');
});
