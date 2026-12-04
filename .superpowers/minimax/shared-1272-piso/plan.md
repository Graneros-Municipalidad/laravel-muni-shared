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
1. En `Bitacora`, agrega `public static function alDiaConPiso(CarbonInterface $marca, ?CarbonInterface $creado): CarbonInterface`.
   - Devuelve `max($marca->copy()->startOfDay(), $creado)`, y `startOfDay()` si `$creado` es `null`.
   - Si `$creado` es mayor que `$marca`, devuelve `$marca` sin tocarla: nunca deja la marca después de su valor original.
   - Docblock en español con el porqué: el día es el hecho auditable, pero ninguna marca puede quedar antes de que la fila existiera.
2. Reescribe `truncarMarcasFinas` fila por fila.
   - Trae `id`, la columna y `created_at` (`Schema::hasColumn($tabla, 'created_at')`; si la tabla no lo tiene, el piso es `null`) de las filas con `titular_ref = $ref` y `columna >= $frontera`.
   - Escribe `alDiaConPiso(valor, created_at)` por `id` y solo si cambia.
   - Mantén el comentario del porqué del cálculo en PHP: `DATE()` no se escribe igual en SQLite que en MariaDB.
3. En `AplicarRetencion.php:309-316` y `Supresiones.php:295-301`, la persona queda con `updated_at = Bitacora::alDiaConPiso($instante, created_at de la persona)`.
   - Lee el `created_at` con el mismo `newQueryWithoutScopes()->whereKey()->toBase()`, o desde `$titular->getAttribute($titular->getCreatedAtColumn())` si el modelo usa timestamps.
   - Si el modelo no tiene `created_at`, el piso es `null`.
4. En `RepararAnonimizacionesCommand::marcasFinas`:
   - el valor objetivo es `alDiaConPiso($marca, created_at de la fila)` (`created_at` ya viene en el `select`);
   - una fila cuenta solo si ese objetivo es distinto del valor actual;
   - así el comando es idempotente también con el piso.
5. En los tests existentes:
   - Cambia `sinMarcasFinasEnLoAgrupado` para que acepte «antes del día de la anonimización», «00:00:00» o «igual a `created_at` de la fila». Nada más.
   - En `VentanaDeAnonimizacionTest.php:231-266`, las expectativas `'00:00:00'` pasan a `toBe(alDiaConPiso(...)->format(...))` SOLO donde la fila o la persona se crea el mismo día de la anonimización. Donde se creó días antes, se quedan en `'00:00:00'`. No se borra ninguna aserción.

Tests nuevos. En `tests/Privacidad/VentanaDeAnonimizacionTest.php`, `describe('piso en created_at (1.27.2)')`:
- **`alDiaConPiso`**:
  - `13:37:21` con `created_at` `09:40:10` del mismo día → `09:40:10`;
  - con `created_at` del día anterior → `00:00:00`;
  - con `created_at` `null` → `00:00:00`;
  - con `created_at` posterior a la marca → la marca sin cambios.
- **Supresión recibida y acogida el mismo día:**
  - `travelTo` hoy a las 09:40:10 para crear la persona (a las 09:15:00) y la solicitud;
  - `travelTo` hoy a las 13:37:21 para `Supresiones::aplicar`;
  - se espera `resuelta_en == recibida_en` (09:40:10) y `updated_at >= created_at` en la solicitud;
  - se espera `updated_at == 09:15:00` en la persona;
  - ninguna marca agrupada coincide con 13:37:21.
- **Retención de una persona creada el mismo día:** la persona queda con `updated_at == created_at`.

En `tests/Privacidad/RepararAnonimizacionesTest.php`:
- el mismo escenario sembrado «a la antigua», con la hora exacta: `--ejecutar` lo deja con piso y no a medianoche;
- una segunda corrida cuenta 0 marcas.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php tests/Privacidad/RepararAnonimizacionesTest.php` (rojo antes, verde después)

## Tarea 2 — Zona horaria de la frontera
`Bitacora.php:305` → `$ventana = Carbon::instance($desde ?? now())->setTimezone(now()->getTimezone())->startOfSecond();`. Comentario del porqué: el binding sale como `Y-m-d H:i:s` sin zona.

Test en `VentanaDeAnonimizacionTest.php`: `desvincular($titular, desde: $instante->copy()->setTimezone('Asia/Tokyo'))` deja exactamente las mismas filas con y sin referencia que con `desde: $instante` en la zona de la app. Hay que comparar los dos conjuntos de ids en dos escenarios gemelos, o en uno solo con dos titulares.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php` (rojo antes, verde después)

## Tarea 3 — Más marcas finas y techo
1. `MARCAS_FINAS = ['updated_at', 'resuelta_en', 'revocado_en', 'levantado_en', 'entregado_en']`. Actualiza su docblock: son marcas de un hecho que la anonimización puede estampar.
2. En `truncarMarcasFinas` (y en el comando, que reutiliza la constante), agrega el techo `->where($columna, '<=', now())`, para no truncar nunca un plazo futuro.
3. `sinMarcasFinasEnLoAgrupado` recorre `Bitacora::MARCAS_FINAS` en vez de su lista fija.

Tests:
- Dentro de la transacción de una supresión, un consentimiento de la persona revocado en ese mismo instante. Hazlo con un `PropagaSupresion` de prueba que llame a la revocación del paquete; si eso no existe, con un `DB::table('privacidad_consentimientos')->update(['revocado_en' => now()])` en el `beforeEach` del escenario, dentro de la anonimización. Su `revocado_en` queda truncado con piso.
- Una fila agrupada con `entregado_en` en el futuro (+2 días) no se toca.

Verificación:
- `vendor/bin/pest tests/Privacidad/VentanaDeAnonimizacionTest.php`

## Verificación final
- `vendor/bin/pest`
- `vendor/bin/phpstan analyse --memory-limit=1G`
- `vendor/bin/pint --test`
- El arquitecto corre `composer test:mariadb` (Docker). El constructor no.

## CHANGELOG
En `## [Sin publicar]`, «Se publicará como **1.27.2** (parche): sin migraciones ni configuración nueva.», más:
- en Corregido, el piso en `created_at`;
- en Seguridad, la zona horaria de `desde` y las marcas nuevas con su techo;
- en «Después de actualizar», volver a correr `privacidad:reparar-anonimizaciones` en simulación, y con `--ejecutar` si cuenta algo.

## Fuera de alcance
- Mover el truncado de la persona a `desvincular()` y cubrir todas sus columnas de instante (punto 2 de la comparación). Hoy ningún `anonimizar()` del ecosistema estampa otra columna: queda como nota para la EIPD.
- `personas.updated_at` histórica de cada sistema: el comando no la toca, igual que en 1.27.1.

## Reglas para el constructor
- Sin Docker y sin `CARGA_MAX_TRABAJOS`.
- No editar `verificacion.txt` a mano ni la skill. No leer `.env`.
- Commit por tarea con `git -c core.fsmonitor=false commit --only -m "…" -- <rutas>`, en español y sin atribución a IA. Sin push.
- Si un test existente choca con el piso, ajusta SOLO la expectativa que el plan nombra; no borres aserciones.

PLAN_LISTO
