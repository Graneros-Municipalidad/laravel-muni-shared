<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Contratos\PropagaSupresion;
use Muni\Shared\Privacidad\Contratos\ResuelveTitularesVencidos;
use Muni\Shared\Privacidad\ExportacionDeDatos;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Privacidad\SupresionSoloLocal;
use Muni\Shared\Tests\Privacidad\Fixtures\PersonaDePrueba;

/**
 * Decisión de la Municipalidad (2026-12-06): el delegado de protección de datos
 * se designa por decreto. Mientras no exista, la copia que se le entrega al
 * titular y el RAT dicen «por designar» —no un campo en blanco—, y el
 * diagnóstico y la advertencia del RAT lo siguen contando como PENDIENTE: la
 * leyenda no resuelve la obligación, solo deja de entregar un documento con un
 * hueco.
 */
beforeEach(function (): void {
    // Mismo patrón que ExportarRatTest: se fija el ancho y se restaura después,
    // para que el resultado de otros tests no dependa del orden.
    $this->anchoOriginal = getenv('COLUMNS');
    putenv('COLUMNS=200');

    config([
        'privacidad.sistema' => 'demo',
        'privacidad.responsable.nombre' => 'I. Municipalidad de Prueba',
        'privacidad.responsable.contacto' => 'privacidad@example.test',
        'privacidad.responsable.delegado' => null,
        'privacidad.disco_evidencia' => 'local',
    ]);

    Finalidad::create([
        'sistema' => 'demo',
        'codigo' => 'registro',
        'nombre' => 'Registro',
        'descripcion' => 'Registro de prueba',
        'base_licitud' => BaseLicitud::FuncionLegal,
        'norma_habilitante' => 'Ley de prueba, art. 1',
        'plazo_retencion_meses' => 12,
        'activa' => true,
    ]);

    app()->bind(ResuelveTitularesVencidos::class, fn () => new class implements ResuelveTitularesVencidos
    {
        public function vencidos(Finalidad $finalidad): iterable
        {
            return [];
        }
    });
    app()->bind(PropagaSupresion::class, SupresionSoloLocal::class);
});

afterEach(fn () => putenv($this->anchoOriginal === false ? 'COLUMNS' : "COLUMNS={$this->anchoOriginal}"));

dataset('delegado pendiente', [
    'vacío' => [''],
    'nulo' => [null],
    'solo espacios' => ['   '],
    '«por designar» literal' => ['por designar'],
]);

it('la copia para el titular dice «por designar» mientras el delegado está pendiente', function (mixed $delegado): void {
    config(['privacidad.responsable.delegado' => $delegado]);
    $titular = PersonaDePrueba::create(['nombre' => 'Rocío Paredes', 'documento' => '11.111.111-1']);

    $datos = app(ExportacionDeDatos::class)->paraTitular($titular);

    expect($datos['responsable']['delegado'])->toBe('por designar')
        ->and($datos['responsable']['nombre'])->toBe('I. Municipalidad de Prueba')
        ->and($datos['responsable']['contacto'])->toBe('privacidad@example.test');

    $json = json_decode(app(ExportacionDeDatos::class)->comoJson($titular), true, flags: JSON_THROW_ON_ERROR);
    expect($json['responsable']['delegado'])->toBe('por designar');
})->with('delegado pendiente');

it('la copia para el titular nombra al delegado designado', function (): void {
    config(['privacidad.responsable.delegado' => '  Ana Pérez Rojas  ']);
    $titular = PersonaDePrueba::create(['nombre' => 'Rocío Paredes', 'documento' => '11.111.111-1']);

    $datos = app(ExportacionDeDatos::class)->paraTitular($titular);

    expect($datos['responsable']['delegado'])->toBe('Ana Pérez Rojas');
});

it('el RAT en json dice «por designar» y sigue advirtiendo que el delegado está pendiente', function (mixed $delegado): void {
    config(['privacidad.responsable.delegado' => $delegado]);

    $codigo = Artisan::call('privacidad:rat', ['--json' => true]);
    $rat = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($codigo)->toBe(0)
        ->and($rat['responsable'])->toBe([
            'nombre' => 'I. Municipalidad de Prueba',
            'contacto' => 'privacidad@example.test',
            'delegado' => 'por designar',
        ]);

    $advertencia = collect($rat['advertencias'])
        ->first(fn (string $a): bool => str_contains($a, 'responsable del tratamiento está incompleto'));

    expect($advertencia)
        ->not->toBeNull()
        ->toContain('delegado de protección de datos')
        ->toContain('pendiente de designación por decreto')
        ->not->toContain('contacto para ejercer derechos')
        ->not->toContain('nombre del responsable');
})->with('delegado pendiente');

it('el RAT en json nombra al delegado designado y no advierte nada del responsable', function (): void {
    config(['privacidad.responsable.delegado' => 'Ana Pérez Rojas']);

    $codigo = Artisan::call('privacidad:rat', ['--json' => true]);
    $rat = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($codigo)->toBe(0)
        ->and($rat['responsable']['delegado'])->toBe('Ana Pérez Rojas')
        ->and($rat['advertencias'])->toBe([]);
});

it('el diagnóstico sigue reprobando con el delegado vacío o «por designar» y dice que se designa por decreto', function (mixed $delegado): void {
    config(['privacidad.responsable.delegado' => $delegado]);

    $salida = Artisan::call('privacidad:diagnostico');
    $texto = Artisan::output();

    // Es lo único que falta: si «por designar» contara como designado, el
    // diagnóstico saldría aprobado.
    expect($salida)->toBe(1)
        ->and($texto)->toContain('Falta 1 cosa para')
        ->and($texto)->toContain('PRIVACIDAD_DELEGADO')
        ->and($texto)->toContain('pendiente de designación por decreto')
        ->and($texto)->toContain('es una persona y no un buzón')
        ->and($texto)->not->toContain('contacto en blanco');
})->with([
    'vacío' => [''],
    '«por designar» literal' => ['por designar'],
]);

it('el diagnóstico aprueba cuando el delegado está designado', function (): void {
    config(['privacidad.responsable.delegado' => 'Ana Pérez Rojas']);

    $salida = Artisan::call('privacidad:diagnostico');

    expect($salida)->toBe(0)
        ->and(Artisan::output())->not->toContain('PRIVACIDAD_DELEGADO');
});
