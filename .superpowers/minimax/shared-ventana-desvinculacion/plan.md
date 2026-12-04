# shared-ventana-desvinculacion — Fuga de correlación en la anonimización (Bitácora) y marcas de tiempo al día

Repo: `laravel-muni-shared` (Graneros). Rama `bugfix/claude-ventana-desvinculacion-20261204` desde `origin/develop` (02be35e = main).
Worktree: `/home/cesar/ai-worktrees/shared-ventana`.

## Datos de cliente: no

El constructor no lee datos reales ni producción. El comando de reparación se prueba solo contra la base de tests.
Lo corre después en producción el arquitecto, primero en simulación, y el número se le pasa a Brain.

## Excepción de flujo (urgencia autorizada por César, 2026-12-04, vía Brain)

Hay una fuga de privacidad con datos reales. Gemini no tiene sesión y Codex no tiene cuota hasta las 10:48, así que:
- se sella sin crítica de otra casa (`ARQ_CRITICA_PLAN=0`);
- construye **sonnet**;
- aprueba **Opus**;
- Codex hace la crítica y la revisión cuando vuelva su cuota, y sus objeciones se corrigen en una ronda posterior, antes del tag.

## Diagnóstico

1. **La ventana se calcula tarde.** `src/Privacidad/Bitacora.php:271` fija `$ventana = now()->startOfSecond()` dentro de `desvincular()`. Los dos llamadores hacen antes, en la misma transacción:
   - `AplicarRetencion.php:298-357`: `purgarDatosSensibles()`, `anonimizar()` (estampa `personas.updated_at = T`) y `evidencia->registrar('retencion.aplicada', …, $titular)` (`created_at = ocurrido_en = T`). Recién después llama a `desvincular($titular)`.
   - `Supresiones.php:276-301`: igual con `acoger()`, `anonimizar()` y `registrar('supresion.aplicada')`.

   Si entre `anonimizar()` y `desvincular()` el reloj cruza un segundo, la ventana queda en T+1. La evidencia (T < T+1) cae en la rama «historia previa» (`Bitacora.php` ~322-323: `created_at < $ventana` → `titular_ref = $ref`) y recibe la referencia de grupo. Así, buscando por `personas.updated_at = T` se llega a la evidencia, de ahí al `titular_ref`, y con él a TODAS las filas huérfanas de la persona en las 5 tablas.
2. **Marcas finas del mismo hecho** (decisión de César). Aunque la ventana sea correcta, filas que SÍ llevan la referencia guardan el instante exacto de la anonimización:
   - la solicitud de supresión: `Solicitudes::resolver()` (`Solicitudes.php:174-180`) pone `resuelta_en = now()`, y `update()` estampa `updated_at`. Su `created_at` es anterior, así que recibe el ref;
   - cualquier otra fila del titular tocada dentro de la transacción (por ejemplo bloqueos levantados) queda con `updated_at = T`.

   Junto con `personas.updated_at = T` (sistema consumidor), eso vuelve a enlazar a la persona con su grupo.
3. **El `titular_ref` es de una sola escritura en la base.** `InmutabilidadEnBaseDeDatos::COLUMNAS_UNA_SOLA_VEZ['privacidad_bitacora'] = ['titular_ref']`: el trigger permite NULL→valor y rechaza valor→NULL. Para reparar las filas ya afectadas hay que usar `InmutabilidadEnBaseDeDatos::desproteger()` y `proteger()` alrededor del UPDATE. Es el único uso sancionado y queda en la bitácora.

## Diseño

- `Bitacora::desvincular(Model $titular, ?CarbonInterface $desde = null)`:
  - la frontera es `($desde ?? now())->copy()->startOfSecond()`. Sin `$desde`, el comportamiento es idéntico al actual (compatibilidad con adoptantes que llaman directo);
  - en las filas que **reciben** la referencia (rama «historia previa»), toda columna de marca de tiempo `updated_at` y `resuelta_en`, si la tabla la tiene (`Schema::hasColumn`), y cuyo valor sea `>= frontera` se reemplaza por su inicio de día (`DATE(col)` a las 00:00:00). `created_at` y `ocurrido_en` no se tocan: en esas filas ya son `< frontera` por definición, y `ocurrido_en` está protegida por trigger.
