<?php

use Muni\Shared\Privacidad\DetectorDeRun;

it('detecta RUN por formato, incluso dentro de estructuras anidadas', function () {
    expect(DetectorDeRun::contiene(['documento' => 'Cédula 12.345.678-5']))->toBeTrue()
        ->and(DetectorDeRun::contiene(['a' => ['b' => '12345678-K']]))->toBeTrue()
        ->and(DetectorDeRun::contiene(['rut' => 'x']))->toBeTrue();
});

it('enmascara todos los RUN sin conservar su valor', function () {
    expect(DetectorDeRun::enmascarar('RUT 12.345.678-5 y 9876543-2 no existen'))
        ->toBe('RUT [RUN] y [RUN] no existen');
});
