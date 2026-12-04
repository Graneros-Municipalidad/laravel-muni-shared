# Plan: laravel-muni-shared 1.27.2: piso en created_at, zona horaria de la frontera y más marcas finas

## Datos de cliente: no

## Objetivo
Cerrar las diferencias que encontró la comparación con el arreglo hermano de Hefesto (hefesto-laravel-shared, develop 5b04b40e), sobre la 1.27.1 (develop b306648).

1. **Defecto real:** el truncado al día no tiene piso en `created_at`. Una supresión recibida a las 09:40:10 y acogida a las 13:37:21 del mismo día queda con `resuelta_en = 00:00:00 < recibida_en` y `updated_at < created_at`. Lo mismo le pasa a una persona creada y anonimizada el mismo día. No filtra datos, pero deja incoherente la evidencia legal (plazos negativos), y el comando de reparación repite el error.
2. **Latente:** `desvincular($titular, desde:)` no normaliza la zona horaria de `$desde`. Un Carbon en otra zona corre la ventana algunas horas. Si la corre hacia adelante, la evidencia vuelve a recibir la referencia y la fuga se reabre.
3. **Latente:** `MARCAS_FINAS` solo trae `updated_at` y `resuelta_en`, y no tiene techo `<= ahora`. Si la anonimización escribiera `revocado_en`, `levantado_en` o `entregado_en`, esa hora exacta quedaría en una fila agrupada.

Zona sensible (privacidad). La construye Codex, no MiniMax. Revisa agy; si agy da 429, Opus.

## Diagnóstico (archivo:línea, en b306648)
- `src/Privacidad/Bitacora.php:305`: `$ventana = ($desde ?? now())->copy()->startOfSecond();` sin `setTimezone`.
- `src/Privacidad/Bitacora.php:459`: `MARCAS_FINAS = ['updated_at', 'resuelta_en']`.
- `src/Privacidad/Bitacora.php:476-496`, `truncarMarcasFinas`:
  - actualiza por VALORES DISTINTOS a `startOfDay()`, sin piso en `created_at` y sin techo;
  - se llama con `->where($columna, '>=', $frontera)`.
- `src/Privacidad/AplicarRetencion.php:309-316` y `src/Privacidad/Supresiones.php:295-301`: persona → `updated_at = $instante->startOfDay()`, sin piso en su `created_at`.
- `src/Privacidad/Console/RepararAnonimizacionesCommand.php:236-240`: `$valores[$columna] = $marca->startOfDay()`, sin piso, y la columna sale de `Bitacora::MARCAS_FINAS`.
- `tests/Privacidad/VentanaDeAnonimizacionTest.php:111-125` (`sinMarcasFinasEnLoAgrupado`) y las expectativas `'00:00:00'` de `:231-266` suponen que todo queda a medianoche. Con el piso, lo correcto es «a medianoche o igual a su propio `created_at`».
- Columnas de tipo instante de las tablas del paquete (`database/migrations`): `entregado_en`, `levantado_en`, `revocado_en`, `resuelta_en`, `recibida_en`, `otorgado_en`, `ocurrido_en`, `vence_en`, `vigente_desde`, `vigente_hasta`, `desde`, `detectada_en`, `notificada_*_en`, `vence_notificacion_agencia_en`.

## Patrones de diseño (Refactoring Guru)
No amerita un patrón GoF. Es una regla de redondeo, `max(inicio del día, created_at)`, y va en un único método estático `Bitacora::alDiaConPiso()`, reutilizado en los cuatro sitios. Esto es Extract Method, para no duplicar la regla, y no un patrón de la lista.

## Tarea 1 — Piso en `created_at` en los cuatro sitios que truncan
1. En `Bitacora`, agrega `public static function alDiaConPiso(CarbonInterface $marca, ?CarbonInterface $creado): CarbonInterface`, con este cuerpo literal (no muta ningún argumento):
   ```php
   $dia = $marca->copy()->startOfDay();
   if ($creado === null) { return $dia; }
   if ($creado->gt($marca)) { return $marca->copy(); }
   return $creado->gt($dia) ? $creado->copy() : $dia;
   ```
   El docblock en español explica el porqué: el día es el hecho auditable, pero ninguna marca puede quedar antes de que la fila existiera. Los llamadores pasan `Carbon::parse((string) $fila->created_at)` cuando no es `null`.
