<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Muni\Shared\Casts\EncryptedSeguro;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Tests\Privacidad\Fixtures\Registro\Ciudadano;

/*
 * `privacidad:registro`: borrador técnico del registro de actividades de
 * tratamiento, generado desde el código. Lo que solo el responsable puede
 * decir queda como pendiente y nunca se deduce; el documento jamás lleva
 * valores de datos.
 */

const RTD_PENDIENTE = 'POR COMPLETAR POR EL RESPONSABLE';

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
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($this->dir);
});

/** Texto de la sección «## N.» hasta la siguiente. */
function rtdSeccion(string $doc, int $n): string
{
    preg_match('/^## '.$n.'\. .*?(?=^## \d+\. |\z)/ms', $doc, $m);

    return $m[0] ?? '';
}

function rtdDocumento(): string
{
    Artisan::call('privacidad:registro');

    return Artisan::output();
}

it('marca un campo rut con EncryptedSeguro como identificación sugerida y cifrada', function () {
    $doc = rtdDocumento();

    expect($doc)
        ->toContain('Identificación (sugerido), cifrado: sí')
        ->toContain('sugerido: CONFIRMAR')
        ->toContain('ciudadanos_registro')
        ->toContain('Ciudadano');
});

it('distingue el cast encrypted nativo y las columnas sin cifrar', function () {
    $doc = rtdDocumento();

    expect($doc)
        ->toMatch('/\| observaciones \| sin categoría sugerida, cifrado: sí/')
        ->toMatch('/\| nombre_completo \| Identificación \(sugerido\), cifrado: no/')
        ->toMatch('/\| telefono \| Datos de contacto \(sugerido\), cifrado: no/');
});

it('las secciones 5, 6 y 7 quedan como POR COMPLETAR y la 1 también', function () {
    $doc = rtdDocumento();

    foreach ([1, 5, 6, 7] as $n) {
        expect(rtdSeccion($doc, $n))->toContain('**'.RTD_PENDIENTE.'**');
    }
});

it('lleva el encabezado fijo y la nota de verificación en cada sección, sin citar artículos', function () {
    $doc = rtdDocumento();

    expect($doc)->toContain('Borrador técnico generado desde el código; no constituye el registro de actividades de tratamiento hasta su validación jurídica');

    foreach (range(1, 8) as $n) {
        expect(strtolower(rtdSeccion($doc, $n)))->toContain('verificar contra el texto vigente');
    }

    expect($doc)->not->toMatch('/\bart(ículo|\.)\s*\d/iu');
});

it('el texto humano sobrevive a --escribir y los bloques auto se regeneran', function () {
    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(0);

    $doc = file_get_contents($this->ruta);
    $s1 = rtdSeccion($doc, 1);
    $doc = str_replace($s1, str_replace('**'.RTD_PENDIENTE.'**', 'Responsable: Alcaldía (texto humano).', $s1), $doc);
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

it('--escribir avisa de los marcadores que faltan y no los agrega', function () {
    file_put_contents($this->ruta, "# Registro\n\n<!-- auto:modelos:inicio -->\nviejo\n<!-- auto:modelos:fin -->\n\nTexto humano.\n");

    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('finalidades');

    $nuevo = file_get_contents($this->ruta);

    expect($nuevo)
        ->toContain('Texto humano.')
        ->not->toContain('viejo')
        ->not->toContain('auto:finalidades');
});

it('--escribir no pisa un registro que no se puede leer', function () {
    // Una carpeta en la ruta del archivo: existe, pero no se puede leer como
    // texto. Antes de este guardián se escribía un documento vacío encima.
    mkdir($this->ruta);

    expect(Artisan::call('privacidad:registro', ['--escribir' => true]))->toBe(1)
        ->and(is_dir($this->ruta))->toBeTrue();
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

    $doc = rtdDocumento();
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

    $s = rtdSeccion(rtdDocumento(), 3);

    expect($s)
        ->toContain('registro_comunal')
        ->toContain('Ejercicio de funciones legales')
        ->toContain('Ley 20.422')
        ->toContain('120')
        ->toContain('**'.RTD_PENDIENTE.'**');
});

it('una norma habilitante que cita un artículo queda pendiente en vez de copiarse', function () {
    Finalidad::create([
        'sistema' => 'discapacidad',
        'codigo' => 'credencial',
        'nombre' => 'Credencial de discapacidad',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley 20.422, artículo 13',
        'plazo_retencion_meses' => 60,
    ]);

    $doc = rtdDocumento();

    expect(rtdSeccion($doc, 3))->toContain('credencial')->not->toContain('artículo 13')
        ->and($doc)->not->toMatch('/\bart(ículo|\.)\s*\d/iu');
});

it('sin finalidades declaradas la sección 3 queda pendiente', function () {
    expect(rtdSeccion(rtdDocumento(), 3))->toContain('**'.RTD_PENDIENTE.'**');
});

it('lista los prune programados de routes/console.php y avisa cuando no hay', function () {
    expect(rtdSeccion(rtdDocumento(), 4))->toContain('No se detectó ningún prune programado');

    file_put_contents($this->consola, <<<'PHP'
<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [App\Models\Sesion::class]])->daily()->at('02:10');
Schedule::command('inspire')->hourly();
PHP);

    $s = rtdSeccion(rtdDocumento(), 4);

    expect($s)->toContain('model:prune')->toContain('daily')->not->toContain('inspire');
});

it('un prune comentado en routes/console.php no cuenta como programado', function () {
    file_put_contents($this->consola, <<<'PHP'
<?php

use Illuminate\Support\Facades\Schedule;

// Schedule::command('model:prune')->daily();
/* Schedule::command('model:prune', ['--model' => 'X'])->weekly(); */
Schedule::command('inspire')->hourly();
PHP);

    $doc = rtdDocumento();

    expect(rtdSeccion($doc, 4))->toContain('No se detectó ningún prune programado')
        ->and(rtdSeccion($doc, 8))->not->toContain('prune programado en routes/console.php');
});

it('las medidas técnicas citan evidencia y no valores de configuración', function () {
    config(['backup.backup.password' => 'clave-que-no-debe-salir', 'privacidad.retencion.hora' => '03:00']);

    $s = rtdSeccion(rtdDocumento(), 8);

    expect($s)
        ->toContain('Cifrado en reposo de columnas')
        ->toContain('backup.backup.password configurada')
        ->toContain('privacidad.retencion.hora configurada')
        ->not->toContain('clave-que-no-debe-salir')
        ->not->toContain('03:00');
});

it('el cifrado en reposo cuenta solo los modelos que cifran alguna columna', function () {
    // Ciudadano cifra rut y observaciones; Solicitud no cifra nada.
    expect(rtdSeccion(rtdDocumento(), 8))->toContain('2 columnas cifradas en 1 modelo');
});

it('las rutas del documento son relativas, nunca absolutas', function () {
    config(['privacidad.registro.modelos' => [base_path('no-existe/Models')]]);

    $doc = rtdDocumento();

    expect($doc)->toContain('No se detectaron modelos en: no-existe/Models')
        ->not->toContain(base_path());
});
