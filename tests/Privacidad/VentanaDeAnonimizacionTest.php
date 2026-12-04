<?php

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Muni\Shared\Privacidad\AplicarRetencion;
use Muni\Shared\Privacidad\BaseLicitud;
use Muni\Shared\Privacidad\Bitacora;
use Muni\Shared\Privacidad\Contratos\PropagaSupresion;
use Muni\Shared\Privacidad\Contratos\RegistroDeEvidencia;
use Muni\Shared\Privacidad\Contratos\ResuelveTitularesVencidos;
use Muni\Shared\Privacidad\MedioDeConsentimiento;
use Muni\Shared\Privacidad\Modelos\Consentimiento;
use Muni\Shared\Privacidad\Modelos\EntradaBitacora;
use Muni\Shared\Privacidad\Modelos\Finalidad;
use Muni\Shared\Privacidad\ResultadoVerificacion;
use Muni\Shared\Privacidad\Solicitudes;
use Muni\Shared\Privacidad\Supresiones;
use Muni\Shared\Privacidad\SupresionSoloLocal;
use Muni\Shared\Privacidad\Textos;
use Muni\Shared\Privacidad\TipoDeSolicitud;
use Muni\Shared\Tests\Privacidad\Fixtures\PersonaDePrueba;

describe('alDiaConPiso', function () {
    it('conserva el created_at de la misma fila sin mutar los argumentos', function () {
        $casos = [
            [
                Carbon::parse('2026-12-04 13:37:21'),
                Carbon::parse('2026-12-04 09:40:10'),
                '2026-12-04 09:40:10',
            ],
            [
                Carbon::parse('2026-12-04 13:37:21'),
                Carbon::parse('2026-12-03 23:59:59'),
                '2026-12-04 00:00:00',
            ],
            [
                Carbon::parse('2026-12-04 13:37:21'),
                null,
                '2026-12-04 00:00:00',
            ],
            [
                Carbon::parse('2026-12-04 00:00:00'),
                Carbon::parse('2026-12-04 09:40:10'),
                '2026-12-04 09:40:10',
            ],
            [
                Carbon::parse('2026-12-04 13:37:21'),
                Carbon::parse('2026-12-05 09:40:10'),
                '2026-12-04 13:37:21',
            ],
        ];

        foreach ($casos as [$marca, $creado, $esperado]) {
            $marcaOriginal = $marca->copy();
            $creadoOriginal = $creado?->copy();

            expect(Bitacora::alDiaConPiso($marca, $creado)->format('Y-m-d H:i:s'))->toBe($esperado)
                ->and($marca)->toEqual($marcaOriginal)
                ->and($creado)->toEqual($creadoOriginal);
        }
    });
});

