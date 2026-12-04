<?php

use Muni\Shared\Privacidad\DetectorDeRun;

it('detecta RUN por formato, incluso dentro de estructuras anidadas', function () {
    expect(DetectorDeRun::contiene(['documento' => 'Cédula 12.345.678-5']))->toBeTrue()
        ->and(DetectorDeRun::contiene(['a' => ['b' => '12345678-K']]))->toBeTrue()
        ->and(DetectorDeRun::contiene(['rut' => 'x']))->toBeTrue();
});

it('no confunde datos legítimos con un RUN', function () {
    expect(DetectorDeRun::contiene([
        'ocurrido' => '2026-12-04 10:00:00',
        'monto' => '1.234.567',
        'codigo' => 'abc-1',
        'documento' => 'Cédula presentada en el mesón',
        'tipo_documento' => 'cedula_identidad',
        'persona_id' => 7,
        'run' => null,
    ]))->toBeFalse()
        ->and(DetectorDeRun::contiene(['rut' => '']))->toBeFalse()
        ->and(DetectorDeRun::contiene(['RUT' => 'x']))->toBeTrue();
});

it('enmascara todos los RUN sin conservar su valor', function () {
    expect(DetectorDeRun::enmascarar('RUT 12.345.678-5 y 9876543-2 no existen'))
        ->toBe('RUT [RUN] y [RUN] no existen');
});