2. Reescribe `truncarMarcasFinas` fila por fila.
   - Trae `id`, la columna y `created_at` de las filas con `titular_ref = $ref` y `columna >= $frontera`. Si la tabla no tiene `created_at` (`Schema::hasColumn`), el piso es `null`.
   - Escribe `alDiaConPiso(valor, created_at)` por `id`, y solo si el valor cambia.
   - Mantén el comentario del porqué de hacerlo en PHP: `DATE()` no se escribe igual en SQLite que en MariaDB.
3. En `AplicarRetencion.php:309-316` y `Supresiones.php:295-301`, la persona queda con `updated_at = Bitacora::alDiaConPiso($instante, $creado)`.
   - `$creado` se lee SIEMPRE de la base: `$titular->newQueryWithoutScopes()->whereKey($titular->getKey())->toBase()->value($titular->getCreatedAtColumn())`, parseado con `Carbon::parse` si no es `null`. El titular de `ResuelveTitularesVencidos::vencidos()` puede venir con columnas parciales.
   - Si `getCreatedAtColumn()` es `null` o el valor es `null`, el piso es `null`.
4. En `RepararAnonimizacionesCommand::marcasFinas`:
   - el valor objetivo es `alDiaConPiso($marca, created_at de la fila)`; `created_at` ya viene en el `select`;
   - una columna cuenta solo si el objetivo es distinto del valor actual, para que el comando siga siendo idempotente.
5. Las expectativas `'00:00:00'` existentes de `VentanaDeAnonimizacionTest.php:171-266` NO se tocan: esas personas y solicitudes se crean 3 días antes (`:145`, `:213`), así que el piso no las cambia. `sinMarcasFinasEnLoAgrupado` pasa a aceptar «antes del día de la anonimización», «00:00:00» o «igual al `created_at` de la fila». Nada más.

Tests nuevos, en `tests/Privacidad/VentanaDeAnonimizacionTest.php`, `describe('piso en created_at (1.27.2)')`:
- **`alDiaConPiso`:**
  - marca de hoy 13:37:21 y `created_at` de hoy 09:40:10 → 09:40:10;
  - `created_at` del día anterior → 00:00:00;
  - `created_at` null → 00:00:00;
  - `created_at` posterior a la marca → la marca;
  - en todos los casos, `$marca` y `$creado` siguen iguales después de la llamada.
- **Supresión del mismo día:**
  - `travelTo(today()->setTime(9,15,0))` → crear la persona;
  - `travelTo(today()->setTime(9,40,10))` → `Solicitudes::registrar` de la supresión;
  - `travelTo(today()->setTime(13,37,21))` → `Supresiones::aplicar`;
  - se espera `resuelta_en === …09:40:10` y `updated_at === …09:40:10` en la solicitud, y `updated_at === …09:15:00` en la persona.
- **Retención del mismo día:**
  - persona creada a las 09:15:00 con el inicio de tratamiento hace 6 años (el campo que use `PersonaDePrueba`/`ResuelveTitularesVencidos` en los tests existentes);
  - `AplicarRetencion` a las 13:37:21;
  - se espera `updated_at === …09:15:00` en la persona.

En `tests/Privacidad/RepararAnonimizacionesTest.php`: una solicitud agrupada sembrada con `created_at` 09:40:10 y `resuelta_en`/`updated_at` 13:37:21 del mismo día.
- Tras `--ejecutar`, queda 09:40:10.
- Una segunda corrida cuenta 0 marcas.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php tests/Privacidad/RepararAnonimizacionesTest.php` (rojo antes, verde después)

## Tarea 2 — Zona horaria de la frontera
`Bitacora.php:305` → `$ventana = Carbon::instance($desde ?? now())->setTimezone(now()->getTimezone())->startOfSecond();`. Comentario del porqué: el binding sale como `Y-m-d H:i:s` sin zona.

Test en `VentanaDeAnonimizacionTest.php`:
- fija `$instante = now()->startOfSecond()`;
- registra una evidencia `retencion.aplicada` del titular en `$instante`;
- `expect($instante->copy()->setTimezone('Asia/Tokyo')->format('Y-m-d H:i:s'))->not->toBe($instante->format('Y-m-d H:i:s'))`, para comprobar que la zona difiere de verdad;
- `desvincular($titular, desde: $instante->copy()->setTimezone('Asia/Tokyo'))`;
- esa evidencia queda con `titular_ref === null`, y la historia previa (`beforeEach`, hace 3 días) conserva la referencia.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php`, con `--rojo` antes del arreglo.