- `AplicarRetencion` y `Supresiones`, **primera sentencia** dentro de su `DB::transaction`: `$instante = now()->startOfSecond();`. Después de `anonimizar()`, si el titular es `Model` con `usesTimestamps()`:
  `$titular->newQueryWithoutScopes()->whereKey($titular->getKey())->toBase()->update([$titular->getUpdatedAtColumn() => $instante->copy()->startOfDay()])`.
  `toBase()` es para que Eloquent no vuelva a estampar `updated_at`. Al final: `desvincular($titular, desde: $instante)`.
- Comando nuevo `privacidad:reparar-anonimizaciones {--ejecutar}`, con la convención del paquete: sin `--ejecutar`, solo simula y cuenta.
  1. **Referencias filtradas:** cada entrada de `privacidad_bitacora` con `evento IN ('retencion.aplicada','supresion.aplicada')` y `titular_ref NOT NULL` es una evidencia afectada, con referencia R y segundo S = inicio del segundo de su `created_at`. Se suelta la referencia (`titular_ref = NULL`) de TODAS las filas de las 5 tablas (`Bitacora::TABLAS`, expuesta como `public const` o con un accesor estático) con `titular_ref = R` y `created_at >= S`. En `privacidad_bitacora` esto va entre `InmutabilidadEnBaseDeDatos::desproteger($conexion)` y `proteger($conexion)`, con `try/finally` para volver a proteger siempre. Solo si `InmutabilidadEnBaseDeDatos::soporta($driver)`.
  2. **Marcas finas:** en las 5 tablas, filas con `titular_ref NOT NULL` y `updated_at` o `resuelta_en` (si la columna existe) con hora distinta de 00:00:00 → inicio de su día.
  3. **Anonimizaciones registradas:** cuenta las entradas `retencion.aplicada` y `supresion.aplicada`. `personas.updated_at` vive en el esquema del consumidor y este comando no la cubre. Si la cuenta es > 0, lo dice en una línea.
  - Salida, solo conteos y nunca referencias ni ids: `Evidencias con referencia filtrada: N`, `Filas que salen de su grupo: M`, `Marcas de tiempo a truncar al día: K`, `Anonimizaciones registradas: A`. Con `--ejecutar` agrega `Aplicado.`
  - Con `--ejecutar` y algo aplicado (M + K > 0): registra UNA entrada `privacidad.anonimizaciones_reparadas` con `['filas_desagrupadas' => M, 'marcas_truncadas' => K]`, sin titular.
  - Es idempotente: una segunda corrida da N = M = K = 0 y no registra nada.
  - Se registra en `MuniSharedServiceProvider` junto a los otros comandos de Privacidad.

## Patrones de diseño (Refactoring Guru)

**No.** Es una corrección de orden (el instante se fija antes y se pasa como parámetro) más un comando de mantenimiento con la misma forma que `CifrarTextoLibreCommand`. No hay colaboración nueva entre objetos que pida un patrón. Un Strategy para la frontera sería indirección sin segundo caso.

## Tarea 1 — `desvincular()` acepta la frontera y trunca las marcas de lo agrupado

Tests nuevos en `tests/Privacidad/VentanaDeAnonimizacionTest.php`, con el `beforeEach` de `BitacoraDesvincularTest.php` (titular, otro y la historia de hace 3 días):

```php
it('desvincular con desde: lo escrito desde ese instante no recibe la referencia aunque el reloj haya cruzado el segundo', function () {
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:00.900'));
    $desde = now();
    app(RegistroDeEvidencia::class)->registrar('retencion.aplicada', ['finalidad' => 'atencion'], $this->titular);

    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 10:00:01.200'));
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
        expect(\Illuminate\Support\Carbon::parse($fila->updated_at)->format('H:i:s'))->toBe('00:00:00');
    }
});
```

Rojo:
- el test 1 falla hoy porque un argumento nombrado inexistente lanza `Error: Unknown named parameter $desde`. Es un rojo válido; el constructor lo registra con `--rojo` y su razón;
- el test 3 falla porque el `updated_at` queda con hora;
- el test 2 debe estar verde antes y después (guarda de compatibilidad).

Verificación:
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 1 --rojo './vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 1 './vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php tests/Privacidad/BitacoraDesvincularTest.php'`

## Tarea 2 — Retención y supresión fijan el instante al empezar y truncan la persona al día

Tests en el mismo archivo, en un `describe()` por flujo, con el `beforeEach` de `RetencionConstanciaTest.php` (retención) y el de `SupresionArcopTest.php` (supresión, más su camino feliz para dejar una solicitud lista para `Supresiones::aplicar()`).

En cada flujo, un listener avanza el reloj un segundo justo después de escribir la evidencia de la anonimización. Así el cruce de segundo es determinista:

