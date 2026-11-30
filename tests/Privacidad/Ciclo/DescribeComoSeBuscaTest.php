<?php

use Illuminate\Database\Eloquent\Model;
use Muni\Shared\Privacidad\Contratos\BuscaTitulares;
use Muni\Shared\Privacidad\Contratos\DescribeComoSeBusca;
use Muni\Shared\Privacidad\Contratos\TitularDeDatos;

/*
 * Cómo se busca al titular es OPCIONAL: vive en su propia interfaz para que agregarla
 * no rompa a ningún adoptante que ya implementa BuscaTitulares sin ese método.
 */

it('un buscador puede declarar cómo se busca sin que el contrato base lo exija', function () {
    $conAyuda = new class implements BuscaTitulares, DescribeComoSeBusca
    {
        public function buscar(string $termino): array
        {
            return [];
        }

        public function encontrar(int|string $clave): (Model&TitularDeDatos)|null
        {
            return null;
        }

        public function comoSeBusca(): string
        {
            return 'Busca por RUT o por nombre.';
        }
    };

    $sinAyuda = new class implements BuscaTitulares
    {
        public function buscar(string $termino): array
        {
            return [];
        }

        public function encontrar(int|string $clave): (Model&TitularDeDatos)|null
        {
            return null;
        }
    };

    expect($conAyuda)->toBeInstanceOf(DescribeComoSeBusca::class)
        ->and($conAyuda->comoSeBusca())->toBe('Busca por RUT o por nombre.')
        ->and($sinAyuda)->toBeInstanceOf(BuscaTitulares::class)
        ->and($sinAyuda)->not->toBeInstanceOf(DescribeComoSeBusca::class);
});

it('el contrato base sigue declarando solo buscar y encontrar', function () {
    $metodos = array_map(
        fn (ReflectionMethod $metodo): string => $metodo->getName(),
        (new ReflectionClass(BuscaTitulares::class))->getMethods(),
    );
    sort($metodos);

    expect($metodos)->toBe(['buscar', 'encontrar']);
});

it('la descripción es una interfaz aparte, que no extiende al buscador', function () {
    $contrato = new ReflectionClass(DescribeComoSeBusca::class);

    expect($contrato->isInterface())->toBeTrue()
        ->and($contrato->getInterfaceNames())->toBe([])
        ->and(array_map(fn (ReflectionMethod $metodo): string => $metodo->getName(), $contrato->getMethods()))
        ->toBe(['comoSeBusca'])
        ->and((string) $contrato->getMethod('comoSeBusca')->getReturnType())->toBe('string');
});
