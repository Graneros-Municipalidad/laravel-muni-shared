<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Muni\Shared\Privacidad\Bitacora;
use Muni\Shared\Privacidad\Contratos\RegistroDeEvidencia;
use Muni\Shared\Privacidad\Modelos\EntradaBitacora;
use Muni\Shared\Tests\Privacidad\Fixtures\PersonaDePrueba;

/**
 * La frontera de la anonimización se fijaba DENTRO de desvincular(), o sea
 * después de anonimizar() y de registrar la evidencia. Si entre una cosa y la
 * otra el reloj cruzaba un segundo, la evidencia —que lleva la hora exacta de
 * la anonimización, la misma que queda en `personas.updated_at`— caía en la
 * «historia previa» y recibía la referencia de grupo: desde la persona se
 * llegaba a todas sus filas huérfanas.
 */
describe('desvincular con frontera', function () {
    beforeEach(function () {
        config([
            'privacidad.sistema' => 'discapacidad',
            'privacidad.disco_evidencia' => 'local',
        ]);
        $this->titular = PersonaDePrueba::create([
            'nombre' => 'Rocío Paredes',
            'documento' => '11.111.111-1',
            'fecha_nacimiento' => now()->subYears(40)->toDateString(),
        ]);
        $this->otro = PersonaDePrueba::create([
            'nombre' => 'Otro Titular',
            'documento' => '22.222.222-2',
            'fecha_nacimiento' => now()->subYears(35)->toDateString(),
        ]);

        // La historia ocurre antes, como en BitacoraDesvincularTest.
        $this->travelTo(now()->subDays(3));

        app(RegistroDeEvidencia::class)->registrar('solicitud.registrada', ['a' => 1], $this->titular);
        app(RegistroDeEvidencia::class)->registrar('solicitud.acogida', ['b' => 2], $this->titular);
        app(RegistroDeEvidencia::class)->registrar('solicitud.registrada', ['c' => 3], $this->otro);

        $this->travelBack();
    });

    it('desvincular con desde: lo escrito desde ese instante no recibe la referencia aunque el reloj haya cruzado el segundo', function () {
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00.900'));
        $desde = now();
        app(RegistroDeEvidencia::class)->registrar('retencion.aplicada', ['finalidad' => 'atencion'], $this->titular);

        $this->travelTo(Carbon::parse('2026-12-04 10:00:01.200'));
        app(Bitacora::class)->desvincular($this->titular, desde: $desde);

        expect(EntradaBitacora::where('evento', 'retencion.aplicada')->sole()->titular_ref)->toBeNull()
            ->and(EntradaBitacora::whereNotNull('titular_ref')->count())->toBe(2);
    });

    it('desvincular sin desde conserva el comportamiento actual', function () {
        app(RegistroDeEvidencia::class)->registrar('retencion.aplicada', ['finalidad' => 'atencion'], $this->titular);
        app(Bitacora::class)->desvincular($this->titular);

        expect(EntradaBitacora::where('evento', 'retencion.aplicada')->sole()->titular_ref)->toBeNull()
            ->and(EntradaBitacora::whereNotNull('titular_ref')->count())->toBe(2);
    });

    it('las filas agrupadas no conservan una marca más fina que el día si se tocaron desde la frontera', function () {
        $desde = now();
        // Una fila de historia (created_at hace 3 días) tocada dentro de la anonimización.
        DB::table('privacidad_bitacora')->where('titular_id', $this->titular->getKey())->update(['updated_at' => now()]);

        app(Bitacora::class)->desvincular($this->titular, desde: $desde);

        $agrupadas = DB::table('privacidad_bitacora')->whereNotNull('titular_ref')->get();
        expect($agrupadas)->toHaveCount(2);
        foreach ($agrupadas as $fila) {
            expect(Carbon::parse($fila->updated_at)->format('H:i:s'))->toBe('00:00:00');
        }
    });
});