```php
EntradaBitacora::created(function (EntradaBitacora $e) {
    if (in_array($e->evento, ['retencion.aplicada', 'supresion.aplicada'], true)) {
        \Illuminate\Support\Carbon::setTestNow(now()->addSecond());
    }
});
```

Aceptación, para cada flujo (retención con `ejecutar(simulacion: false)` y supresión con `aplicar(...)`):
- la entrada `retencion.aplicada` / `supresion.aplicada` queda con `titular_id` NULL y `titular_ref` NULL;
- **invariante:** ninguna fila con `titular_ref` no nulo de las 5 tablas tiene `updated_at` ni `resuelta_en` con hora distinta de `00:00:00`, salvo que su valor sea anterior al día de la anonimización. Basta con comprobar que ninguna de esas marcas coincide al segundo con el `updated_at` de la persona antes de truncarlo; la forma más simple es exigir hora `00:00:00` o fecha anterior;
- la persona anonimizada (`PersonaDePrueba`, recargada con `fresh()`) tiene `updated_at` con hora `00:00:00`;
- en supresión, la solicitud acogida tiene `resuelta_en` y `updated_at` con hora `00:00:00` y conserva su `titular_ref` (la historia se sigue agrupando).

Rojo antes del cambio: la evidencia recibe la referencia y la persona conserva la hora.

Verificación:
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 2 --rojo './vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php --filter="retención|supresión"'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 2 './vendor/bin/pest tests/Privacidad'`

## Tarea 3 — Comando `privacidad:reparar-anonimizaciones`

Tests en `tests/Privacidad/RepararAnonimizacionesTest.php`. El estado dañado se arma a mano, con `DB::table()->insert` y la protección quitada mientras se siembra (`InmutabilidadEnBaseDeDatos::desproteger(DB::connection())` y después `proteger`). Así sembrado:
- historia de una persona hace 3 días: 2 entradas de bitácora con `titular_ref = R` y `updated_at` con hora 14:23:05, y 1 solicitud con `titular_ref = R`, `resuelta_en = '2026-11-01 14:23:05'` y `updated_at` igual;
- la evidencia filtrada: `retencion.aplicada` con `titular_ref = R` y `created_at = ocurrido_en = '2026-11-01 14:23:05'`;
- un grupo sano de otra persona (`titular_ref = Q`): su evidencia `supresion.aplicada` tiene `titular_ref` NULL, y sus filas agrupadas ya tienen la hora en 00:00:00.

Aceptación:
- sin `--ejecutar`: la salida contiene `Evidencias con referencia filtrada: 1`, `Filas que salen de su grupo: 1`, `Marcas de tiempo a truncar al día: 3` (2 updated_at de bitácora y la solicitud cuenta 1 fila con 2 columnas: se cuentan FILAS) y `Anonimizaciones registradas: 2`. La salida no contiene R ni Q. Nada cambia en la base (comparar un volcado de las 5 tablas antes y después);
- con `--ejecutar`:
  - la evidencia queda con `titular_ref` NULL;
  - las 2 entradas de historia conservan R;
  - todas las marcas quedan en 00:00:00 de su día;
  - el grupo Q queda intacto;
  - hay exactamente una entrada nueva `privacidad.anonimizaciones_reparadas`, sin titular, con `datos` = `['filas_desagrupadas' => 1, 'marcas_truncadas' => 3]`;
  - al terminar el trigger sigue protegiendo: un `update privacidad_bitacora set titular_ref = null where titular_ref = R` posterior lanza `QueryException`;
- una segunda corrida con `--ejecutar` da 0, 0, 0 y no registra entrada nueva.

Verificación:
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 3 --rojo './vendor/bin/pest tests/Privacidad/RepararAnonimizacionesTest.php'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 3 './vendor/bin/pest tests/Privacidad/RepararAnonimizacionesTest.php'`

## Tarea 4 — CHANGELOG y documentación

- `CHANGELOG.md`: la sección `## [Sin publicar]` actual pasa a `## [1.27.0] - 2026-11-30` (ya está tageada). Arriba va una `## [Sin publicar]` nueva, «Se publicará como **1.27.1** (parche)», con:
  - `### Seguridad`: la fuga, en una frase sin datos, y el arreglo;
  - `### Después de actualizar`: correr `php artisan privacidad:reparar-anonimizaciones` y, si cuenta algo, otra vez con `--ejecutar`. Si `Anonimizaciones registradas` > 0, cada sistema trunca al día el `updated_at` de sus personas anonimizadas, porque el paquete no conoce ese esquema.
