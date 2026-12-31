# Changelog

Los cambios que le importan a quien instala este paquete. Los 11 sistemas
municipales dependen de él, así que acá se anota **qué se rompe al subir** y qué
hay que hacer después de actualizar, no solo qué se agregó.

Formato: [Keep a Changelog](https://keepachangelog.com/es-ES/1.1.0/).
Versionado: [SemVer](https://semver.org/lang/es/).

## [Sin publicar]

### Seguridad

- `filament/filament` con piso `^5.12.5` en `require-dev`. El piso anterior permitía versiones afectadas por `PKSA-q7p6-368s-19tg`, `PKSA-75ty-vbr6-frrn` y `PKSA-wry4-pzwr-3r84`. `GHSA-vj32-9gpc-86v6` mantiene afectadas las versiones de Actions y Forms 5 anteriores a 5.12.5: las subidas de `ImportAction` y `RichEditor` podían exponer archivos privados y el arreglo es `27a5d005e`, que entra en `v5.12.5` y en ninguna anterior. `composer audit` no informa ese aviso porque Packagist no lo tiene.
- El conflicto de las aplicaciones consumidoras pasa a `>=5.0 <5.12.5` y ahora cubre también `filament/actions` y `filament/forms`: son los paquetes que llevan el arreglo de `GHSA-vj32-9gpc-86v6`, así que instalar solo los componentes, sin el metapaquete, tampoco puede quedar por debajo de 5.12.5.
- `livewire/livewire` entra en el conflicto con `>=4.0 <4.4.14`. `PKSA-knp3-g5f8-1pwv` es crítico (ejecución remota de código con componentes paginados) y Filament 5.12.5 todavía permite instalar Livewire 4.4.9: sin este tope, las aplicaciones que reciben Filament de forma transitiva podían quedar con una versión vulnerable.
- **Qué se rompe al subir:** si tu aplicación instala Filament 5, actualizalo a 5.12.5 o superior dentro de la rama 5 junto con este paquete; si fija un rango incompatible, ajustá primero su `composer.json`. Si tu aplicación usa Livewire 4, subilo a 4.4.14 o superior en la misma actualización. `egulias/email-validator` llega con `laravel/framework` y tiene que quedar en 4.0.7 o superior. Hay que nombrar los paquetes en el comando: `composer update muni-graneros/laravel-muni-shared egulias/email-validator masterminds/html5 nette/php-generator openspout/openspout -W`, y sumar `filament/filament livewire/livewire` si la aplicación los usa. Sin nombrarlos, Composer puede dejar instalada la versión anterior de este paquete. Filament sigue siendo opcional para las aplicaciones que no lo usan, como `atencionvecino`. Si `masterminds/html5` está en el `composer.lock` de tu aplicación, por `dompdf/dompdf` o por `symfony/html-sanitizer` 7, tiene que quedar en 2.15.1 o superior en la misma actualización.
  `nette/php-generator` tiene que quedar en 4.2.7 o superior y `openspout/openspout` en 4.33.3 o superior en la serie 4, o en 5.21.0 o superior en la serie 5, en la misma actualización.
- `egulias/email-validator` entra en el conflicto con `<4.0.7`. En producción llega por `symfony/mailer`, y el rango del aviso (`<=4.0.5`) no dice dónde está el arreglo de verdad: el rechazo del CRLF suelto (`ca66ca0`, #443) y el arreglo del uso cuadrático de CPU con dominios Unicode largos (`e5e9c9f`, #444) solo entran en `4.0.7`. Con la `4.0.6`, que el aviso ya da por buena, la inyección de comandos SMTP y el denial of service siguen vivos.
- `masterminds/html5` entra en el conflicto con `<2.15.1`. Llega a las aplicaciones por `dompdf/dompdf` (`^2.0`) y por `symfony/html-sanitizer` 7 (`^2.7.2`); la rama 8 de `html-sanitizer` ya no lo pide. `GHSA-c8mh-53w2-xfxq` declara afectadas las versiones `<=2.13.0` y ninguna corregida, pero el tope de profundidad de anidamiento (`33c964328`, `22508b6`) solo existe desde `2.15.1`: `2.13.1`, `2.14.0` y `2.15.0` no lo tienen. El bypass de CDATA se corrige en `2.14.0`.
- `nette/php-generator` en `4.2.7`, declarado en `conflict`: llega a los sistemas por el soporte del panel (`^4.0`), que lo pide en producción, así que sin este piso un adoptante podía quedarse con la `4.2.6` y conservar abierto el aviso [PKSA-x6zg-wxpr-hcw1](https://github.com/nette/php-generator/security/advisories/GHSA-gf66-crvh-w4mc) («untrusted input can be printed as code», con el arreglo de 4.2.5 incompleto), que declara afectadas las versiones `>=4.0.0,<4.2.7`. El aviso anterior, `PKSA-255c-td5d-vgjc`, cubría `>=4.0.0,<4.2.5`.
- `openspout/openspout` en `4.33.3` (serie 4) y en `5.21.0` (serie 5), declarados en `conflict`: el aviso [GHSA-2fvc-2hc6-3v92](https://github.com/openspout/openspout/security/advisories/GHSA-2fvc-2hc6-3v92) («XLSX reader: quadratic time on number formats with unclosed brackets») declara afectadas las versiones de la serie 4 hasta la 4.33.2 y las de la serie 5 hasta la 5.20.2; la serie 3 también está afectada y no recibirá arreglo. El arreglo upstream —el commit `8c00c83`, «don't take quadratic time on unclosed brackets in number formats»— llega en 4.33.3 y en 5.21.0. La lectura de XLSX entra por las acciones del panel, que piden la serie 4 de ese paquete; sin estos pisos, un consumidor puede quedarse con la 4.33.2 o con la 5.20.2 y seguir con el aviso abierto.

### Añadido

- Privacidad: comando `privacidad:registro`, que genera el borrador técnico del registro de actividades de
  tratamiento en `docs/registro-tratamiento.md` desde el código (modelos, columnas cifradas, categorías sugeridas
  por nombre de columna, finalidades de `privacidad:rat`, prunes agendados y medidas con evidencia). Lo que solo
  el responsable puede decir queda como «POR COMPLETAR POR EL RESPONSABLE» y `--escribir` no lo pisa: regenera
  solo los bloques entre `<!-- auto:NOMBRE:inicio/fin -->`. `--check` sale 1 si los bloques quedaron atrás del
  código, para usarlo en el CI. El documento no cita artículos, no lleva valores de datos ni de configuración y no
  es el registro oficial hasta su validación jurídica.
- Claves opcionales, sin declarar en `config/privacidad.php`: `privacidad.registro.ruta` (por omisión
  `docs/registro-tratamiento.md`), `privacidad.registro.modelos` (por omisión `[app_path('Models')]`) y
  `privacidad.registro.consola` (por omisión `routes/console.php`).

### Qué se rompe al subir

- Nada: es un comando nuevo y no cambia ninguno existente.

## [1.29.0] - 2026-12-11

### Seguridad

- SSO (`KeycloakSsoController`), inicio de sesión: el authorize lleva `nonce` y PKCE S256. El callback canjea el
  código con el `code_verifier` de la sesión y rechaza con 403 el `id_token` con otro `nonce`, con un `aud` que no
  incluye el `client_id`, o —si está configurado `services.keycloak.issuer`— con otro `iss`.
- SSO, back-channel logout: el `logout_token` tiene que traer `aud` con el `client_id`, el evento
  `http://schemas.openid.net/event/backchannel-logout`, un `iat` reciente (`services.keycloak.logout_token_vigencia`,
  300 s por defecto), ningún `nonce` y un `exp` no vencido si lo trae. Con `services.keycloak.issuer` configurado el
  `iss` se compara exacto; antes bastaba con que terminara en `/realms/<realm>`, y un token de otro host con el
  mismo nombre de realm pasaba esa comprobación.

### Qué se rompe al subir

- Nada por configuración: las dos claves nuevas son opcionales. Sin `services.keycloak.issuer`, el `iss` del logout
  token se sigue validando por el realm, como antes, con un aviso en el log.
- Un login que estaba a medio camino durante el despliegue (empezó antes, termina después) no tiene `nonce` ni
  verificador en la sesión y termina como antes.
- Una subclase que sobrescriba `redirigir()` y no guarde `sso_nonce` / `sso_code_verifier` queda sin nonce ni PKCE.
- Los tests de un sistema que armen el `id_token` con un `aud` de otro cliente ahora reciben 403.

### Qué hacer al subir

- Agregar en `config/services.php`, bajo `keycloak`, `'issuer' => env('SSO_ISSUER')` y poner en el `.env` el emisor
  exacto del realm (el `iss` de los tokens, p. ej. `https://sso.dominio/realms/municipio`). Si Keycloak se alcanza
  por varios hosts, separarlos con coma.
- `SECURITY.md`: cómo reportar una vulnerabilidad en privado (el reporte privado de vulnerabilidades de GitHub,
  pestaña **Security** → **Report a vulnerability**), en vez de un issue público.

### Eliminado

- Las notas internas de trabajo que no corresponden a un repositorio público: `docs/superpowers/` (planes y
  specs), `.superpowers/`, y en `docs/privacidad/` las decisiones pendientes del municipio, los hallazgos del
  ecosistema y las dos verificaciones en vivo de discapacidad. `docs/superpowers/` queda en `.gitignore`.
- Los `GRANT` del motor que vivían en el spec de pendientes pasan a `docs/privacidad/modulo.md`, sección «Paso de
  adopción: los permisos del motor». Las referencias del código y de la documentación apuntan ahí.

### Cambiado

- Los tests usan direcciones `@example.test` y direcciones IP de documentación (RFC 5737) en vez de correos y
  redes que podrían ser reales. Sin cambios de comportamiento.

## [1.28.0] - 2026-12-06

Menor: sin migraciones ni configuración nueva.

### Añadido

- `Muni\Shared\Privacidad\DelegadoDeProteccion`: decide en un solo lugar si el delegado de protección de datos
  está designado. `designado($valor)` devuelve el nombre recortado, o `null` si `PRIVACIDAD_DELEGADO` está
  ausente, vacía, en blanco o dice «por designar» (sin distinguir mayúsculas); `paraDocumento($valor)` devuelve
  el nombre o la leyenda `DelegadoDeProteccion::POR_DESIGNAR`.

### Cambiado

- El delegado lo designa la Municipalidad por decreto. Mientras no exista, la copia de datos que se le entrega
  al titular (`ExportacionDeDatos`) y el RAT en JSON (`privacidad:rat --json`) dicen «por designar» en
  `responsable.delegado`, en vez de `""` o `null`.
- `privacidad:diagnostico` y la advertencia del RAT siguen contando al delegado como pendiente —también si el
  `.env` dice literalmente «por designar»— y ahora lo explican como pendiente de designación por decreto.

### Qué se rompe al subir

- `responsable.delegado` ya no viene `""` ni `null` en la copia al titular ni en el RAT en JSON: viene
  «por designar». Quien decida «falta el delegado» con `blank()` o `=== ''` sobre esos documentos lo dará por
  designado; debe usar `DelegadoDeProteccion::designado()`. El 2026-12-06 se revisaron `laravel-arcop-panel` y
  `laravel-muni-ui` en clones locales de `develop` del 2026-10-24, que pueden estar desfasados, y ninguno leía
  el delegado. Los demás consumidores no se revisaron. Como sus constraints `^1.x` ya admiten la 1.28.0, el
  cambio les llega con el próximo `composer update`: hay que revisarlos antes de publicar el tag.

### Qué hacer al subir

- Cuando exista el decreto, poner el nombre en `PRIVACIDAD_DELEGADO`. Escribir «por designar» ahí no lo da por
  designado: el diagnóstico sigue reprobando.

## [1.27.4] - 2026-12-05

Parche. Sin migraciones ni configuración nueva.

### Seguridad

- `privacidad:reparar-anonimizaciones` ya no puede dejar la bitácora legal sin guardia en silencio. La reposición
  del trigger append-only va en su propio `try/catch`, se reintenta (un corte de conexión no puede condenar a la
  evidencia) y, si aun así no se repone, el comando lo dice fuerte —con el aviso de qué reponer— y sale con error.
  Antes, un fallo de la reposición mataba el comando y dejaba `privacidad_bitacora` alterable para siempre, sin
  que nadie se enterara.
- El guardia que el comando quita es ahora el de `privacidad_bitacora` y solo ese: es la única tabla a la que
  escribe a través del trigger (soltar la referencia de grupo), así que el guardia de `privacidad_textos` no se
  cae ni un segundo mientras se repara.
- Los grupos cuya evidencia nació DENTRO de la ventana de la anonimización vuelven a neutralizar su marca. La
  evidencia de esos grupos quedó sin `titular_ref` —es lo que pasa cuando el reloj cruza un segundo entre
  `acoger()` y el registro de la evidencia—, así que el grupo se quedaba sin frontera y la fila conservaba el
  sello exacto de la anonimización, la misma hora que queda en `personas.updated_at`: la correlación que la 1.27.1
  vino a cortar quedaba viva. La frontera se reconstruye desde el vínculo que la propia evidencia dejó,
  `datos->solicitud_id` → el `titular_ref` de la solicitud, y se le aplica la misma ventana que a los demás grupos.
  **Solo se puede reconstruir si la evidencia lleva ese vínculo**: la de la supresión (`supresion.aplicada`) lo lleva;
  la de la retención (`retencion.aplicada`) no, y sus grupos quedan sin tocar, con la hora exacta.
- Riesgo residual, para la EIPD: si la anonimización cruzó la medianoche entre escribir su marca y registrar su
  evidencia, esa marca queda del día anterior y el comando no la trunca. Es una ventana de milisegundos.

### Corregido

- `privacidad:reparar-anonimizaciones` trunca al día marcas finas que la anonimización NO tocó. La pregunta que
  ese comando tiene que responder es «¿la anonimización tocó esta marca?», y se hacía sobre `created_at` —la fila
  agrupada— en vez de sobre la marca: una solicitud agrupada que se resolvía tres meses después (la hora en que
  se le respondió al vecino) perdía su hora, y las marcas de un día anterior a la anonimización también. Ahora la
  marca se compara con la frontera de la anonimización —el día de la frontera, hasta la frontera misma—, igual
  que lo hace `Bitacora::truncarMarcasFinas()`.
- Un grupo sin evidencia —no hay ninguna fila que lo respalde— no se toca: sin frontera no se sabe qué
  anonimización lo agrupó, y truncar a ciegas baja al día la hora de un hecho de negocio que puede ser de hace
  meses. La evidencia que sí existe pero quedó sin `titular_ref` no corre en ese caso **si su frontera se puede
  reconstruir**: la de la supresión sí (lleva `datos->solicitud_id`), la de la retención no, y sus grupos quedan
  sin tocar.

### Qué se rompe al subir

- `privacidad:reparar-anonimizaciones` cuenta menos marcas para truncar. Dejan de neutralizarse exactamente dos
  cosas, y solo dos:
  1. **Las marcas que quedan fuera de la ventana de la anonimización**: las escritas después de la frontera —la
     hora en que se le respondió al vecino, si la solicitud se resolvió meses después— y las de un día anterior a
     la frontera —un hecho de negocio de otro día—. Antes las bajaba al día y destruía esa hora; ahora las
     conserva con su hora.
  2. **Las marcas de los grupos sin ninguna evidencia**: sin evidencia no hay frontera, y sin frontera no se sabe
     qué anonimización agrupó la fila, así que no se tocan. Antes se truncaban a ciegas.
- Lo que NO deja de neutralizarse: los grupos cuya evidencia quedó sin `titular_ref` —la evidencia nació dentro de
  la ventana— **y cuya frontera se puede reconstruir** (la de la supresión, que lleva `datos->solicitud_id`) siguen
  neutralizando su marca. La evidencia de la retención no lleva ese vínculo: sus grupos quedan sin tocar, con la
  hora exacta. Los grupos con evidencia y referencia tampoco cambian: se neutralizan igual que antes.
- Quien ya lo corrió con `--ejecutar` no recupera las horas perdidas (no quedan): a lo sumo, deja de perderlas en
  las corridas siguientes.

### Después de actualizar

- Volver a correr `php artisan privacidad:reparar-anonimizaciones` en simulación. Si antes contaba marcas que
  ahora no cuenta, son las de fuera de la ventana de la anonimización y las de los grupos sin evidencia: las dos
  cosas que este comando ya no destruye.
- No hay migración que correr: el SQL del trigger no cambió.

## [1.27.3] - 2026-12-04

### Cambiado

- `RegistroDeEvidencia::registrar` lanza `RunEnLaBitacora` si los datos traen un RUN (forma 12.345.678-5 o 12345678-5) o una clave run/rut/run_hash/numero_documento/cedula con valor.

### Corregido

- El motivo del maestro se enmascara.

### Al actualizar

- Subir a 1.27.3 DESPUÉS de fusionar el arreglo de la acreditación de edad (seguridad-graneros #396, atencionvecino #198): con el formulario viejo, acreditar con un número de cédula lanzaría la excepción.

## [1.27.2] - 2026-12-04

### Corregido

- Las marcas de anonimización tienen piso en `created_at`: una fila creada el mismo día ya no queda con una marca auditable anterior a su propia existencia.

### Seguridad

- La frontera de `desvincular($titular, desde:)` normaliza la zona horaria antes de comparar el binding sin zona, y las marcas `revocado_en`, `levantado_en` y `entregado_en` se truncan al día con techo en `ahora`.

### Qué se rompe al subir

- `revocado_en`, `levantado_en` y `entregado_en`, si la anonimización las escribe, quedan al día con piso en `created_at`. Las fechas futuras y las anteriores a la frontera no cambian.

### Después de actualizar

- Volver a correr `privacidad:reparar-anonimizaciones` en simulación, y con `--ejecutar` si cuenta algo. Ahora respeta el piso.

## [1.27.1] - 2026-12-04

### Seguridad

- Una anonimización (retención o supresión) podía dejar su propia evidencia con la referencia de grupo y la
  hora exacta del hecho, la misma que queda en `personas.updated_at`: desde la persona se llegaba a todas sus
  filas huérfanas. Pasaba cuando el reloj cruzaba un segundo entre `anonimizar()` y `desvincular()`, y también
  por filas agrupadas tocadas en la anonimización (`updated_at`, `resuelta_en` de la solicitud acogida).
  Arreglo: `AplicarRetencion` y `Supresiones` fijan el instante como primera sentencia de su transacción y lo
  pasan a `Bitacora::desvincular($titular, desde: $instante)` (parámetro nuevo y opcional: sin él la frontera
  sigue siendo «ahora»); las marcas finas de lo agrupado y el `updated_at` de la persona anonimizada quedan
  truncados al día.
- Riesgo residual, para la EIPD: si en un día hubo una sola anonimización, el día sigue enlazando a la persona
  con su grupo.

### Después de actualizar

- Correr `php artisan privacidad:reparar-anonimizaciones` (solo simula y cuenta). Si cuenta algo, correrlo otra
  vez con `--ejecutar`: suelta la referencia de las evidencias filtradas y de lo escrito desde su segundo, y
  trunca al día `updated_at`/`resuelta_en` de las filas agrupadas. Es idempotente y solo informa conteos.
- Si informa `Anonimizaciones registradas` > 0, cada sistema tiene que truncar al día el `updated_at` de sus
  personas ya anonimizadas: el paquete no conoce ese esquema y el comando no lo toca.

## [1.27.0] - 2026-11-30

Sin migraciones ni configuración nueva.

### Añadido

- `Muni\Shared\Privacidad\Contratos\DescribeComoSeBusca` con `comoSeBusca(): string`: interfaz OPCIONAL para
  que el buscador de titulares de un sistema diga por qué datos se busca (p. ej. «Busca por RUT o por nombre.»).
  `BuscaTitulares` no cambia: un buscador que no la implemente sigue siendo válido. `laravel-muni-ui` la usa para
  el texto de ayuda del selector de titular del alta ARCOP, que hasta ahora llamaba a un método que el contrato
  no declaraba (500 con un buscador que cumplía el contrato al pie de la letra).

### Qué hacer al subir

- Si el buscador de tu sistema ya define `comoSeBusca()` (lo exigía la interfaz original de muni-ui; hoy
  discapacidad y seguridad), agrégale `implements DescribeComoSeBusca`. El alias deprecado
  `Muni\Ui\Filament\Privacidad\Contratos\BuscaTitulares` es una interfaz vacía: implementarlo NO cuenta como
  declarar la ayuda. muni-ui 0.23.1 respeta todavía el método sin la interfaz, como transición; desde muni-ui
  0.24.0 el alta mostrará el texto por defecto si falta el `implements`.

## [1.26.0] - 2026-11-23

Menor: sin migraciones ni configuración nueva.

### Añadido

- `Geocoder::sugerencias($q, $limite, ?string $comuna = null)`: el parámetro opcional `$comuna` acota las
  sugerencias a esa comuna. El filtro se aplica en el servidor (sin tildes ni mayúsculas, contra
  `city`/`district`/`locality`; la provincia no cuenta) y, para Graneros, el recuadro de la comuna se envía a
  Photon. Sin el parámetro (o vacío) nada cambia: mismo pedido, misma caché.

## [1.25.0] - 2026-11-23

Menor: sin migraciones ni configuración nueva.

### Añadido

- `Geocoder::inversa(float $lat, float $lng)`: de coordenadas a `['dir', 'label', 'comuna']`, o `null` si las
  coordenadas son inválidas, el punto cae fuera de Chile, no hay calle o Nominatim no respondió (nunca lanza). A
  Nominatim solo viajan las coordenadas redondeadas a 4 decimales (~11 m), comparte su límite de peticiones y los
  logs no llevan coordenadas. Solo se cachean los aciertos (30 días).

## [1.24.1] - 2026-11-22

### Corregido

- `VariableDeEntorno::entero()` ya no convierte en 0 un valor vacío, booleano, decimal o ilegible: devuelve el valor
  de fábrica.
- La retención de privacidad omite, y lo avisa, un plazo de retención inválido en vez de purgar con plazo 0: una
  variable mal configurada ya no borra datos apenas vencen.

## [1.24.0] - 2026-11-03

Menor: sin migraciones. Configuración nueva opcional (`MUNI_CORREO_SISTEMA`, `MUNI_CORREO_UNIDAD`).
**Al subir, todos los correos Markdown del sistema cambian de aspecto**: la plantilla del paquete reemplaza a la de
`resources/views/vendor/mail`. Un test del sistema que busque el logo por URL o un pie propio va a fallar (ver
«Correo institucional» en el README).

### Añadido

- **Plantilla de correo institucional única.** Todo correo Markdown de un sistema que
  instale este paquete sale con el logo de la Municipalidad incrustado (`cid:`, no por URL:
  hay sistemas que solo se ven por VPN y la imagen remota no carga en el cliente), el
  nombre del sistema, la franja de siete colores, el petróleo `#355a63` en botones y
  enlaces, y el pie institucional (unidad opcional, «Ilustre Municipalidad de Graneros»,
  enlace al sitio y el aviso de correo automático). Reemplaza a los
  `resources/views/vendor/mail` de cada sistema y a su `mail.markdown.theme` local: la
  plantilla del paquete gana, y se aplica al resolver el renderer, así que una app que
  fije su configuración después no se la impone. Config `correo-institucional`
  (`MUNI_CORREO_SISTEMA`, `MUNI_CORREO_UNIDAD`, más `sitio`), fusionada desde el paquete.
  Un `Mailable` con `->html()` o `->view()` crudo no pasa por Markdown y no recibe la
  plantilla: hay que pasarlo a Markdown. Ver «Correo institucional» en el README para los
  pasos de adopción por sistema.
- **Plantilla de notificaciones en español, detrás de la de cada sistema.** El contenido
  del correo de una notificación (saludo, líneas, botón y despedida) es de cada sistema:
  su idioma y sus palabras. El paquete trae la suya en español —con la despedida
  institucional, «Saludos,» y el nombre configurado— pero como respaldo: el orden de
  búsqueda es `resources/views/vendor/notifications` del sistema, la del paquete y la del
  framework. La marca institucional (logo, franja, color y pie) sigue estando en
  `mail::message`, que sí es del paquete.

### Seguridad (rompe)

- **El SSO exige la firma verificada del `id_token`** (302179e, CWE-347). Antes, si la verificación contra el JWKS
  del realm fallaba, el callback decodificaba el token sin firma y lo aceptaba. Ahora el login se corta con **503**.
  Ante un fallo descarta la caché del JWKS y reintenta una vez, así que una rotación de llaves no lo deja cortado.
  **Al subir:** el sistema tiene que alcanzar el JWKS de Keycloak, y los tests que simulan el callback con un JWKS
  falso o un `id_token` sin firmar van a fallar: hay que firmarlos de verdad, como hicieron feria-graneros y
  licencias-graneros. La puerta de escape `services.keycloak.permitir_id_token_sin_firma` viene apagada y **no**
  debe encenderse en producción.

## [1.23.1] - 2026-10-19

Parche: sin migraciones, sin configuración nueva, sin cambios de API.

### Corregido
- **`privacidad:cifrar-texto-libre --ejecutar` ya no pisa lo que el sistema guarda mientras corre.**
  El comando lee de a 500 filas y reescribe fila por fila; el UPDATE iba solo por `id`, así que
  un valor guardado entre la lectura del lote y el UPDATE (una resolución, un levantamiento de
  bloqueo) se reemplazaba por el texto viejo cifrado y el cambio se perdía sin aviso. Ahora el
  UPDATE va condicionado al valor leído en cada columna que reescribe: la fila que cambió se
  salta y la salida informa cuántas (sin su contenido, que es dato personal); volver a correr el
  comando las cifra. Además, `--ejecutar` toma el candado `privacidad:cifrar-texto-libre` (store de
  caché por defecto, vence a la hora): una segunda corrida simultánea termina con error y no
  toca nada. La simulación no toma el candado.
- La línea de resumen con `--ejecutar` cambia de `N fila(s) con texto libre en claro cifradas.`
  a `N fila(s) con texto libre en claro, M cifrada(s).`. Quien parsee esa salida debe ajustarlo.

## [1.23.0] - 2026-10-16

Pone número de versión a lo que `control-acceso-graneros`, `discapacidad-graneros`,
`web-graneros` y `rrhh-graneros` instalaban desde la rama `feature/segundo-factor-muni-mfa`
(`"dev-feature/segundo-factor-muni-mfa as 1.22.0"`) para adoptar `laravel-muni-mfa`: que el
candado de producción y el SSO reconozcan ese paquete. Producción no debe colgar de una rama,
y una versión `dev-*` tampoco pasa la guarda de `laravel-muni-candados` 0.6.x
(`GuardaDeCredencialesDePlantilla::laGuardaEstaInstalada()` compara con `version_compare` la
versión instalada de este paquete). Esos cuatro sistemas tienen que pasar a `"^1.23"`. Entra
también lo acumulado en `develop` desde 1.22.0. Sin migraciones ni configuración nueva.

### Qué se rompe al subir

- **`conflict` con `filament/filament >=5.0 <5.10.1`.** Un sistema con Filament 5 anterior a
  5.10.1 en su `composer.lock` no puede subir este paquete sin subir Filament en el mismo
  `composer update` (`composer update filament/filament muni-graneros/laravel-muni-shared -W`).
  Es a propósito: 5.0–5.9 tienen las cuatro advisories del 2026-10-08. Filament 3 y 4
  (personas-graneros) y los sistemas sin Filament (atencionvecino) no se ven afectados.
  La rama `feature/segundo-factor-muni-mfa` no traía este `conflict`: un sistema que la usaba
  con Filament anterior a 5.10.1 sube los dos en el mismo comando. Con `^1.21` y Filament
  viejo, `composer update muni-graneros/laravel-muni-shared` sin `-W` no da error, pero
  instala la 1.22.1 en vez de la 1.23.0.
- **`SegundoFactorEnProduccion` es más estricto.** Con `APP_ENV=production`, `mfa.enabled` /
  `acceso.mfa.activa` presentes con un valor que no sea verdadero (`MFA_ENABLED=` vacío, `"0"`,
  `"false"`, basura) ahora cuentan como MFA apagada, y `mfa.show_code` en `"1"`/`"true"` como
  código regalado. Antes solo el booleano `false`/`true` exacto lo hacía saltar: un `.env` con
  `MFA_ENABLED=` dejaba la MFA apagada sin aviso. Si un sistema deja de arrancar o su
  `assertSegundoFactorNoSeRegala()` se pone rojo tras subir, el `.env` de producción estaba mal.

### Cambiado (MFA unificado: `laravel-muni-mfa`)

- `Sso\KeycloakSsoController` marca `auth.two_factor_verified` con el id del usuario (string)
  cuando el sistema tiene `laravel-muni-mfa` (`muni-mfa.enabled` definido); sin el paquete
  sigue guardando `true`, así que los sistemas con middleware local no cambian.
- `Seguridad\SegundoFactorEnProduccion` también mira `muni-mfa.enabled` y
  `muni-mfa.show_code`, las claves de `laravel-muni-mfa`. Sin esto, un sistema
  que adopta el paquete dejaba mudo `assertSegundoFactorNoSeRegala`: su
  configuración ya no vive en `mfa.*`. Nada se rompe al subir: las claves
  nuevas solo se miran si existen.

### Seguridad

- `filament/filament` (require-dev) con piso `^5.10` (antes `^5.0`): la suite del paquete se prueba contra la versión corregida de las cuatro advisories del 2026-10-08 (GHSA-6p72-cx74-63f5, GHSA-jpwg-8rw9-v3jj, GHSA-q2ph-j76w-c7qx y GHSA-9g92-9qj5-cqjc). No cambia lo que exige a quien lo instala: Filament sigue siendo opcional.

### Corregido

- `Assets::versionado()` (y `asset_versionado()`) vacía la caché de `stat` del archivo antes de
  leer el `mtime`: bajo Octane un worker vive horas y un archivo reemplazado mientras estaba
  vivo seguía saliendo con la versión vieja. En PHP 8.3 ni siquiera `touch()` la invalidaba
  (la prueba `AssetVersionadoTest` fallaba en 8.3 y pasaba en 8.4+).

### CI

- `permissions: contents: read` y `concurrency` en `ci.yml`.
- Escaneo de secretos (gitleaks 8.30.1 verificado por checksum, árbol + historial) en
  `secretos.yml`, con `.gitleaks.toml` para el único falso positivo (la URL del servicio de
  personas en `ApiPersonaResolverTest`).
- Dependabot: menores y parches de Composer en un solo PR (las mayores, sueltas) y todas las
  actions en otro. `actions/checkout` pasa a v7 y `spatie/laravel-permission` (require-dev)
  admite `^7.0 || ^8.0`. Nada de esto le llega a quien instala el paquete.

## [1.22.1] - 2026-10-13

Para quien instala el paquete es igual a 1.22.0: solo cambia su entorno de desarrollo. Se
publicó desde la rama `fix/filament-cve-2026-104181`, encima de `v1.22.0`, sin pasar por
`develop` ni por `main`; esta entrada se escribió al cerrar la 1.23.0.

### Seguridad

- `filament/filament` (require-dev) con piso `^5.10.1` (CVE-2026-104181 y las cuatro
  advisories del 2026-10-08). Desde 1.23.0 lo cubre el `conflict` con
  `filament/filament >=5.0 <5.10.1`, que sí alcanza a quien instala el paquete.

## [1.22.0] - 2026-10-01

Tres piezas nuevas, todas opt-in: no cambia nada si no se usan. No hay migración ni comando
post-actualización; solo publicar `idempotencia-config` si se quiere cambiar los valores por defecto.

### Añadido
- `Http\Middleware\AccionIdempotente`: hace idempotente un POST reintentado por una cola
  sin conexión. `Idempotency-Key` (UUID) opcional; guarda la primera respuesta 2xx (JSON,
  texto o 204, con su Content-Type; nunca streams ni archivos) por clase e id del usuario
  (como texto: ids UUID no colisionan) + método + ruta + clave (24 h por defecto) y la
  repite con `Idempotent-Replayed: true` y sin las demás cabeceras originales (cookies);
  `Cache::lock` por clave (503 + `Retry-After` si no se consigue); 422 si la clave no es
  UUID. `claveDeCache()`/`claveDeLock()` reciben el `Authenticatable`. Config publicable `idempotencia-config`
  (`idempotencia.ttl`, `.prefijo`, `.espera_del_lock`, `.vida_del_lock`). Opt-in: no
  cambia nada si no se usa.
- `Imagen\DecodificadorAcotado::preparar($binario, $maximoPixeles, $maximoBytes)` →
  `Imagen\ImagenPreparada` (`binario`, `extension`, `mime`, `sha256`): para imágenes subidas
  por terceros. Tope de bytes, MIME real por contenido (JPEG/PNG/WebP, nunca SVG),
  `getimagesizefromstring` antes de GD con tope de megapíxeles por llamada (anti bomba de
  descompresión), UNA decodificación y UNA recodificación sin EXIF, sha256 del binario
  resultante, y `decodificacionesHechas()`/`reiniciarContador()` para medirlo en tests.
  Requiere `ext-gd` y `ext-fileinfo` (en `suggest`).
- `Testing\AssertNingunPermisoHuerfano` (trait; `assertNingunPermisoHuerfano(array $excepciones = [],
  ?string $guard = null)`) sobre `Seguridad\PermisosHuerfanos::problemas()`: falla si existe un
  permiso de spatie/Shield que ningún rol recibe (caso real: el permiso del widget ARCOP «por
  vencer»). Las excepciones son explícitas y también se custodian (una que ya no existe o que
  ya recibe un rol falla); sin permisos en la base falla en vez de pasar en vacío.

### Corregido
- **Una variable de `config/privacidad.php` definida pero vacía ya no apaga el bloqueo ARCOP ni
  deja plazos y candado en cero.** `env('X', $default)` solo aplica el default con la variable
  AUSENTE; con `X=` (placeholder de compose sin rellenar, `.env` copiado del ejemplo) devolvía `''`:
  `PRIVACIDAD_BLOQUEAR_DURANTE_SOLICITUD=` dejaba de suspender el tratamiento durante una
  rectificación u oposición, los plazos de respuesta y de brecha valían 0 (toda solicitud nacía
  vencida) y `PRIVACIDAD_RETENCION_CANDADO_SEGUNDOS=` dejaba un candado sin vencimiento que paraba
  la retención para siempre tras una corrida muerta. Ahora vacío o en blanco vale como ausente
  (`Support\VariableDeEntorno`: `interruptor`, `entero`, `lista`). Sin migración ni comando: basta
  actualizar; quien tenga `config/privacidad.php` publicado (tag `privacidad-config`) debe copiar el cambio, porque su copia sigue con `env(X, default)`.
  Salió en el tag `v1.22.0`, aunque el CHANGELOG de ese tag la dejaba en «Sin publicar».

## [1.21.0] - 2026-09-07


### Añadido
- `Onboarding\OnboardingTourPolicy`: la política del Resource de Onboarding del
  panel, byte a byte idéntica en los 8 sistemas del ecosistema con panel Filament
  (`atencionvecino` no tiene panel Filament). Mismo patrón que
  `Auditoria\RolePolicy`/`ActivityPolicy`: delega todo en los permisos que Filament
  Shield genera (`view_any_onboarding_tour`, `create_onboarding_tour`, …), sin
  hardcodear ningún nombre de rol. Diferencia real con esas dos: el modelo que
  autoriza (`App\Models\OnboardingTour`) es LOCAL de cada sistema —no un modelo de
  un vendor que este paquete pueda requerir—, así que la política tipa
  `Illuminate\Database\Eloquent\Model` en vez del modelo concreto.
- `Onboarding\Pages\ListOnboardingToursBase` / `EditOnboardingTourBase` /
  `CreateOnboardingTourBase`: las tres páginas del Resource de Onboarding.
  Ninguna fija `$resource` — cada sistema la extiende apuntando a SU
  `OnboardingTourResource` local, igual que `Auditoria\Pages\ListActivitiesBase`.
  A diferencia de esa clase (vacía, porque el listado de auditoría no traía
  ninguna acción de cabecera), `ListOnboardingToursBase` y
  `EditOnboardingTourBase` SÍ traen `getHeaderActions()`
  (`CreateAction`/`DeleteAction` respectivamente): esa lógica también estaba
  duplicada idéntica en los 8 sistemas, no solo el sitio de herencia.

### No portado, y por qué
- **El modelo `App\Models\OnboardingTour`, su `OnboardingTourResource.php` y el
  `OnboardingToursSeeder` NO se mueven.** El modelo diverge de verdad entre
  sistemas (5 de 8 idénticos por `md5sum`; los otros tres solo difieren en
  bloques de PHPDoc de `ide-helper`, sin diferencia funcional) y depende de
  relaciones de dominio propias de cada sistema (`steps()`, `progress()`) que
  este paquete no puede poseer — mismo motivo que `LocalPersonaResolver`. El
  Resource tiene su propio formulario y tabla por sistema.
- **El controlador del API (`GET/POST /api/onboarding/*`), su configuración y
  las políticas de paso/progreso tampoco se mueven**, por el mismo motivo: no
  hay modelo propio que autoricen. Sistemas que extraen este módulo van a
  escribir su propio controlador local, así que antes de hacerlo conviene
  revisar el catálogo de arreglos cruzados entre sistemas —escapado de XSS,
  candado de IDOR en el reseteo de progreso ajeno, `mfa`/`throttle` por
  defecto, `user_id` nulo— que quedó documentado (código y tests) en
  `laravel-muni-onboarding` (repo local archivado, sin remoto ni adopción; ver
  el aviso al inicio de su README). No es código para copiar tal cual —cada
  sistema tiene su propio modelo y sus propias rutas—, es la lista de bugs ya
  resueltos que conviene no reintroducir.

### Notas de adopción
- Comparadas las 9 copias en disco (8 sistemas municipales + `atencionvecino`,
  que no tiene el módulo). `OnboardingTourPolicy` y `CreateOnboardingTour` son
  byte a byte idénticas en los 8. `ListOnboardingTours` diverge SOLO en estilo
  en `licencias-graneros` (`Actions\CreateAction::make()` contra
  `CreateAction::make()`, mismo comportamiento). `EditOnboardingTour` diverge
  igual en `licencias-graneros` y `feria-graneros` (`Actions\DeleteAction::make()`),
  la misma generación más vieja de Filament Shield ya documentada en
  `ActivityPolicy` (v1.20.0) — deuda de estilo, no una regla de negocio
  distinta. A diferencia de `ActivityResource`, `discapacidad-graneros` **no**
  diverge en namespace para `OnboardingTourResource`: los 8 sistemas usan el
  mismo `App\Filament\Resources\...`.
- Cada sistema que adopte esto borra su `app/Policies/OnboardingTourPolicy.php`
  y las tres páginas de `app/Filament/Resources/OnboardingTourResource/Pages/`,
  y apunta a las clases del paquete. El detalle por sistema está en el README,
  sección «Adopción de OnboardingTourPolicy y las páginas de Onboarding
  (§1.6)».
- `filament/filament` sigue como `suggest`, no como dependencia dura: el texto
  del `suggest` en `composer.json` ahora menciona también
  `Onboarding\Pages\*Base`.
- **Nada de lo agregado en esta versión necesita spatie/permission ni
  spatie/activitylog.** Verificado por reflexión: `OnboardingTourPolicy` solo
  tipa `Illuminate\Foundation\Auth\User` e `Illuminate\Database\Eloquent\Model`
  en la firma de sus métodos — ninguno de sus parámetros menciona `Filament` ni
  `Spatie` (hay una prueba que lo comprueba). Las tres páginas base sí importan
  clases de `filament/filament` (como ya hacía `ListActivitiesBase`), que sigue
  siendo `suggest`.

### Corregido

- Los candados `CredencialesDePlantilla` y `SegundoFactorEnProduccion` forzaban
  `app()['env'] = 'production'` para probarse y lo dejaban puesto. Contra SQLite
  no se notaba; contra MariaDB, la migración del caso siguiente entraba en la
  confirmación de `ConfirmableTrait` y ocho casos morían con un
  `BadMethodCallException` sobre el `OutputStyle` simulado que no menciona el
  entorno. Ahora restauran `testing` en un `afterEach`. Detectado por
  `composer test:mariadb`, que es para lo que existe.
## [1.20.0] - 2026-09-06

### Añadido
- `Auditoria\RolePolicy` y `Auditoria\ActivityPolicy`: las políticas de los Resources
  de Roles y de Auditoría del panel, que vivían copiadas byte a byte en 7 de los 8
  sistemas. Delegan en los permisos que genera Filament Shield (`view_any_role`,
  `create_role`, …), así que **no** hardcodean ningún nombre de rol: la diferencia
  entre `super_admin` y `administrador` la sigue resolviendo el `Gate::before` de
  cada sistema, fuera de la política.
- `Auditoria\Pages\ListActivitiesBase`: página base del listado de auditoría. No fija
  `$resource` — cada sistema la extiende apuntando a SU `ActivityResource` local.
- `Casts\EncryptedSeguro`: el cast de cifrado en reposo que tolera las filas heredadas
  en texto plano, copiado byte a byte en 7 de los 8 sistemas (todos menos
  `atencionvecino`, que no lo tenía). Se porta con el comportamiento EXACTO —cambiarlo
  dejaría ilegible lo que ya está escrito en siete bases de producción—. No reemplaza a
  `Privacidad\CifradoCast`: aquel truena ante un ciphertext manipulado, que es lo que
  se quiere para la evidencia ARCOP; este devuelve el valor crudo, que es lo que se
  quiere en una columna operativa a medio migrar.
- `Errores\ReporteDeErrores`: la comprobación de que las trazas de excepción van a un
  destino propio y no a un servicio extranjero (Ley 21.719), copiada byte a byte en 7
  de los 8 sistemas. La lista de destinos ajenos **no** es configurable a propósito:
  una lista que se puede acortar desde un `.env` no es un candado. `bootstrap/app.php`
  la sigue usando igual, cambiando solo el `use`.
- `Assets::versionado()` y la función global `asset_versionado()`: la URL de asset
  versionada por `mtime` que vivía en `app/Helpers/assets.php` en 7 de los 8 sistemas.
  Se exponen las DOS formas a propósito: la clase es lo que se prueba y lo que ve
  PHPStan; la función global es lo que ya escriben las plantillas Blade, así que
  adoptar el paquete no obliga a editar ninguna vista. La función conserva su guarda
  `function_exists`, de modo que el archivo del sistema y el del paquete conviven sin
  fatal mientras dura la adopción. El paquete pasa a declarar `autoload.files`; quien
  actualice desde una versión anterior con el autoloader ya generado necesita un
  `composer dump-autoload` (lo hace solo `composer update`).
- `Console\LimpiarDatosOperativosCommand`: el comando `env:clean-data` (mismo nombre
  de siempre, para no invalidar Makefiles ni runbooks), copiado byte a byte en 5 de los
  8 sistemas y en los dos scaffolds. Se registra solo. Dos cambios respecto de la copia
  local: la lista de tablas sale de `config/datos-operativos.php` (tag
  `datos-operativos-config`) en vez de una constante, y las claves foráneas se
  desactivan con `Schema::withoutForeignKeyConstraints()` en vez de
  `SET FOREIGN_KEY_CHECKS=0`, que era SQL de MySQL/MariaDB y hacía imposible probar el
  comando fuera de ese motor.
- `Seguridad\PermisosBajoOctane` + `Testing\AssertPermisosNoSeQuedanPegados`: el
  candado de que `permission.register_octane_reset_listener` esté en `true` donde corre
  Octane. Es lo que se extrae de `config/permission.php` **en lugar del archivo**: los 7
  sistemas que lo publicaron coinciden en todos los valores y ese booleano es el único
  que se aparta del default de spatie (`false`). Con el flag apagado, el registro de
  permisos sobrevive entre peticiones del mismo worker y a quien se le revoca un rol se
  lo sigue reconociendo. El trait es de PHPUnit y no necesita Pest.
- `Seguridad\SegundoFactorEnProduccion` + `Testing\AssertSegundoFactorNoSeRegala`:
  con `APP_ENV=production`, el segundo factor ni se apaga (`mfa.enabled` /
  `acceso.mfa.activa` en `false`) ni se regala (`mfa.show_code` /
  `acceso.mfa.mostrar_codigo` en `true`, que pinta el código en la propia pantalla de
  verificación). Lee la configuración que exista y **no escribe ninguna**.

### No portado, y por qué
- **`config/mfa.php` NO se mueve a este paquete.** Los siete archivos son cinco
  variantes distintas —`atencionvecino` describe un TOTP con `emisor` y sin
  `show_code`, `control-acceso` agrega el tope de códigos enviados— y, sobre todo, esa
  configuración ya tiene dueño: `laravel-muni-acceso` la expone como `acceso.mfa.*`
  leyendo las mismas variables de entorno (`MFA_ENABLED`, `MFA_SHOW_CODE`). Un `mfa.*`
  acá sería un segundo interruptor para la misma cerradura, que es peor que la copia.
  Lo que sí viaja es la regla que los siete comentan y ninguno hace cumplir, arriba.
- **`config/permission.php` tampoco.** Es el config que publica `spatie/laravel-permission`:
  traerlo ataría este paquete al esquema de configuración de spatie para custodiar un
  booleano. Viaja el booleano, como candado.

### Notas de adopción
- `filament/filament`, `spatie/laravel-permission` y `spatie/laravel-activitylog`
  entran como `suggest`, **no** como dependencia dura: `atencionvecino` consume este
  paquete (Privacidad, Persona, Correo) sin Filament y no debe instalarlos solo por
  actualizar.
- Cada sistema que adopte esto borra su `app/Policies/RolePolicy.php`,
  `app/Policies/ActivityPolicy.php` y su `ListActivities`, y apunta a las clases del
  paquete. El detalle por sistema —incluida la divergencia real de namespace de
  `discapacidad-graneros` y la deuda de estilo de `feria-graneros`— está en el
  README, sección «Adopción de RolePolicy, ActivityPolicy y ListActivitiesBase
  (§1.4)». Los 4 repos de KraftDo quedan fuera: son de otra entidad y no
  comparten paquete con la Municipalidad.
- **Corrección (07-09), sobre lo que decía esta misma entrada:** era falso que
  `personas-graneros` no requiera este paquete. Lo requiere desde julio, con el
  lock en v1.10.1 —anterior a que existiera `Auditoria\RolePolicy`—, y sus
  marcadores de Shield sin rellenar sí se arreglaron, en su propia copia local
  (`8fa2a24`): seis métodos (`forceDelete`, `forceDeleteAny`, `restore`,
  `restoreAny`, `replicate`, `reorder`) comparaban contra `'{{ ForceDelete }}'`
  y compañía, así que denegaban a todos salvo al `super_admin` que salva el
  `Gate::before`.
- **Trampa al adoptar, que costó descubrir:** `bezhansalleh/filament-shield`
  registra la policy de Roles con una ruta **hardcodeada**
  (`Gate::policy(Utils::getRoleModel(), 'App\Policies\RolePolicy')`) y solo si
  el archivo existe en disco. O sea que el sistema que adopte la clase del
  paquete **no puede borrar su `app/Policies/RolePolicy.php`**: tiene que
  dejarlo como fachada vacía que extienda la del paquete. Borrarlo deja la
  policy sin registrar y todo pasa a decidirlo el `Gate::before`.
- **Nada de lo agregado en esta versión necesita Filament ni Pest.** Verificado por
  reflexión con el autoloader del paquete: las siete clases y los dos traits nuevos solo
  dependen de `Illuminate\*`, `PHPUnit\Framework\Assert` y del propio `Muni\Shared`.
  `PermisosBajoOctane` menciona `Laravel\Octane\Octane` únicamente dentro de un
  `class_exists()`, y `laravel/octane` no es dependencia del paquete: hay una prueba que
  lo comprueba.
- El paso a paso de qué borra y qué configura cada uno de los ocho sistemas está en el
  README, sección «Adopción de lo pequeño (§1.5)». Dos avisos que no se pueden saltear:
  tras borrar `app/Helpers/assets.php` hay que correr `composer dump-autoload`, y el
  candado `Muni\Candados\Candados\ErroresNoSalenDelPais` necesita que se le pase
  `clase: \Muni\Shared\Errores\ReporteDeErrores::class` o seguirá buscando la clase
  borrada.

## [1.19.0] - 2026-09-05

### Añadido
- `Seguridad\CredencialesDePlantilla`: aborta el arranque en producción si la contraseña
  de la base de datos o la de cifrado de los respaldos siguen siendo las del
  `.env.example` público del scaffold. Portada desde
  `App\Support\CredencialesDePlantilla` de `scaffold-laravel-filament-pwa`, donde era
  la única protección — los ocho sistemas generados a partir de él no tenían la clase.
  Se engancha sola en `MuniSharedServiceProvider::boot()`: instalar el paquete alcanza,
  sin agregar ninguna línea al `AppServiceProvider` del sistema. La lista de valores
  vigilados es configurable (`config/credenciales-de-plantilla.php`, tag
  `credenciales-de-plantilla-config`), con los del scaffold como valor por omisión.

### Qué se rompe al subir
- **Un sistema que hoy esté en producción con `DB_PASSWORD=sistema_pass` o con la
  contraseña de respaldos del ejemplo dejará de arrancar** al actualizar a esta
  versión. Es a propósito: hoy arranca, y esa es exactamente la puerta abierta que
  la guarda cierra. Antes de desplegar esta versión conviene comprobar en cada
  servidor que esos dos valores ya no son los del ejemplo; si alguno lo es, el
  arreglo es cambiarlo, no saltarse la guarda. El mensaje del error dice qué
  variable cambiar y nunca imprime el valor configurado.
- No afecta a desarrollo (solo actúa con `APP_ENV=production`) ni al build de la
  imagen (no lanza mientras no haya `APP_KEY`, que es como arranca
  `package:discover` durante `composer install`).

## [1.18.0] - 2026-09-03

### Añadido
- `AssertEnvExampleCompleto` y `ContratoDeEnvExample`: el paquete trae su propio
  candado para que un `.env.example` no se desalinee de lo que `config()` lee.
  Los sistemas lo usan con un test de una línea.
- PHPStan nivel 8 y `composer audit` bloqueante en CI; Dependabot semanal contra
  `develop` (nunca contra `main`: el flujo del ecosistema es develop → main y
  una PR contra `main` se lo saltaría).

### Corregido
- El texto libre del módulo de Privacidad queda **cifrado en reposo** (Ley
  21.719). Requiere correr `php artisan privacidad:cifrar-texto-libre` una vez
  después de migrar; la migración crea las columnas, el comando traslada lo que
  ya estaba escrito en claro.
- `Bloqueos::vigente()` comparaba `titular_id` (varchar) contra un entero de PHP,
  así que MariaDB descartaba el índice del morph y escaneaba la tabla entera.
- El RUT y la dirección del vecino dejaban de estar en claro en los registros y
  en GlitchTip: el mensaje de excepción de Guzzle incluye la URI completa, y la
  URI llevaba el RUT.

## [1.17.1] - 2026-09-02
- El acceso federado deja de emitir la cookie de «Recordarme»: con SSO, esa
  cookie permite volver a entrar sin pasar por el proveedor de identidad.

## [1.17.0] - 2026-09-01
- `Geocoder` distingue «no pude preguntar» de «no existe» y deja de cachear los
  fallos, que envenenaban la caché durante horas ante una caída momentánea.

## [1.16.0] - 2026-08-25
- Módulo Privacidad: si procede entregar la copia, deja de ser una regla
  escondida en el motor del ciclo.

---

Antes de la 1.16.0 no se llevó changelog. El historial de `git log` es la
referencia para esas versiones.
