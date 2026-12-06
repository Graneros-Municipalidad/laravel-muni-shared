<?php

declare(strict_types=1);

use Muni\Shared\Privacidad\DelegadoDeProteccion;

/**
 * El delegado de protección de datos lo designa la Municipalidad por decreto.
 * Mientras ese decreto no exista, los documentos que salen del módulo dicen
 * «por designar» en vez de un campo en blanco, y el diagnóstico lo sigue
 * contando como pendiente. Esta clase es el ÚNICO lugar que decide qué cuenta
 * como «designado»: la exportación al titular, el RAT, su advertencia y el
 * diagnóstico la consultan a ella.
 */
it('expone la leyenda «por designar» como constante', function (): void {
    expect(DelegadoDeProteccion::POR_DESIGNAR)->toBe('por designar');
});

it('no da por designado un valor vacío, nulo, en blanco o que dice «por designar»', function (mixed $valor): void {
    expect(DelegadoDeProteccion::designado($valor))->toBeNull()
        ->and(DelegadoDeProteccion::paraDocumento($valor))->toBe('por designar');
})->with([
    'vacío' => [''],
    'nulo' => [null],
    'solo espacios' => ['   '],
    'tabulador y salto' => ["\t\n"],
    '«por designar» literal' => ['por designar'],
    '«por designar» con mayúsculas y espacios' => ['  Por Designar  '],
    'no es texto' => [['Ana']],
]);

it('devuelve el nombre del delegado designado, recortado', function (): void {
    expect(DelegadoDeProteccion::designado('  Ana Pérez Rojas  '))->toBe('Ana Pérez Rojas')
        ->and(DelegadoDeProteccion::paraDocumento('  Ana Pérez Rojas  '))->toBe('Ana Pérez Rojas');
});

it('una PRIVACIDAD_DELEGADO= presente y vacía en el entorno queda pendiente', function (): void {
    // env() lee $_SERVER, $_ENV y getenv(): se fijan los tres y se restauran,
    // para que el entorno real del proceso no se cuele en el test.
    $variable = 'PRIVACIDAD_DELEGADO';
    $previos = [$_SERVER[$variable] ?? null, $_ENV[$variable] ?? null, getenv($variable)];

    $_SERVER[$variable] = '';
    $_ENV[$variable] = '';
    putenv($variable.'=');

    try {
        $config = require dirname(__DIR__, 2).'/config/privacidad.php';
    } finally {
        [$server, $env, $getenv] = $previos;
        if ($server === null) {
            unset($_SERVER[$variable]);
        } else {
            $_SERVER[$variable] = $server;
        }
        if ($env === null) {
            unset($_ENV[$variable]);
        } else {
            $_ENV[$variable] = $env;
        }
        putenv($getenv === false ? $variable : $variable.'='.$getenv);
    }

    expect(DelegadoDeProteccion::designado($config['responsable']['delegado']))->toBeNull()
        ->and(DelegadoDeProteccion::paraDocumento($config['responsable']['delegado']))->toBe('por designar');
});