- En el docblock de `desvincular()` y en el comentario de `AplicarRetencion` (~318) que hoy dice «De eso se encarga la ventana de Bitacora::desvincular(); no hace falta hacer nada acá», explicar que el instante se fija al empezar la transacción y por qué.
- Riesgo residual, en el CHANGELOG y en el comentario: si en un día hay una sola anonimización, el día sigue enlazando. Va a la EIPD.

Verificación: `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 4 'grep -q "privacidad:reparar-anonimizaciones" CHANGELOG.md && grep -q "## \[1.27.0\] - 2026-11-30" CHANGELOG.md && grep -q "1.27.1" CHANGELOG.md'`

## Tarea 5 — Desproteger el trigger: candado y camino de falla probados (agregada tras construir T1-T4, pedido de Brain)

Quitar la protección de inmutabilidad es la operación más delicada del carril. Mientras dura, cualquier escritura concurrente sobre la bitácora queda sin guardia. Hoy el comando (`RepararAnonimizacionesCommand::aplicar`) ya usa `try/finally`, pero no tiene candado ni un test del camino de falla.

- **Candado:** `--ejecutar` toma un candado de cache con el mismo patrón y la misma forma que `CifrarTextoLibreCommand` (`CANDADO`, `CANDADO_SEGUNDOS`, `LockProvider` del store). Si el candado está tomado, sale con código ≠ 0 y el mensaje `Ya hay una reparación en curso.`, sin desproteger nada. La simulación (sin `--ejecutar`) no toma candado.
- **Tests** en `tests/Privacidad/RepararAnonimizacionesTest.php`, con el mismo estado dañado de la Tarea 3:
  1. Falla a mitad de camino: se hace fallar la constancia final. Por ejemplo, se liga en el contenedor una `Bitacora` cuyo `registrarConstancia()` lanza `RuntimeException`, o se usa un listener `creating` de `EntradaBitacora` que lanza para el evento `privacidad.anonimizaciones_reparadas`. El comando con `--ejecutar` falla (excepción o código ≠ 0). Después:
     - la evidencia filtrada **sigue** con su `titular_ref` (rollback: no queda nada a medias);
     - las marcas siguen con su hora;
     - no hay entrada `privacidad.anonimizaciones_reparadas`;
     - **la protección volvió**: si el driver la soporta, un `DB::table('privacidad_bitacora')->where('titular_ref', R)->update(['titular_ref' => null])` posterior lanza `QueryException`.
  2. Con el candado tomado de antemano (`Cache::lock('<CANDADO>', 60)->get()`), `--ejecutar` sale con código ≠ 0, la salida contiene `Ya hay una reparación en curso.` y no cambia nada.
- Rojo esperado: el test 2 falla porque no hay candado. El test 1 puede pasar desde el principio porque el `finally` ya existe. Si pasa, se registra igual con el comando verde y el constructor lo deja dicho en su informe: es un test de regresión del `finally`, no un rojo de TDD.

Verificación:
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 5 --rojo './vendor/bin/pest tests/Privacidad/RepararAnonimizacionesTest.php --filter="candado"'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion 5 './vendor/bin/pest tests/Privacidad/RepararAnonimizacionesTest.php'`

## Verificación final

- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion final './vendor/bin/pest'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion final './vendor/bin/phpstan analyse --memory-limit=2G'`
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion final './vendor/bin/pint --test'`
- Solo el arquitecto, que tiene Docker: `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion final 'composer test:mariadb'`. El trigger y `<=>` se comportan distinto en MariaDB.
- `bash /home/cesar/.claude/skills/minimax-con-arquitecto-claude/scripts/verificar.sh shared-ventana-desvinculacion final 'red-team-fuzzer .'`

## Fuera de alcance

- Truncar `personas.updated_at` de anonimizaciones YA hechas: es esquema del consumidor. El comando solo cuenta las anonimizaciones registradas.
- Cambiar `ocurrido_en` o `created_at` de cualquier fila: son evidencia protegida.
- Las mitigaciones de fondo de la ruta «fechas de negocio / orden de ids» (pendiente 5-ter del spec).
- Tag, release y actualización de seguridad e inventario: los hace el arquitecto después de aprobar.
- No subir `CARGA_MAX_TRABAJOS`, no usar Docker, no editar la skill del arquitecto ni `verificacion.txt` a mano.

PLAN_LISTO