it('declara las cinco marcas finas que la anonimización puede tocar', function () {
    expect(Bitacora::MARCAS_FINAS)->toEqualCanonicalizing([
        'updated_at',
        'resuelta_en',
        'revocado_en',
        'levantado_en',
        'entregado_en',
    ]);
});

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
        $base = now()->startOfSecond();
        $this->travelTo($base->copy()->addMilliseconds(900));
        $desde = now();
        app(RegistroDeEvidencia::class)->registrar('retencion.aplicada', ['finalidad' => 'atencion'], $this->titular);

        $this->travelTo($base->copy()->addSecond()->addMilliseconds(200));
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

    it('normaliza la zona horaria de desde antes de comparar la frontera', function () {
        $this->travelTo($instante = now()->startOfSecond()->addMilliseconds(300));
        app(RegistroDeEvidencia::class)->registrar('retencion.aplicada', ['finalidad' => 'atencion'], $this->titular);

        expect($instante->copy()->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'))
            ->not->toBe($instante->format('Y-m-d H:i:s'));

        app(Bitacora::class)->desvincular($this->titular, desde: $instante->copy()->setTimezone('Asia/Tokyo'));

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

/**
 * Avanza el reloj un segundo justo después de escribir la evidencia de la
 * anonimización: así el cruce de segundo entre anonimizar() y desvincular(),
 * que en producción depende de la suerte, es determinista.
 */
function cruzarElSegundoTrasLaEvidencia(): void
{
    EntradaBitacora::created(function (EntradaBitacora $e) {
        if (in_array($e->evento, ['retencion.aplicada', 'supresion.aplicada'], true)) {
            Carbon::setTestNow(now()->addSecond());
        }
    });
}

/**
 * Ninguna fila agrupada (titular_ref no nulo) de las cinco tablas guarda una
 * marca más fina que el día desde el día de la anonimización: lo anterior es
 * historia de negocio y no coincide con `personas.updated_at`.
 */
function sinMarcasFinasEnLoAgrupado(CarbonInterface $diaDeLaAnonimizacion): void
{
    foreach (['privacidad_bitacora', 'privacidad_solicitudes', 'privacidad_consentimientos', 'privacidad_informaciones', 'privacidad_bloqueos'] as $tabla) {
        foreach (DB::table($tabla)->whereNotNull('titular_ref')->get() as $fila) {
            foreach (['updated_at', 'resuelta_en', 'revocado_en', 'levantado_en', 'entregado_en'] as $columna) {
                $valor = $fila->{$columna} ?? null;
                if ($valor === null) {
                    continue;
                }
                $marca = Carbon::parse($valor);
                $creado = $fila->created_at === null ? null : Carbon::parse($fila->created_at);
                expect($marca->lt($diaDeLaAnonimizacion->copy()->startOfDay())
                    || $marca->format('H:i:s') === '00:00:00'
                    || $marca->equalTo($creado))
                    ->toBeTrue("{$tabla}.{$columna} conserva la hora {$valor} en una fila agrupada");
            }
        }
    }
}

describe('retención', function () {
    beforeEach(function () {
        config(['privacidad.sistema' => 'discapacidad', 'privacidad.retencion.lote' => 2]);

        app()->bind(PropagaSupresion::class, SupresionSoloLocal::class);

        Finalidad::create([
            'sistema' => 'discapacidad',
            'codigo' => 'atencion',
            'nombre' => 'Atención de casos',
            'base_licitud' => BaseLicitud::FuncionLegal,
            'norma_habilitante' => 'Ley 20.422',
            'plazo_retencion_meses' => 60,
        ]);

        // La historia de cada persona es anterior, como en la vida real: esas
        // filas sí se agrupan bajo la referencia.
        $this->travelTo(now()->subDays(3));
        foreach (['11.111.111-1', '22.222.222-2', '33.333.333-3'] as $i => $documento) {
            $persona = PersonaDePrueba::create([
                'nombre' => 'Titular '.$i,
                'documento' => $documento,
                'diagnostico' => 'dato sensible de salud',
                'tratamiento_iniciado_en' => now()->subYears(6),
                'fecha_nacimiento' => now()->subYears(40)->toDateString(),
            ]);
            app(RegistroDeEvidencia::class)->registrar('solicitud.registrada', ['a' => $i], $persona);
        }
        $this->travelBack();

        app()->bind(ResuelveTitularesVencidos::class, fn () => new class implements ResuelveTitularesVencidos
        {
            public function vencidos(Finalidad $finalidad): iterable
            {
                return PersonaDePrueba::query()
                    ->whereNotNull('documento')
                    ->where('tratamiento_iniciado_en', '<', now()->subMonths((int) $finalidad->plazo_retencion_meses))
                    ->orderBy('id')
                    ->get();
            }
        });
    });

    it('la evidencia de la retención queda fuera del grupo aunque el reloj cruce el segundo', function () {
        cruzarElSegundoTrasLaEvidencia();
        $dia = now();

        app(AplicarRetencion::class)->ejecutar(simulacion: false);

        $evidencias = EntradaBitacora::where('evento', 'retencion.aplicada')->get();
        expect($evidencias)->toHaveCount(3);
        foreach ($evidencias as $evidencia) {
            expect($evidencia->titular_id)->toBeNull()
                ->and($evidencia->titular_ref)->toBeNull();
        }

        // La historia previa sí se sigue agrupando.
        expect(EntradaBitacora::where('evento', 'solicitud.registrada')->whereNotNull('titular_ref')->count())->toBe(3);

        sinMarcasFinasEnLoAgrupado($dia);
    });

    it('la persona anonimizada por retención queda con updated_at truncado al día', function () {
        cruzarElSegundoTrasLaEvidencia();

        app(AplicarRetencion::class)->ejecutar(simulacion: false);

        foreach (PersonaDePrueba::all() as $persona) {
            expect($persona->fresh()->nombre)->toBe('ANONIMIZADO')
                ->and($persona->fresh()->updated_at->format('H:i:s'))->toBe('00:00:00');
        }
    });

    it('la persona creada el mismo día conserva su created_at en updated_at', function () {
        $this->travelTo(today()->setTime(9, 15, 0));
        $titular = PersonaDePrueba::create([
            'nombre' => 'Titular del mismo día',
            'documento' => '44.444.444-4',
            'diagnostico' => 'dato sensible de salud',
            'tratamiento_iniciado_en' => now()->subYears(6),
            'fecha_nacimiento' => now()->subYears(40)->toDateString(),
        ]);

        $this->travelTo(today()->setTime(13, 37, 21));
        app(AplicarRetencion::class)->ejecutar(simulacion: false);

        expect($titular->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe(today()->setTime(9, 15, 0)->format('Y-m-d H:i:s'));
    });
});

describe('supresión', function () {
    beforeEach(function () {
        config([
            'privacidad.sistema' => 'discapacidad',
            'privacidad.disco_evidencia' => 'local',
        ]);

        app()->bind(PropagaSupresion::class, SupresionSoloLocal::class);

        // Persona y solicitud nacen antes: la solicitud tiene que recibir la
        // referencia, que es justo donde acoger() estampaba la hora exacta.
        $this->travelTo(now()->subDays(3));
        $this->titular = PersonaDePrueba::create([
            'nombre' => 'Rocío Paredes',
            'documento' => '11.111.111-1',
            'diagnostico' => 'dato sensible de salud',
            'tratamiento_iniciado_en' => now()->subYears(6),
            'fecha_nacimiento' => now()->subYears(40)->toDateString(),
        ]);

        $this->solicitud = app(Solicitudes::class)->registrar(
            $this->titular,
            TipoDeSolicitud::Supresion,
            'Quiero que borren mis datos del registro.',
            new ResultadoVerificacion(true, 'cedula_presencial'),
        );
        $this->travelBack();
    });

    it('trunca revocado_en de una fila agrupada que la supresión acaba de tocar', function () {
        $finalidad = Finalidad::create([
            'sistema' => 'discapacidad',
            'codigo' => 'atencion',
            'nombre' => 'Atención de casos',
            'base_licitud' => BaseLicitud::Consentimiento,
            'es_accesoria' => true,
        ]);

        $this->travelTo(now()->subDays(3));
        $consentimiento = Consentimiento::create([
            'titular_type' => $this->titular::class,
            'titular_id' => $this->titular->getKey(),
            'finalidad_id' => $finalidad->getKey(),
            'vigente_clave' => sha1($this->titular::class.'|'.$this->titular->getKey().'|'.$finalidad->getKey()),
            'otorgado_en' => now(),
            'medio' => MedioDeConsentimiento::FirmaPapel,
        ]);
        $idConsentimiento = $consentimiento->getKey();
        $this->travelBack();

        EntradaBitacora::created(function (EntradaBitacora $entrada) use ($idConsentimiento): void {
            if ($entrada->evento === 'supresion.aplicada') {
                DB::table('privacidad_consentimientos')
                    ->where('id', $idConsentimiento)
                    ->update(['revocado_en' => now()]);
            }
        });

        app(Supresiones::class)->aplicar(
            $this->solicitud,
            'Se acoge: ninguna finalidad vigente exige conservar estos datos.',
            null,
        );

        $fila = DB::table('privacidad_consentimientos')->where('id', $idConsentimiento)->first();
        expect($fila->titular_ref)->not->toBeNull()
            ->and(Carbon::parse($fila->revocado_en)->format('H:i:s'))->toBe('00:00:00');
    });

    it('no trunca una marca fina que queda por encima de ahora', function () {
        $texto = app(Textos::class)->publicar('aviso_recoleccion', 'Sus datos se tratan para…');
        $entregadoEn = now()->addDays(2)->setTime(10, 23, 47);

        $this->travelTo(now()->subDays(3));
        DB::table('privacidad_informaciones')->insert([
            'sistema' => 'discapacidad',
            'titular_type' => $this->titular::class,
            'titular_id' => $this->titular->getKey(),
            'titular_ref' => null,
            'texto_id' => $texto->getKey(),
            'entregado_en' => $entregadoEn,
            'medio' => MedioDeConsentimiento::FirmaPapel->value,
            'user_id' => null,
            'ip_hash' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->travelBack();

        app(Supresiones::class)->aplicar(
            $this->solicitud,
            'Se acoge: ninguna finalidad vigente exige conservar estos datos.',
            null,
        );

        $fila = DB::table('privacidad_informaciones')->whereNotNull('titular_ref')->sole();
        expect($fila->entregado_en)->toBe($entregadoEn->format('Y-m-d H:i:s'));
    });

    it('la evidencia de la supresión queda fuera del grupo y la solicitud acogida solo conserva el día', function () {
        cruzarElSegundoTrasLaEvidencia();
        $dia = now();

        app(Supresiones::class)->aplicar(
            $this->solicitud,
            'Se acoge: ninguna finalidad vigente exige conservar estos datos.',
            null,
        );

        $evidencia = EntradaBitacora::where('evento', 'supresion.aplicada')->sole();
        expect($evidencia->titular_id)->toBeNull()
            ->and($evidencia->titular_ref)->toBeNull();

        $solicitud = DB::table('privacidad_solicitudes')->where('id', $this->solicitud->getKey())->first();
        expect($solicitud->titular_ref)->not->toBeNull()
            ->and($solicitud->resuelta_en)->not->toBeNull()
            ->and(Carbon::parse($solicitud->resuelta_en)->format('H:i:s'))->toBe('00:00:00')
            ->and(Carbon::parse($solicitud->updated_at)->format('H:i:s'))->toBe('00:00:00');

        sinMarcasFinasEnLoAgrupado($dia);
    });

    it('la persona suprimida queda con updated_at truncado al día', function () {
        cruzarElSegundoTrasLaEvidencia();

        app(Supresiones::class)->aplicar(
            $this->solicitud,
            'Se acoge: ninguna finalidad vigente exige conservar estos datos.',
            null,
        );

        $persona = $this->titular->fresh();
        expect($persona->nombre)->toBe('ANONIMIZADO')
            ->and($persona->updated_at->format('H:i:s'))->toBe('00:00:00');
    });

    it('la solicitud y la persona creadas el mismo día conservan sus marcas de origen', function () {
        $this->travelTo(today()->setTime(9, 15, 0));
        $titular = PersonaDePrueba::create([
            'nombre' => 'Titular del mismo día',
            'documento' => '44.444.444-4',
            'diagnostico' => 'dato sensible de salud',
            'tratamiento_iniciado_en' => now()->subYears(6),
            'fecha_nacimiento' => now()->subYears(40)->toDateString(),
        ]);

        $this->travelTo(today()->setTime(9, 40, 10));
        $solicitud = app(Solicitudes::class)->registrar(
            $titular,
            TipoDeSolicitud::Supresion,
            'Quiero que borren mis datos del registro.',
            new ResultadoVerificacion(true, 'cedula_presencial'),
        );

        $this->travelTo(today()->setTime(13, 37, 21));
        app(Supresiones::class)->aplicar(
            $solicitud,
            'Se acoge: ninguna finalidad vigente exige conservar estos datos.',
            null,
        );

        $solicitud = DB::table('privacidad_solicitudes')->where('id', $solicitud->getKey())->first();
        expect(Carbon::parse($solicitud->resuelta_en)->format('Y-m-d H:i:s'))->toBe(today()->setTime(9, 40, 10)->format('Y-m-d H:i:s'))
            ->and(Carbon::parse($solicitud->updated_at)->format('Y-m-d H:i:s'))->toBe(today()->setTime(9, 40, 10)->format('Y-m-d H:i:s'))
            ->and($titular->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe(today()->setTime(9, 15, 0)->format('Y-m-d H:i:s'));
    });
});