## Tarea 3 — Más marcas finas en `desvincular` (el comando NO cambia de columnas)
Orden obligatorio de rojo y verde:
1. Escribe primero el test de `revocado_en`:
   - siembra un consentimiento del titular hace 3 días (`travelTo(now()->subDays(3))`, con el API del paquete o un insert directo con `titular_id`);
   - registra `EntradaBitacora::created` con el patrón de `cruzarElSegundoTrasLaEvidencia` (`:97-104`): cuando `evento === 'supresion.aplicada'`, hace `DB::table('privacidad_consentimientos')->where('titular_id', $id)->update(['revocado_en' => now()])`, que queda dentro de la transacción y después de `$instante`;
   - aplica la supresión;
   - se espera `revocado_en` a las 00:00:00 de hoy, porque su `created_at` es de otro día.
   Córrelo en ROJO con `verificar.sh 3 --rojo`.
2. Amplía `Bitacora::MARCAS_FINAS = ['updated_at', 'resuelta_en', 'revocado_en', 'levantado_en', 'entregado_en']` y actualiza su docblock. Ese test queda en verde.
3. Escribe el test del techo: una fila agrupada del titular con `entregado_en` = +2 días queda intacta tras la supresión. Córrelo en ROJO.
4. Agrega en `truncarMarcasFinas` el `->where($columna, '<=', now())`. El test queda en verde.
5. `RepararAnonimizacionesCommand` deja de usar `Bitacora::MARCAS_FINAS` y declara `private const MARCAS_REPARABLES = ['updated_at', 'resuelta_en'];`.
   - El docblock explica el porqué: el comando no filtra por frontera, así que truncaría la hora real de revocaciones y entregas legítimas de meses atrás.
   - Ninguna versión anterior estampaba esas columnas en la anonimización: no hay nada histórico que reparar en ellas.
   - Además, en su bucle por columna (`:231`), salta con `continue` toda marca posterior a `now()`. Es PHP, no un `where` sobre la fila.
6. Test en `RepararAnonimizacionesTest`:
   - siembra un consentimiento agrupado con `revocado_en` de hace 30 días a las 10:23:47, una información con `entregado_en` y un bloqueo con `levantado_en`, todos a horas no redondas;
   - después de `--ejecutar`, los tres siguen idénticos.
7. `sinMarcasFinasEnLoAgrupado` usa una lista EXPLÍCITA de las cinco columnas (no la constante). Test aparte: `expect(Bitacora::MARCAS_FINAS)->toEqualCanonicalizing(['updated_at','resuelta_en','revocado_en','levantado_en','entregado_en'])`.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php tests/Privacidad/RepararAnonimizacionesTest.php`

## Verificación final
- `vendor/bin/pest`
- `vendor/bin/phpstan analyse --memory-limit=1G`
- `vendor/bin/pint --test`
- El arquitecto corre `COMPOSER_PROCESS_TIMEOUT=0 composer test:mariadb` (Docker), no el constructor. `RepararAnonimizacionesTest` se salta en MariaDB (`:24-26`), así que esa corrida no cubre el comando: lo cubre la suite SQLite.

## CHANGELOG
En `## [Sin publicar]`, poner «Se publicará como **1.27.2** (parche): sin migraciones ni configuración nueva.» y agregar:
- **Corregido:** el piso en `created_at`.
- **Seguridad:** la zona horaria de `desde` y las marcas nuevas con su techo.
- **Qué se rompe al subir:** `revocado_en`, `levantado_en` y `entregado_en`, si la anonimización las escribe, quedan al día con piso en `created_at`. Las fechas futuras y las anteriores a la frontera no cambian.
- **Después de actualizar:** volver a correr `privacidad:reparar-anonimizaciones` en simulación, y con `--ejecutar` si cuenta algo. Ahora respeta el piso.

## Fuera de alcance
- Mover el truncado de la persona a `desvincular()` y cubrir todas sus columnas de instante (punto 2 de la comparación). Hoy ningún `anonimizar()` del ecosistema estampa otra columna: queda como nota para la EIPD.
- `personas.updated_at` histórica de cada sistema: el comando no la toca, igual que en 1.27.1.

## Reglas para el constructor
- Sin Docker y sin `CARGA_MAX_TRABAJOS`.
- No editar `verificacion.txt` a mano ni la skill. No leer `.env`.
- Commit por tarea con `git -c core.fsmonitor=false commit --only -m "…" -- <rutas>`, en español y sin atribución a IA. Sin push.
- Si un test existente choca con el piso, ajusta SOLO la expectativa que el plan nombra; no borres aserciones.

PLAN_LISTO
