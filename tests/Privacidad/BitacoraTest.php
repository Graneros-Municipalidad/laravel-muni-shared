<?php

use Muni\Shared\Privacidad\Bitacora;
use Muni\Shared\Privacidad\BitacoraEnBaseDeDatos;
use Muni\Shared\Privacidad\Contratos\RegistroDeEvidencia;
use Muni\Shared\Privacidad\Modelos\EntradaBitacora;
use Muni\Shared\Privacidad\ResultadoVerificacion;
use Muni\Shared\Privacidad\RunEnLaBitacora;

it('resuelve la bitácora en base de datos como registro de evidencia por defecto', function () {
    expect(app(RegistroDeEvidencia::class))->toBeInstanceOf(BitacoraEnBaseDeDatos::class);
});

it('deja una entrada con el evento, el sistema y los datos', function () {
    config(['privacidad.sistema' => 'discapacidad']);

    app(RegistroDeEvidencia::class)->registrar('retencion.anonimizado', ['persona_id' => 7]);

    $entrada = EntradaBitacora::sole();

    expect($entrada->evento)->toBe('retencion.anonimizado')
        ->and($entrada->sistema)->toBe('discapacidad')
        ->and($entrada->datos)->toBe(['persona_id' => 7])
        ->and($entrada->ocurrido_en)->not->toBeNull();
});

it('rechaza un RUN en cualquier nivel y no deja una fila a medias', function () {
    try {
        app(RegistroDeEvidencia::class)->registrar('documento.presentado', [
            'documento' => 'Cédula 12.345.678-5',
        ]);

        throw new RuntimeException('La bitácora aceptó un RUN en un valor directo.');
    } catch (RunEnLaBitacora $e) {
        expect($e->getMessage())
            ->toContain('documento.presentado')
            ->not->toContain('12.345.678-5')
            ->not->toContain('12345678');
    }

    expect(EntradaBitacora::count())->toBe(0);

    try {
        app(RegistroDeEvidencia::class)->registrar('documento.anidado', [
            'a' => ['b' => '12345678-K'],
        ]);

        throw new RuntimeException('La bitácora aceptó un RUN anidado.');
    } catch (RunEnLaBitacora $e) {
        expect($e->getMessage())
            ->toContain('documento.anidado')
            ->not->toContain('12345678')
            ->not->toContain('12.345.678-5');
    }

    expect(EntradaBitacora::count())->toBe(0);

    try {
        app(RegistroDeEvidencia::class)->registrar('documento.clave', ['rut' => 'x']);

        throw new RuntimeException('La bitácora aceptó una clave de documento con valor.');
    } catch (RunEnLaBitacora $e) {
        expect($e->getMessage())->toContain('documento.clave');
    }

    expect(EntradaBitacora::count())->toBe(0);
});

it('rechaza RUN también en registrarConstancia antes de crear la fila', function () {
    try {
        app(Bitacora::class)->registrarConstancia('retencion.constancia', [
            'run' => '9876543-2',
        ]);

        throw new RuntimeException('registrarConstancia aceptó un RUN.');
    } catch (RunEnLaBitacora $e) {
        expect($e->getMessage())->toContain('retencion.constancia');
    }

    expect(EntradaBitacora::count())->toBe(0);
});

it('registra datos de bitácora legítimos sin falsos positivos', function () {
    app(RegistroDeEvidencia::class)->registrar('documento.descrito', [
        'ocurrido' => '2026-12-04 10:00:00',
        'monto' => '1.234.567',
        'codigo' => 'abc-1',
        // «documento» no identifica por sí sola: describe el hecho auditado.
        'documento' => 'Cédula presentada en el mesón',
        'tipo_documento' => 'cedula_identidad',
        'persona_id' => 7,
        'run' => null,
    ]);

    expect(EntradaBitacora::sole()->datos)->toBe([
        'ocurrido' => '2026-12-04 10:00:00',
        'monto' => '1.234.567',
        'codigo' => 'abc-1',
        'documento' => 'Cédula presentada en el mesón',
        'tipo_documento' => 'cedula_identidad',
        'persona_id' => 7,
        'run' => null,
    ]);
});

it('el resultado de verificación conserva método y evidencia', function () {
    $resultado = new ResultadoVerificacion(true, 'cedula_presencial', ['run' => '11.111.111-1']);

    expect($resultado->verificado)->toBeTrue()
        ->and($resultado->metodo)->toBe('cedula_presencial')
        ->and($resultado->evidencia)->toBe(['run' => '11.111.111-1']);
});
