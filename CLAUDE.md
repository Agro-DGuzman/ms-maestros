# ms-maestros

Microservicio de maestros e identidad de Agropartners. Réplica de SAP en modo
solo-lectura más el ingreso a la App por WhatsApp.

## Cómo correr las cosas

```sh
composer test              # unitarias + feature + arquitectura
composer stan              # Larastan nivel 9
composer lint              # Pint (agregar -- --test para no escribir)
composer test:integration  # necesita Keycloak vivo
```

Los tres primeros tienen que estar en verde antes de cualquier commit.

**El push va a los dos remotos**: `git push azure main` y `git push origin main`.
El pipeline de despliegue escucha **Azure Repos** (`azure`); GitHub (`origin`)
es la copia. Un push solo a `origin` no despliega nada, y no avisa.

## Estructura

```
src/Core/          andamiaje portado del core Java: Result, Mediator, behaviors
src/Maestros/      socios, grupos, personas de contacto (réplica de SAP) y el
                   catálogo de productos (propio, no réplica)
src/Identidad/     desafío de ingreso, sesiones, credenciales
app/               el host: Laravel, providers, envelope HTTP, adaptadores
```

Cada módulo se parte en `Domain/`, `Application/`, `Infrastructure/` y
`Presentation/`.

## Reglas que los tests de arquitectura hacen cumplir

`tests/Architecture/EstructuraTest.php` las verifica; no relajarlas para que
pase algo, porque una regla en rojo es un hallazgo real.

- **PHP 8.4** y `declare(strict_types=1);` en **todos** los archivos de `src/`.
  Las imágenes de `docker/Dockerfile` y de `azure-pipelines.yml` toman el último
  parche de la 8.4 en cada build (`php8.4-trixie`, `8.4-cli-trixie`), así que
  un parche de seguridad entra con el próximo push. Debian va fijo en trixie
  porque el driver de SQL Server depende de su versión. `composer.json` pone el
  piso (`^8.4.27`) y fija `config.platform.php`: la imagen de Composer corre
  PHP 8.5, y sin eso podría elegir paquetes que la app no puede correr.
- **PSR-4:** `Core\` → `src/Core/`, `Maestros\` → `src/Maestros/`,
  `Identidad\` → `src/Identidad/`, `App\` → `app/`, `Tests\` → `tests/`.
- **`Core/` no referencia `Illuminate\`.** Si el core necesita algo del
  framework, se define un puerto en `Core/Contracts/` y el adaptador vive en
  `app/`. Así entró `Transactor` cuando la transacción se mudó al pipeline.
- **`Maestros/` no referencia `Identidad\`**, y `Identidad\Domain` toma de
  Maestros solo el vocabulario de contacto (`Celular`, `IdDePersona`): ni
  agregados ajenos ni capas internas.
- **El `Domain/` y el `Application/` de cualquier módulo no conocen Eloquent,
  Laravel, ni la `Infrastructure` de nadie.** Eloquent vive solo en
  `Infrastructure`.
- Todo lo que Identidad le pregunta a Maestros pasa por el puerto
  `DirectorioDeContactos`. Ninguna consulta cruza de un esquema al otro.

### Ojo con la forma de las reglas de Pest

Pest combina las listas con AND: `expect([a, b])->not->toUse([x, y])` solo
falla si **las dos** capas usan **los dos** destinos, así que una regla escrita
con listas en los dos lados se relaja sola hasta no verificar nada. Una regla
por par (capa, prohibido) — los `foreach` de `EstructuraTest.php` las generan.

Por lo mismo, ningún test de arquitectura usa `get_declared_classes()`: con
autoload perezoso casi nada está cargado y el test pasa en verde sin mirar
nada. `Tests\Soporte\Clases::deSrc()` recorre el filesystem, y `AlcanceTest`
afirma primero que el recolector encontró algo.

## Nombres

Andamiaje en inglés (`Entity`, `Repository`, `save`, `find`, `Transactor`);
negocio en español (`Socio`, `DesafioDeIngreso`, `alcanza`). Sin prefijo `I`
en interfaces. Comentarios y mensajes de commit en español.

Los comentarios explican **por qué**, no qué. Si un comentario describe lo que
la línea siguiente ya dice, sobra.

## Contratos que no se negocian

- **Envelope:** `{ data, success, error }`, exactamente esos tres campos,
  construido desde un `Result` y nunca a mano. `success: true ⟹ error: null`;
  `success: false ⟹ data: null`. La forma de cada respuesta la fija el
  contrato, y `ContratoDeRespuestasTest` valida cada status contra su esquema.
  **Una ruta que no existe también responde el envelope**, pida JSON o no:
  404 `RUTA_INEXISTENTE` y 405 `METODO_NO_PERMITIDO`, con el método y la ruta
  que llegaron en la descripción (`ErroresDeRuta`). Esos pedidos no pasan por
  `ForzarJson`, que es middleware de ruta, y el Sincronizador no manda `Accept`:
  sin esto su registro guardaba la página HTML de Laravel en lugar de la ruta
  que el APIM había reenviado. Solo `/admin` conserva su página de error.
- **`structuredMessage` es el desglose por campo** (`{ campo, codigo, mensaje }`),
  no la plantilla del mensaje: solo lo llenan los `FieldError`, y un error que
  no es de un campo lo deja vacío. Una petición mal formada es **400**; el
  contrato reserva 422 para una regla de negocio violada.
- **La configuración de la App falla distinto según lo que protege.**
  `/version`, `/bancos` y `/contactos/atencion-al-cliente` leen dos tablas que
  se cargan a mano: `maestros.cuentas_bancarias` y el diccionario
  `maestros.configuracion_app` (`database/sql/maestros-configuracion.sql`, con
  su ejemplo al lado). El diccionario solo acepta las claves que el código lee
  (`ConfiguracionDesdeLaBase::CLAVES`), y una prueba exige que el script repita
  la misma lista. Los valores reales no van al repo. Sin versiones cargadas,
  `/version` **deja pasar a todos**: fallar cerrado por un valor que falta
  bloquearía a todos los socios a la vez. Sin bancos o sin teléfono, en
  cambio, responde 500 `CONFIGURACION_INCOMPLETA`, nunca una lista vacía, que
  le diría al socio que no hay dónde pagar. Se leen en cada pedido, para que
  un valor mal cargado rompa solo su endpoint.
- **El catálogo de productos es réplica de SAP en parte.** La ingesta escribe la
  ficha; **la descripción y los cuatro enlaces son solo del back-office** y
  ningún envío de SAP los toca. **Cada artículo de SAP es un producto**
  (`ItemCode` → `codigo_articulo`), así que «ALVO - 5 L» y «ALVO - 1 L» son dos
  tarjetas. Pasa por `vigenteDesde` con la regla de los socios y la baja es
  lógica (`dado_de_baja_el`), de modo que un artículo inactivo un tiempo vuelve
  con su ficha y sus enlaces intactos. **La categoría se asigna desde SAP** por
  código, y el nombre de una que ya existe no se pisa nunca. **Un dato vacío de
  SAP no borra nada**: la ingesta escribe solo lo que trae valor, hasta que se
  concilie la ficha, porque los campos de usuario de `OITM` suelen llegar en
  blanco y borrarían lo que cargó la web. Su estructura en SQL Server
  es `database/sql/maestros-productos.sql`, el mismo script con el que se
  cargan los datos; la migración lo ejecuta, y en SQLite arma una copia con
  Blueprint **sin los CHECK**: si se cambia uno, se cambia el otro. Para la App
  un producto existe solo si está activo, sin baja, tiene `codigo_articulo` (el
  `itemCode` del contrato), tiene categoría y no está oculto; lo demás puede
  cargarse de a poco sin aparecer. La regla vive en una sola clase,
  `VisibilidadDeProductos`, que también decide el anuncio de producto nuevo. Cada documento es una columna de URL, porque el contrato
  admite tres tipos fijos. **Las categorías, en cambio, son datos**: el `enum`
  de `CodigoCategoria` del contrato son ejemplos y el catálogo real tiene más
  (fungicidas, biológicos, coadyuvantes), así que ni la tabla ni el código las
  limitan. `/categorias` muestra solo las que tienen productos visibles, y
  filtrar `/productos` por una que existe pero está vacía no es un error.
  **`buscar` mira solo el nombre**, palabra por palabra (todas tienen que
  estar), sin mayúsculas ni acentos, y no cambia el orden ni las categorías.
  El escape de `LIKE` vive en `ComparacionSinAcentos::patronQueContiene`, que
  comparte con el buscador de productos del back-office: un `%` suelto no puede
  traer el catálogo entero.
- **La descripción y los cuatro enlaces del catálogo los administra el
  back-office**, no SAP: `descripcion`, `imagen_url`, `ficha_tecnica_url`,
  `hoja_seguridad_url` y `registro_sanitario_url`, desde `/admin/productos`. La
  ingesta **no nombra esas columnas en ningún `update`**, y el controlador no
  las lee del cuerpo ni para descartarlas: si llegan en un envío, no hay camino
  por el que puedan pisar lo que cargó el área.
  Cada cambio queda en `backoffice.cambios_de_catalogo` (append-only), con el
  valor anterior leído de la base y no del formulario. La regla de una URL
  válida vive en `Maestros\Domain\Productos\Enlace` —https, ruta codificada,
  extensión según sea imagen o documento— y el formulario la reusa.
  **Ocultar un producto también es del back-office**
  (`docs/superpowers/specs/2026-12-15-ocultar-productos-design.md`): el área
  decide que no se vea en la App aunque SAP lo tenga activo. Queda en
  `oculto_el`, que la ingesta tampoco nombra, así que ni un reemplazo ni una
  baja seguida de un alta lo vuelven a mostrar. Se oculta de a un producto,
  desde su ficha, con un botón aparte del formulario de enlaces, y la App no lo
  distingue de uno que no existe: el contrato no cambia. Ocultar no publica
  nada, y el aviso que ya salió queda en la bandeja. **Volver a mostrar anuncia
  el producto si nunca se anunció**, con la hora de ese momento, porque es la
  primera vez que la App lo ve.
- **Las propiedades del socio tampoco son réplica de SAP.** Las manda
  Appgronomy a ms-comercial, y llegan acá por el bus como
  `comercial.propiedad.actualizada` (ver «Los eventos de dominio»). La
  estructura vive en `database/sql/maestros-propiedades.sql`, que las
  migraciones ejecutan; SQLite recibe una copia sin los CHECK. El `id` **nunca
  se reusa ni se cambia**: viaja a ms-comercial en `POST /solicitudes-visita`
  y lo guardan los reportes de campo. El `nombre` es **el mismo texto** que
  `ReporteCampo.propiedad`. **`estado` decide qué se ve**
  (`activo`/`inactivo`). La columna vieja `activa` se borró el 05/11/2026:
  había quedado sin leer ni escribir, y decía 1 en propiedades inactivas. Para
  la App existe solo la activa, y
  `cantidadPropiedades` cuenta con esa misma definición. **Una foto vieja no
  pisa una nueva**: `vigente_desde` es el `ocurridoEn` del evento, con
  microsegundos; nula en las que nunca llegaron por un evento (la semilla), que
  cualquier foto pisa. ms-comercial valida `propiedadAjena` consultando
  `GET /socios/{cardCode}/propiedades` con el token de la persona, no leyendo
  esta tabla. Sin clave foránea a `socios`: una propiedad de un socio que no
  está se guarda igual. **La carga inicial (05/11/2026) vino directo de la base
  de Appgronomy**, por el mismo `ReplicaDePropiedades` que usan los eventos y
  con la hora de la carga como vigencia, así que cualquier cambio posterior
  de ms-comercial la pisa y no hace falta que republique. Se cargaron las 281
  localizaciones con socio. Las 522 sin socio no se cargaron, porque nadie las
  vería. El estado vacío se toma como activo, igual que lo publica
  ms-comercial. `maestros:propiedades-sin-evento` lista las que nunca tocó ni un
  evento ni esa carga y, con `--borrar`, las borra. El borrado es físico porque
  no hay un evento que borre una propiedad. Después de la carga no quedó
  ninguna.
  **La tabla tiene que existir en Azure antes que la imagen que la usa**:
  `/mi-cuenta`, `/socios` y también el login cuentan propiedades, así que una
  revisión nueva sin la tabla responde 500 a todos. La migración se corre
  contra Azure desde la imagen local, antes del push; `az containerapp exec`
  no sirve para esto, porque el contenedor viejo no trae la migración nueva.
- **Los eventos de dominio** (`docs/superpowers/specs/2026-10-29-eventos-de-dominio-design.md`).
  ms-maestros publica `maestros.socio.actualizado` en `maestros-eventos` y
  escucha `comercial.propiedad.actualizada` en `sub-ms-maestros`, con el sobre
  y las formas de `contrato/eventos-de-dominio-v1.yaml`: copia idéntica de la de
  ms-comercial, que no se edita acá. El transporte (REST con SAS) es copia del
  de ms-comercial: un arreglo en uno se lleva a mano al otro.
  - **El evento nace en la transacción del socio**: `ReplicarSocio` y
    `DarDeBajaSocio` lo dejan en `maestros.evento_saliente`, y si el outbox
    falla no queda el socio. Sale de lo **guardado**, no del cuerpo.
  - **El `ocurridoEn` es `max(vigencia, sello) + 1 µs`**, nunca la vigencia
    tal cual (`docs/superpowers/specs/2026-12-18-nombre-del-grupo-a-todos-sus-socios-design.md`).
    ms-comercial reemplaza un socio solo con un `ocurridoEn` estrictamente
    mayor y descarta uno igual sin avisar; el sello, el último publicado de
    cada socio, vive en `maestros.sellos_de_publicacion` y se guarda en la
    misma transacción que el evento. Así ningún evento nuestro se descarta,
    tampoco una republicación.
  - **Un cambio de nombre o de segmento de un grupo publica a cada socio del
    grupo** con línea y sin baja, no solo al que lo trajo: el grupo entra
    solo dentro de un socio. También un grupo que llega por primera vez.
  - **Un socio sin línea no se publica** (la semilla y el importador):
    ms-comercial lo mandaría a mensajes muertos. Su baja se guarda igual.
  - **`eventos:consumir`** corre en `ms-maestros-consumidor`, **con una sola
    réplica**: publica hasta 50 pendientes por vuelta y después recibe. Un
    fallo al publicar corta solo la publicación; la vuelta igual recibe. Sin
    la configuración completa no arranca y dice qué variable falta.
  - **Un evento que no se entiende no se completa**: tipo desconocido, sobre
    mal formado o datos que no cumplen los CHECK lanzan `EventoInvalido`, y a
    la quinta entrega van a mensajes muertos, donde lo ve la alerta. Un
    `eventoId` ya registrado en `maestros.evento_procesado` sale como
    duplicado.
  - **`eventos:publicar-socios`** encola todos los socios con línea y sin
    baja, en la puesta en marcha y después de que ms-comercial borre los
    suyos (paso 3 del 12.3 de su guía). Se puede volver a correr para
    republicar: el sello hace que comercial no descarte la segunda vuelta.
    Va **una transacción por socio**, así no deja bloqueados a los ya
    publicados mientras corre; desde la consola del Container App tarda
    segundos, y desde la imagen local, con la base lejos, varios minutos.
  - **`maestros.sellos_de_publicacion` tiene que existir en Azure antes que
    la imagen que la usa**: la ingesta de socios la lee en cada envío, así
    que una revisión nueva sin la tabla responde 500 a cada socio.
- **Las notificaciones push salen de ms-maestros, por Firebase**
  (`docs/superpowers/specs/2026-11-10-notificaciones-push-design.md`).
  - **Todo push nace de un aviso de la bandeja de ms-comercial**, que llega como
    `comercial.aviso.creado`: el texto es el de la bandeja. El catálogo también
    pasa por ahí. La ingesta de productos publica `maestros.producto.nuevo`;
    ms-comercial crea el aviso para todos y lo anuncia de vuelta (NP10).
  - **Los destinatarios se calculan desde los teléfonos** (NP7): sesiones
    abiertas con token, de personas cuyo contexto ve el socio del aviso —o que
    entran a la App, si es de catálogo— y con la categoría prendida en su copia
    de `comercial.preferencias.actualizadas`. El alcance queda en un solo lugar
    y coincide con la bandeja.
  - **Un aviso viejo no se manda** (NP13): leído hace más de 24 horas, o con
    `fechaDelDocumento` anterior a ayer **en hora de Bolivia**. Se mira al
    recibirlo y otra vez al mandarlo.
  - **El token push nunca se escribe**: ni en un log ni en el trabajo encolado,
    que lleva el id de la sesión y toma el token del momento. `TokenPush` no
    tiene `__toString` a propósito.
  - **Un teléfono es de una sola sesión** (NP4): quien entra en él le quita el
    dispositivo a toda otra sesión abierta con esa instalación, también de otra
    persona. El logout borra el token.
  - **Los pushes van en la cola `push`**, y el `worker` corre
    `queue:work --queue=default,push`: el código por WhatsApp va primero. Solo
    el `worker` lleva `PUSH_DRIVER` (`log` o `firebase`), `FIREBASE_PROYECTO` y
    `FIREBASE_CUENTA_DE_SERVICIO` (el JSON entero, como secreto).
  - **`anunciado_el` marca el producto ya anunciado.** La migración marcó una
    vez todo lo que existía; la marca nunca va en `maestros-productos.sql`,
    que se vuelve a correr entero y marcaría productos todavía no vistos.
  - **Las suscripciones filtran por tipo, nombrando cada uno**, nunca con un
    comodín: un tipo nuevo del otro lado iría a mensajes muertos.
    `sub-ms-comercial` deja pasar
    `tipo LIKE 'maestros.socio.%' OR tipo = 'maestros.producto.nuevo'`, y
    `sub-ms-maestros`,
    `tipo LIKE 'comercial.propiedad.%' OR tipo = 'comercial.aviso.creado' OR tipo = 'comercial.preferencias.actualizadas'`.
  - **El token entra por el login y se cambia sin cerrar sesión** (NP18):
    `PUT /v1/dispositivos/{instalacionId}/token` busca la sesión entre las
    abiertas de la persona del token de acceso, nunca de otra, y le quita ese
    mismo token a cualquier otra sesión abierta, igual que el login. Sin
    sesión abierta con esa instalación responde 404 `DISPOSITIVO_NO_ENCONTRADO`
    y la App vuelve a entrar. La operación está en la copia del contrato pero
    todavía no en el visor (ver «Pendientes conocidos»).
- **Cada sección del back-office exige su `Permiso`** (`accesos`, `catalogo`)
  con `backoffice.permiso:<valor>`. Hoy los autenticadores de desarrollo y
  contraseña dan todos; cuando entre Entra, cada permiso tiene que salir de un
  rol. Una sesión sin la clave `permisos` se trata como vencida, nunca como
  «todos». **Consecuencia aceptada a propósito (29/09/2026):** el área
  comercial/técnica que carga los enlaces entra con contraseña, así que también
  puede habilitar y deshabilitar el acceso de socios desde Contactos. Se
  aceptó porque son pocas personas y conocidas; si hay que separarlo antes de
  Entra, se agrega el permiso a cada línea de `BACKOFFICE_OPERADORES`.
- **Un solo control de autorización: el alcance.** Fuera de alcance → 403
  `ACCESO_DENEGADO`, nunca 404 ni lista vacía, y **el alcance se verifica antes
  que la existencia**. Toda petición que recibe un `CodigoDeSocio` declara
  `ConAlcanceDeSocio` (lo verifica `AlcanceTest`).
- **Códigos HTTP:** salen de `MapaDeErroresHttp`. 401/403/429 van por código en
  la tabla de excepciones; un `FAILURE` que no está en la tabla es un error
  nuestro y responde 500, no 403.
- **Desafío de ingreso:** 4 dígitos, 5 minutos, 5 intentos, un solo uso. Todo
  fallo de resolución responde el mismo `CODIGO_INVALIDO` — un desafío
  inexistente, uno vencido, uno ya usado y uno emitido para un número que no es
  de nadie son indistinguibles a propósito.
- **`POST /auth/otp` responde lo mismo y en el mismo tiempo** exista o no el
  número. Por eso el envío se encola: resolver la persona y hablar con WhatsApp
  son las dos cosas caras y las dos pasan dentro del trabajo encolado.
  **`QUEUE_CONNECTION` no puede ser `sync` en producción**, o la fuga vuelve.
- **Una réplica nunca retrocede:** antes de escribir, comparar `vigenteDesde`
  contra lo guardado con `debeReemplazarA()`.
- **En Azure la réplica se escribe por la ingesta**, no con el importador:
  `POST /ingesta/v1/socios` y `PUT`/`DELETE /ingesta/v1/socios/{cardCode}`, y
  lo mismo para el catálogo con `POST /ingesta/v1/productos` y
  `PUT`/`DELETE /ingesta/v1/productos/{itemCode}`,
  contra `contrato/ingesta-api-v1.yaml` (copia enmendada, en OpenAPI 3.1 para
  validar los nulos; el archivo oficial lo tiene el equipo del Sincronizador).
  `maestros:importar` queda para local y para los tests.
  - **La seguridad corta en orden:** `X-Gateway-Secret` (403, y falla cerrado
    con `GATEWAY_SECRETO` vacío) → token de Entra con `iss` v2, audiencia y el
    rol `Ingesta.Maestros.Escribir` (401, con el motivo en el log; 503 si no hay
    claves) → `Idempotency-Key` (400). La idempotencia es por la terna clave,
    método y ruta, porque el Sincronizador reintenta un `POST` que dio 409 como
    `PUT` con la misma clave; las 5xx no se guardan.
  - **El contacto de SAP es la fila `p-{CntctCode}` de la réplica**, no una
    persona: la persona es su número (ver abajo). La ingesta **nunca escribe
    nada de habilitación**.
  - **`lineaDeCredito` es obligatoria y se guarda como el texto que llegó**,
    no como DECIMAL. Sale de `OCRD.CreditLine` y está en dólares; un socio
    sin línea manda `"0.00"`. ms-maestros no hace cuentas con ella: solo se
    la pasa a ms-comercial en `maestros.socio.actualizado`. Además pdo_sqlsrv
    devuelve un decimal menor que 1 sin el cero adelante (`.00`), y
    ms-comercial lo rechaza. El patrón vive en `LineaDeCredito::PATRON`, y
    `ContratoDeIngestaTest` exige que el contrato repita el mismo. Los socios
    de la semilla y del importador no la tienen.
  - **Visible** es la palabra de la que cuelga todo: socio activo y sin baja;
    contacto activo, sin baja y de un socio visible. Lo no visible no se
    alcanza (403), no tiene contexto, no puede ingresar y no puede renovar la
    sesión, así que una baja en SAP corta todo en lo que dura el token. La
    definición en SQL vive en `Maestros\Infrastructure\Persistence\Visibilidad`.
  - **Un socio sin grupo no aparece en la App para nadie** (D12): no suma
    socios ni bloquea.
  - **La baja es lógica** y fija la vigencia en su momento, así un envío leído en
    SAP antes de la baja no resucita al socio.
  - Las peticiones de la ingesta son `EscrituraDeMaquina`: no hay persona y no
    hay alcance. `AlcanceTest` exige que solo las de `Maestros\Application\Ingesta`
    lleven el marcador.
  - **Las migraciones que cambian la réplica, el catálogo o la configuración
    de la App van antes del push**,
    igual que las de propiedades: la consulta de la App lee las columnas nuevas,
    así que una revisión nueva sin ellas responde 500.
  - **La carga inicial del catálogo se hizo el 05/11/2026.**
    - Fueron los 231 artículos de `AGRO_P6` (226 activos), por el mismo
      controlador de la ingesta pero sin HTTP, desde la imagen con `.env.azure`
      y con `eventoId` 0.
    - Los 90 productos de la web encontraron su artículo y conservaron su
      descripción y sus enlaces.
    - Un artículo nuevo llega por el Sincronizador; la carga no se repite.
    - `maestros:productos-sin-sap` lista los productos que nunca llegaron de SAP
      y, con `--dar-de-baja`, los da de baja. Después de la carga no quedó
      ninguno. Se corre desde la consola del Container App, y a mano a
      propósito: ms-maestros no puede saber cuándo terminó una carga.
- **La persona es el número** (`docs/superpowers/specs/2026-10-13-persona-por-numero-design.md`).
  Se habilita un celular, y todos los contactos visibles de SAP con ese número
  son la misma persona. Su id es `n-` y el E.164 sin el `+`
  (`IdDePersona::deCelular`): ese es el usuario de Keycloak, el
  `preferred_username`, la credencial, las sesiones y la bitácora.
  - **Ve exactamente los socios donde su número es contacto**; el grupo no
    suma socios. El acceso sigue a SAP: si lo cargan en otro socio, lo ve.
  - **Entra solo si esos socios son de un mismo grupo económico**, sin contar
    los socios sin grupo. Dos grupos o solo socios sin grupo no entran, y el
    back-office lo marca. La regla vive en una sola clase,
    `Maestros\Domain\Contactos\AlcanceDeNumero`, que consultan el contexto, el
    alcance, la habilitación, el back-office y la conciliación.
  - **La App muestra el nombre del grupo** como nombre de la persona
    (`/mi-cuenta`).
  - **Habilitado es tener credencial**: usuario activo en Keycloak más la
    contraseña en la bóveda. `habilitada_el` ya no la lee nadie.
  - **Todo número que no entra es indistinguible** al ingresar: no habilitado,
    en dos grupos, de nadie. Responde `CODIGO_INVALIDO` y no recibe código.
- **Un `Result` fallido confirma la transacción; solo la excepción deshace.**
  Un fallo es una salida deliberada del caso de uso y lo que escribió antes es
  parte de la decisión: el contador de intentos del desafío se persiste justo
  antes de devolver `CODIGO_INVALIDO`, y si el fallo deshiciera, el límite de
  cinco intentos no existiría.
- **Un token vale solo si viene de nuestro realm y es para nuestro cliente.**
  `JWT::decode` comprueba firma y expiración, no de dónde viene ni para quién
  es, así que `VerificadorJwks` valida además `iss` y la audiencia.
- **La audiencia se cumple con `aud` o con `azp`, y alcanza con una.** No se
  puede preferir `aud` cuando está: Keycloak le pone `aud: account` a todo
  usuario con los roles por defecto del realm, o sea a **toda persona que crea
  `identidad:habilitar`**, y eso no tiene nada que ver con nosotros. Exigir
  entonces que `aud` nos nombre rechazaba a todas ellas — entraban, recibían su
  token, y después cada pedido daba 401. El único usuario que
  funcionaba era el del realm importado, que no tiene roles por defecto y por
  eso no trae `aud`; por ahí se escondió el agujero durante toda la fase 1.
  **Cualquier prueba sobre tokens tiene que usar una persona creada por el
  Admin API**, no la del realm, porque son formas de token distintas.
- **La sesión dura 7 días sin uso y 30 como máximo, y eso lo decide Keycloak**
  (`docs/superpowers/specs/2026-12-17-plazos-de-sesion-y-reuso-design.md`).
  El refresh token de la App es el de Keycloak, así que los plazos son
  `ssoSessionIdleTimeout` y `ssoSessionMaxLifespan` del realm, y el máximo es
  igual a `SESION_DIAS`: si cambia uno, cambia el otro (`RealmDeKeycloakTest`).
  **El JSON del realm no cambia un realm que ya existe** (`--import-realm`
  saltea uno que está): en Azure se cambian con `kcadm.sh` desde la consola del
  Container App de Keycloak.
  **Un refresh token usado o descartado que vuelve más de 2 minutos después
  cierra la sesión** y la revoca en Keycloak; dentro de esos 2 minutos es un
  reintento y renueva. **Toda renovación rechazada deja una línea en el log**
  de `ms-maestros` con el motivo, la persona y la sesión: `Renovación
  rechazada`, `Keycloak rechazó la renovación` (con lo que contestó) o `Sesión
  cerrada por reuso del refresh token`. Si a alguien le pidió el código y no
  hay ninguna, el token no llegó: la App no lo presentó, o el pedido se cortó
  antes (el APIM, o un cuerpo sin `refreshToken`, que es 400). Cada token de la sesión queda en
  `identidad.tokens_de_renovacion`, solo el hash. **Esa tabla tiene que existir
  en Azure antes que la imagen que la usa**, igual que la réplica: la
  renovación la lee en cada pedido, y sin ella cada `/auth/refresh` responde 500
  y todos quedan afuera a los 5 minutos. `revokeRefreshToken` tiene que quedar
  **apagado**: el reintento le presenta a Keycloak un token ya usado, y
  prendido, la persona vuelve a pedir el código.
- **«Quién emite» y «dónde está» son dos valores distintos.** `KEYCLOAK_ISSUER`
  es la identidad que viaja como `iss` dentro de cada token; `KEYCLOAK_BASE_URL`
  es la dirección de red por la que se llama a Keycloak. En local coinciden y el
  issuer cae por defecto en la base. En Azure no: el `iss` es
  `https://identidad.agropartners.com.bo` —un nombre propio que no resuelve a
  ningún lado y por eso no necesita DNS ni certificado— y las llamadas van al
  FQDN interno del entorno. **Cambiar el issuer invalida todo token emitido**,
  así que se elige una vez; la dirección, en cambio, puede cambiar sin
  consecuencias. Del lado de Keycloak esto exige
  `KC_HOSTNAME_BACKCHANNEL_DYNAMIC=true`, que a su vez **exige que `KC_HOSTNAME`
  sea una URL con esquema**, no un hostname pelado.
- **Deshabilitar no borra: pone `enabled = false`.** Por eso el puerto pregunta
  `estaActivo()` y no «existe»: buscar al usuario por username lo encuentra
  igual después de darlo de baja. Los dobles de prueba tienen que modelar eso
  — uno que hiciera `unset()` afirma que el usuario desapareció y tapa el
  agujero.
- **`identidad:conciliar` mira las dos direcciones**: credenciales de la
  bóveda cuyo usuario no está activo en Keycloak, y usuarios activos sin
  credencial guardada. Esa segunda es la que detecta una revocación a medias.
  Además avisa las credenciales con id por contacto (anteriores al cambio) e
  informa, sin contarlo, los números habilitados que hoy no entran.
- **La búsqueda del back-office ignora mayúsculas y acentos.** La colación por
  defecto de Azure SQL (`SQL_Latin1_General_CP1_CI_AS`) distingue acentos, así
  que sin pedir `Latin1_General_CI_AI` en la comparación un operador que teclea
  «Chavez» no encuentra a «Chávez». Lo resuelve el trait
  `App\Persistence\ComparacionSinAcentos`. **En SQLite no hay equivalente**, así
  que la batería solo puede afirmar qué SQL se genera; el comportamiento se
  comprueba contra SQL Server.
- **Quién entra al back-office lo decide `AutenticadorDeOperador`, y hay tres
  implementaciones.** `AutenticadorDeDesarrollo` **no pide contraseña**: le
  devuelve a cualquiera el operador del `.env`, y siempre el mismo, así que
  todos los asientos de bitácora quedan firmados por la misma persona. Sirve
  para trabajar en local y nada más — por eso muere en el constructor con
  `APP_ENV=production`. Lo que corre en el piloto es
  `AutenticadorDeContrasena`, con una contraseña por persona, para que la
  bitácora pueda decir quién hizo cada cosa. `AutenticadorEntra` es el destino
  y todavía no existe.
- **El ingreso con contraseña pasa por el mismo recorrido que tendrá Entra.**
  El formulario no abre la sesión: verifica la contraseña, emite un código de un
  solo uso y redirige a `/admin/callback`, que es donde ya estaban el control de
  `state` y la regeneración de sesión. Así la contraseña no viaja en ninguna URL
  y el día que entre Entra se borran el controlador, sus dos rutas y su vista
  sin tocar nada más. El código vive 60 segundos, se guarda hasheado en el caché
  (es una credencial: en claro, cualquiera que liste llaves entra) y se gasta al
  canjearse.
- **Correo desconocido y contraseña equivocada responden lo mismo**, igual que
  el desafío de ingreso, y también tardan lo mismo: cuando el correo no es de
  nadie se compara contra un hash de descarte, porque rechazar sin hashear es
  notablemente más rápido y eso delata qué correos son de operadores.
- **El freno de intentos cuenta por correo y por IP, no solo por IP.** Los dos
  operadores salen por la misma oficina; contar solo la IP dejaría que uno
  bloquee al otro equivocándose cinco veces.
- **La IP de la persona sale de `IpRealDetrasDelIngress`, no de `X-Forwarded-For`
  a secas.** De `$pedido->ip()` cuelgan tres cosas: el filtro de rangos del
  back-office, el freno de intentos del ingreso, y la dirección que la bitácora
  guarda **para siempre** —y que es append-only, así que un dato malo no se
  corrige nunca—. Detrás del ingress de Container Apps las tres verían la
  dirección de Azure. La cabecera se recorta a su **última** entrada, que es la
  que agrega el ingress; Symfony resuelve la cadena tomando la primera, que acá
  es justo la parte que el cliente escribe. Va con interruptor
  (`DETRAS_DE_PROXY`) y **apagado por defecto**: encenderlo sin un proxy delante
  convierte la lista de rangos en decoración, porque entonces la cabecera la
  controla quien conecta. El mismo interruptor enciende
  `EsquemaRealDetrasDelIngress`: el ingress atiende HTTPS y le pasa HTTP plano,
  y sin eso cada formulario y cada redirección apuntan a `http://`. El ingress
  redirige a HTTPS y en esa redirección **el POST llega como GET**, así que el
  ingreso al back-office no funciona.
- **No borrar `DomainEvent` ni `Entity::addDomainEvent()`**: son el core
  portado desde Java, están probados, y la fase 2 los usa.

## Pruebas

- Pest. `tests/Unit` para dominio puro, `tests/Feature` contra SQLite en
  memoria, `tests/Architecture` para las reglas de arriba, `tests/Integration`
  aparte porque necesita Keycloak.
- **Los dobles compartidos viven en `tests/Dobles/`**, nunca declarados dentro
  de un archivo de prueba: si dos archivos comparten un doble declarado en uno
  de ellos, la suite completa pasa por orden de carga y correr el archivo
  suelto es un fatal error.
- Cada archivo de prueba tiene que poder correr solo:
  `vendor/bin/pest tests/Feature/Identidad/RenovarYCerrarTest.php`.
- Primero el test que falla, y verificarlo en rojo antes de escribir el código.
  Un test nuevo que pasa de entrada no está probando lo que se cree.
- **El contrato manda.** `contrato/agropartners-api-v1.yaml` es una copia del
  contrato OpenAPI contra el que se construye la App, y no se edita acá: se
  regenera en el visor y se reemplaza el archivo. `tests/Feature/ContratoTest.php`
  exige que toda operación que el contrato asigna a `maestros` exista o figure
  en `PENDIENTES`, y que la app no exponga en `v1` nada que el contrato no
  tenga. Al implementar una pendiente, el test falla hasta sacarla de la lista.

## Probar a mano

La colección de Postman está en `docs/ms-maestros.postman_collection.json` y se
autoencadena: el OTP guarda `otpId`, el login guarda `token` y
`refreshToken`. Lo único que se escribe a mano es el `codigo`.

**Hace falta un worker corriendo.** Con la cola en `database`, `POST /auth/otp`
responde 200 pero no manda nada hasta que alguien levante el trabajo. Si el
código no aparece en el log, falta `queue:work` — no es un bug.

Local, sin Docker (alcanza para todo `/auth/otp`, los comandos y el envelope):

```sh
php artisan migrate
php artisan maestros:importar database/semillas/maestros-ejemplo.json
php artisan serve --port=8099      # una terminal
php artisan queue:work             # otra terminal
tail -f storage/logs/laravel.log   # de aca sale el codigo
```

Para el login hace falta Keycloak, porque la credencial la emite el proveedor.
`KEYCLOAK_CLIENT_SECRET` tiene que estar en `.env` (el realm importado usa
`secreto-de-desarrollo`), y la persona necesita su credencial sincronizada:

```sh
docker compose up -d keycloak
php artisan identidad:habilitar 70741828
```

El realm de `docker/keycloak/` ya trae el usuario `n-59170741828`, que es el
número del contacto de la semilla (`p-8f2b1c40`, celular `70741828`).

La verificación de que `POST /auth/otp` no filtra por tiempo **no la hace
ningún test**: hay que pedir el desafío para un número registrado y para uno
desconocido y comparar los tiempos, que tienen que ser indistinguibles.

### La ingesta, sin Azure

`tests/Manual/probar-ingesta.php` le pega a `/ingesta` por el pipeline real
—secreto, token, idempotencia, controlador, base— con Entra simulado por el
mismo doble de los tests, e imprime la respuesta y lo que el controlador dejó
en el log (`aplicado`, `ignorado-por-viejo`, el motivo de un token rechazado).
El uso está en su encabezado; los cuerpos de ejemplo, en `tests/Manual/ingesta/`.

Escribe de verdad, así que va contra una **base de descarte**: `DB_DATABASE`
apuntando a otro `.sqlite`, con la **ruta absoluta** (`artisan serve` corre
desde `public/` y una relativa abre otra base). Contra Azure SQL se niega a
correr. Para SQL Server, dentro de la imagen y montando `tests/`, que
`.dockerignore` excluye:

```sh
docker compose run --rm --no-deps -T -v ./tests:/app/tests app php tests/Manual/probar-ingesta.php POST tests/Manual/ingesta/socio-nuevo.json
```

En Git Bash de Windows, con `MSYS_NO_PATHCONV=1` delante: si no, convierte el
`/app/tests` del volumen en una ruta de Windows y PHP no encuentra el archivo.
PowerShell no lo necesita. Sin `sqlserver` levantado solo responden los casos
que cortan antes de la base (secreto, token, clave).

**Después de un `DELETE`, reenviar el mismo cuerpo responde 201 y no hace
nada**: la baja fija la vigencia en su momento, y el cuerpo es más viejo. Para
recrear el socio, `--vigencia=` con la hora actual o posterior.

`probar-ingesta.php` solo cubre socios: sus rutas están fijas en el código. Los
productos se prueban con Postman, `16f`–`16j`, que necesitan `gatewaySecret` y
`tokenEntra` cargados. **Escriben de verdad en la base a la que apunte
`baseUrl`**, así que el cuerpo va `activo: false` y con una categoría que ya
existe: un producto de prueba no asoma en el catálogo de la App ni deja una
categoría nueva. `16j` lo da de baja al final.

### WhatsApp

El código sale por la plantilla `desafio_ingreso`, en español (`es`). Tiene
que ser de categoría **Autenticación**: Meta la exige para un código de
ingreso, y el texto lo pone Meta. Lleva la recomendación de seguridad, el
vencimiento en 5 minutos, el botón «Copiar código» y **5 minutos de validez
del mensaje**: si WhatsApp no lo entrega en ese plazo, que no lo entregue, el
código ya venció. Una plantilla de autenticación lleva el código dos veces, en
el cuerpo y en el botón, y `EnviadorCloudApi` manda los dos. Con otro nombre
o idioma, `WHATSAPP_PLANTILLA` y `WHATSAPP_IDIOMA`.

`tests/Manual/probar-whatsapp.php` manda un código de prueba a un número
cualquiera, sin pasar por el ingreso, e imprime lo que respondió Meta. Lee
`WHATSAPP_PHONE_NUMBER_ID` y `WHATSAPP_TOKEN` del `.env` y no mira
`WHATSAPP_DRIVER`, que en local se queda en `log`: en `cloud_api`, cada
`/auth/otp` mandaría un WhatsApp de verdad. En Windows, con el bundle de Git
(ver «El bus de eventos»):

```sh
php -d curl.cainfo=<bundle> -d openssl.cafile=<bundle> tests/Manual/probar-whatsapp.php 70741828
```

**Que Meta acepte no es que llegue**: un número sin WhatsApp también responde
200, y el fallo viene después por el webhook de estados, que no escuchamos.
La prueba es que el mensaje aparezca en el teléfono.

En Azure las variables van en el Container App **`worker`**, que es el que
corre `EnviarDesafioJob`, no en `ms-maestros`: `WHATSAPP_DRIVER=cloud_api`,
`WHATSAPP_PHONE_NUMBER_ID` y `WHATSAPP_TOKEN` como secreto. Si
`WHATSAPP_BASE_URL` está puesta, tiene que ser una versión vigente de la API
(hoy `v26.0`; la `v21.0` deja de andar el 21/01/2027). El token tiene que ser
de un **usuario de sistema**: el temporal del panel de desarrolladores vence a
las 24 horas y el envío deja de andar sin avisar. Un rechazo queda en el log
del `worker` como `WhatsApp rechazó el envío`, con el código y el mensaje de
error de Meta; una plantilla que no existe en ese idioma es el `132001`.

### El push

Con `PUSH_DRIVER=log` (el de local), cada push que saldría queda en el log del
`worker` como `Push que se mandaría`, sin el token: alcanza para probar el bus,
los destinatarios y la cola sin Firebase.

`tests/Manual/probar-push.php` manda un push de prueba a un token, sin pasar
por el bus, e imprime lo que respondió Firebase. Lee `FIREBASE_PROYECTO` y
`FIREBASE_CUENTA_DE_SERVICIO` del `.env` y no mira `PUSH_DRIVER`. El token se
pasa como argumento y no se imprime. En Windows, con el bundle de Git (ver «El
bus de eventos»):

```sh
php -d curl.cainfo=<bundle> -d openssl.cafile=<bundle> tests/Manual/probar-push.php <token de Firebase>
```

**Que Firebase acepte no es que llegue**: la prueba es que la notificación
aparezca en el teléfono. En iOS hace falta además la clave `.p8` de Apple
cargada en el proyecto de Firebase. Un rechazo queda en el log del `worker`
como `Firebase rechazó el push`, con el estado, el código de Firebase
(`UNREGISTERED`, `SENDER_ID_MISMATCH`…) y el mensaje.

### El bus de eventos, contra Azure

No hay bus local: el consumidor se prueba con dobles, y el transporte contra
el topic de pruebas del namespace real `sb-agropartners-int-eus2`, con sus
claves `pruebas-escucha` y `pruebas-envio` leídas sin eco para que no queden
en el historial. **El topic se llama `prueba-ms-comercial`, en singular**,
aunque el 13.5 de la guía de ms-comercial diga `pruebas-`: el recurso se creó
así. Con el nombre equivocado Azure no responde 404 sino
`401 InvalidSignature`, y parece que las claves están mal.

```sh
read -rsp 'Clave de escucha: ' SERVICEBUS_SAS_CLAVE; echo; read -rsp 'Clave de envío: ' SERVICEBUS_SAS_ENVIO_CLAVE; echo; export SERVICEBUS_SAS_CLAVE SERVICEBUS_SAS_ENVIO_CLAVE
SERVICEBUS_NAMESPACE=sb-agropartners-int-eus2 SERVICEBUS_SAS_NOMBRE=pruebas-escucha SERVICEBUS_SAS_ENVIO_NOMBRE=pruebas-envio php -d curl.cainfo=<bundle> -d openssl.cafile=<bundle> vendor/bin/pest -c phpunit.integration.xml tests/Integration/ServiceBusTest.php
```

**El PHP de Windows no trae certificados raíz**, y sin ellos falla con
`cURL error 60`. No hace falta tocar `php.ini`: `<bundle>` es el de Git,
`<instalación de Git>/mingw64/etc/ssl/certs/ca-bundle.crt`, pasado solo para
esa corrida. En la imagen no pasa, porque es Linux y los trae.

Tiene que pasar **sin pruebas saltadas**: una saltada es una variable que
faltó. **Nunca** con `comercial-eventos` ni `sub-ms-maestros`: la prueba vacía
la suscripción antes de empezar y se comería propiedades sin aplicarlas. Y una
clave se escribe solo en un aviso que no la muestre: si se pega en uno común,
queda en la pantalla y hay que regenerarla.

### Entrar al back-office con contraseña

En local no hace falta: con `BACKOFFICE_AUTENTICADOR=desarrollo`, abrir
`/admin/entrar` ya deja adentro. Para probar el ingreso de verdad —el que va al
piloto— hay que generar una línea por persona y pegarlas todas en una sola
variable:

```sh
php artisan backoffice:hash ana@agropartners.com.bo "Ana Suárez"
```

Pide la contraseña sin mostrarla (mínimo 12 caracteres) e imprime
`correo|hash|Nombre`. Varias personas van separadas por `;` en
`BACKOFFICE_OPERADORES`, y hay que poner `BACKOFFICE_AUTENTICADOR=contrasena`.
El valor va **entre comillas** en el `.env`, porque el nombre lleva espacios y
sin comillas dotenv corta la línea con un error de parseo que impide arrancar
del todo. El `$` del hash no molesta: no se interpola.

`/admin/formulario` y `/admin/verificar` **existen siempre pero responden 404**
con cualquier otro autenticador puesto. Se registran incondicionalmente a
propósito: si dependieran de la configuración, `route:cache` congelaría la que
estaba cuando se cacheó.

Sin `BACKOFFICE_OPERADORES` el autenticador **no arranca** (`BACKOFFICE_SIN_OPERADORES`),
y una entrada mal formada tampoco (`BACKOFFICE_OPERADOR_MAL_FORMADO`). Los dos
son a propósito: saltear en silencio a quien quedó mal escrito se descubre
recién cuando esa persona no puede trabajar.

### El stack completo, contra SQL Server

`docker compose up -d` levanta SQL Server, Keycloak, el `app` en `:8000` y el
`worker`. El orden lo resuelve solo: `sqlserver-init` crea la base que
`DB_DATABASE` nombra y recién entonces arrancan los otros dos.

```sh
docker compose up -d
docker compose exec app php artisan migrate --force
docker compose exec app php artisan maestros:importar database/semillas/maestros-ejemplo.json
docker compose exec app php artisan identidad:habilitar 70741828
```

El código del desafío sale del log del worker, no del app:

```sh
docker compose logs -f worker
```

**Después de tocar código hay que reconstruir.** `docker compose up -d` reusa
la imagen que ya existe: sin `--build` el contenedor sigue corriendo el código
viejo y las pruebas manuales dan resultados que no corresponden a lo que hay
en el árbol.

```sh
docker compose up -d --build app worker
```

### Apuntar la app a una base en Azure SQL

`compose.azure.yaml` sobreescribe la base de `app` y `worker` dejando Keycloak
local. Los valores salen de un `.env.azure` propio, que git ignora:

```sh
set -a; . .env.azure; set +a
export AZ_DB_HOST=$DB_HOST AZ_DB_DATABASE=$DB_DATABASE \
       AZ_DB_USERNAME=$DB_USERNAME AZ_DB_PASSWORD=$DB_PASSWORD
docker compose -f compose.yaml -f compose.azure.yaml up -d app worker
```

Baja `APP_ENV` a `local` a propósito: con `production`, `AutenticadorDeDesarrollo`
se niega a existir y `RestringirPorIp` exige rangos configurados. Los dos
resguardos están bien; esto no es producción. Para volver al SQL Server local
basta `docker compose up -d app worker` sin el segundo archivo.

**El driver `sqlsrv` solo está en la imagen**, no en el PHP del host, así que
todo lo que toque SQL Server se corre con `docker compose exec app …`. Por lo
mismo `composer test` nunca puede ejercitar ese motor.

**Ojo al probar acentos con curl desde Git Bash en Windows:** los argumentos no
ASCII se convierten al codepage del sistema antes de llegar al ejecutable, y
`--data-urlencode 'q=Chávez'` termina mandando `q=Ch%e1vez`, que no es UTF-8 y
no encuentra nada. Escribir la URL ya codificada (`q=Ch%C3%A1vez`) sí funciona.
Es la herramienta, no la aplicación.

### Si `mi-cuenta` responde 401 con un token que parece válido

Dos causas, en orden de frecuencia:

1. **El token vive 5 minutos.** `data.expiraEnSegundos` lo dice (300). Un token
   que quedó en Postman un rato ya venció: pedí otro con `/v1/auth/refresh`.
2. **Recrear Keycloak invalida todo token ya emitido y además envenena el
   caché.** `VerificadorJwks` cachea el JWKS 60 minutos, así que tras un
   `down`/`up` del contenedor el caché guarda las claves del realm anterior y
   **ningún token verifica, ni siquiera uno nuevo**, hasta que expire. Después
   de tocar el contenedor de Keycloak, siempre:

```sh
php artisan cache:clear
```

Para confirmar que es esto, comparar el `kid` que publica el realm contra el
que quedó cacheado — si difieren, es el caché:

```sh
curl -s http://localhost:8081/realms/agropartners/protocol/openid-connect/certs
```

### Keycloak contra la base de Azure

`compose.azure.yaml` también levanta el Keycloak de verdad —la imagen propia,
contra su propia base— en lugar del `start-dev` con base embebida. Es el ensayo
de lo que va a Container Apps.

**Cada uno con su archivo y sus credenciales**, porque son usuarios distintos:
el de Keycloak es dueño solo de su base y no necesita ver la réplica de SAP.
Compose lee los dos archivos y no hace falta exportar nada al shell, así que el
comando es idéntico en PowerShell y en bash:

```sh
docker compose --env-file .env.azure --env-file .env.keycloak.azure \
  -f compose.yaml -f compose.azure.yaml up -d app worker keycloak
```

`.env.keycloak.azure` lleva `AZ_KC_HOST`, `AZ_KC_DATABASE`, `AZ_KC_USERNAME`,
`AZ_KC_PASSWORD`, `AZ_KC_ADMIN_PASSWORD` y `AZ_KC_CLIENT_SECRET`. Este último
tiene que ser **idéntico** al `KEYCLOAK_CLIENT_SECRET` de la app: Keycloak lo
mete en el realm al importar y la app lo usa para autenticarse. Si difieren,
`identidad:habilitar` falla con `IDENTIDAD_NO_DISPONIBLE`.

**El `iss` es el mismo en el ensayo y en la nube a propósito.** Si difiriera, un
token emitido acá no serviría allá y estaríamos probando otra cosa.

**Ojo con `volumes: []` en un override de compose: no borra nada.** Una lista
vacía deja intacta la del archivo base, así que `docker/keycloak/` seguiría
montado y taparía con el realm de desarrollo —secreto y contraseña incluidos—
al de producción que viaja dentro de la imagen. Se cancela con `volumes: !reset []`.
### El orden importa: integración antes de habilitar

`composer test:integration` espera que `n-59170741828` tenga en Keycloak la
contraseña `contrasena-de-desarrollo` que trae el realm importado. Pero
`identidad:habilitar` **sobreescribe** esa contraseña con una aleatoria, y
`identidad:deshabilitar` le pone `enabled = false`. Después de correr
cualquiera de los dos, la batería de integración falla hasta reimportar el
realm:

```sh
docker compose down keycloak && docker compose up -d keycloak
```

O sea: integración contra un realm recién levantado, y el recorrido manual
después. Un fallo de `KeycloakTest` casi siempre es esto y no una regresión.

### La imagen de Keycloak para la nube

`docker/keycloak/Dockerfile` construye la imagen de Container Apps. `kc.sh build`
graba adentro el proveedor de SQL Server y la salud; el arranque usa
`--optimized` y no recompila. **No importa el realm de desarrollo a propósito**:
`agropartners-realm.json` trae el secreto del cliente y la contraseña del
usuario de ejemplo.

Se puede probar entera contra SQL Server local antes de tocar Azure:

```sh
docker build -f docker/keycloak/Dockerfile -t keycloak-agro docker/keycloak
docker compose up -d sqlserver
docker exec ms-maestros-sqlserver-1 /opt/mssql-tools18/bin/sqlcmd \
  -S localhost -U sa -P "Agro.Local.2026" -C \
  -Q "IF DB_ID('keycloak') IS NULL CREATE DATABASE keycloak;"
```

Y después el contenedor en la red de compose, con la configuración de la nube.
La comprobación que importa es que el descubrimiento devuelva el `iss` fijo y
las demás URLs apuntando a por donde entró el pedido:

```sh
curl -s localhost:8082/realms/master/.well-known/openid-configuration
```

## Pendientes conocidos

- **Quitar el eco del código del desafío** (`EcoDeCodigoDePrueba`). Es temporal:
  existe para probar sin leer logs, devolviendo el código en `codigoDePrueba`.
  Devolverlo a cualquiera sería saltearse el OTP —quien sepa un número entra
  como esa persona—, así que responde **solo a los números de
  `OTP_ECO_NUMEROS`**, vacía es apagado, y con `APP_ENV=production` y la lista
  no vacía se niega a existir. Ese último resguardo **no aplica en `staging`**:
  lo que protege de verdad es la lista. Está en un commit propio para poder
  revertirlo solo, sin arrastrar el renombre a `otpId`. Los mismos números
  **no tienen límite de desafíos por hora ni reciben WhatsApp**
  (`$celularesDePrueba` de `SolicitarDesafioHandler`): todo el equipo de la
  App prueba con uno solo, el límite no protege un código que ya viaja en la
  respuesta, y el mensaje le llegaría a quien tenga ese número de verdad. Se
  retira junto con el eco.

- **Reglas del contrato que todavía no se cumplen** (la forma de las respuestas
  sí; esto es comportamiento): 3 envíos por hora por número (hoy 5, por
  `DESAFIO_MAX_POR_CELULAR_POR_HORA`), 10 por IP y por hora, el plazo mínimo
  de reenvío (`REENVIO_DEMASIADO_PRONTO`), que un envío nuevo invalide el
  desafío previo, y 10 verificaciones por minuto por IP en el login. Además
  el contrato distingue `DESAFIO_EXPIRADO` e `INTENTOS_AGOTADOS`; se decidió
  (27/10) cumplirlo, y al implementarlo se reescribe la regla de responder
  todo como `CODIGO_INVALIDO`. **Los límites por IP no pueden ir en el APIM**:
  es del plan Consumption, que no tiene `rate-limit-by-key` (y su ventana
  máxima es de 5 minutos). En la app, todo pedido llega con la IP del APIM,
  así que contar por IP ahí exige que el APIM mande la del cliente en una
  cabecera propia y creerla solo con `GATEWAY_SECRETO_EN_V1` prendido.
- Keycloak arranca con `start-dev` en `compose.yaml`, con base embebida que se
  pierde al recrear el contenedor. La imagen de `docker/keycloak/Dockerfile` es
  la que lo reemplaza en la nube; el `compose.yaml` local todavía no la usa.
- **Borrar `vista_en_importacion_el` y `habilitada_el`** en una entrega
  posterior: quedaron en desuso, pero el código que corre en Azure todavía
  puede leerlas al momento de la migración. `propiedad.activa` ya se borró.
- **Borrar `sesiones.refresh_token_hash`** en una entrega posterior: la
  renovación la sigue escribiendo y leyendo solo para que las sesiones abiertas
  antes del cambio, y una vuelta atrás a la revisión anterior, no saquen a
  nadie.
- **La semilla en Azure**: 8 socios de prueba y tres personas con acceso y eco
  del código: `70741828`, `71112233` y `72112233`. No choca con la réplica,
  porque en SAP los `cardCode` y los grupos son números (`10001`, `1003`) y los
  de la semilla son `C-00xxxx` y `GRP-0xx`.
  - **Ya no tiene propiedades.** Sus ids eran reales y la carga inicial les
    devolvió el dueño verdadero.
  - **Los tres números ya no entran por la semilla**: sus contactos de la
    semilla están dados de baja desde noviembre, así que sus socios ya no
    les hacen falta para entrar.
  - **Cada número ve un grupo de socios reales**, por contactos de prueba
    «PRUEBA APP» que SAP no tiene (`p-999{cardCode}`, `p-998…`, `p-997…`).
    Al 16/12/2026, `70741828` ve SOGIMA (11 socios), `71112233` MONASTERIO
    (13) y `72112233` PESO AGROPECUARIA (5). El primer envío de SAP de un
    socio da de baja su contacto de prueba, y el número deja de verlo: así se
    fue `12405`.
  - **`72112233` también está en SAP, a propósito**: es el celular de
    «CONTADOR» (`p-2398`), contacto del socio `12434`, cargado por el equipo
    para probar. No es una persona real, así que la regla de abajo no aplica.
    Hoy no suma nada porque `12434` está inactivo; si SAP lo activa, el
    número lo ve, y es del mismo grupo.

  **Los tres números son inventados.** Mientras estén en `OTP_ECO_NUMEROS`
  no reciben WhatsApp, así que se puede prender con ellos en la lista; quien
  los saque de la lista sin deshabilitarlos le manda el código a quien tenga
  ese número. Si alguno aparece como contacto de un socio real, hay que
  sacarlo de la lista y deshabilitarlo en el momento: ya tiene credencial, y
  con el eco cualquiera que conozca el número entra como esa persona.
- **ms-comercial tiene que enmendar ED3** del contrato de eventos, que dice
  que el `ocurridoEn` es el `vigenteDesde`: con el sello sale un microsegundo
  después, o más. Cuando lo enmienden, se vuelve a copiar el archivo.
- **Preguntar al equipo del Sincronizador** si manda los socios cuando cambia
  `@GRUPOECO_SEGMENT`. Si no, un nombre nuevo de grupo llega recién con el
  primer socio del grupo que SAP mande por otro motivo.
- **Prender `GATEWAY_SECRETO_EN_V1`** cuando el APIM mande `X-Gateway-Secret`
  también en `/v1`. Hasta entonces la App se puede llamar saltándose el APIM.
- **El contrato del repo va adelante del visor (17/11/2026).** Por única vez,
  con la cuenta del visor vencida, los cambios del token push se aplicaron a
  mano en `contrato/agropartners-api-v1.yaml`, tal como los escribe
  `docs/superpowers/handoffs/2026-11-17-contrato-de-la-app-token-push.md`.
  Hay que cargarlos en el visor cuando vuelva a haber cuenta, y pasarle el
  handoff al equipo de la App, que construye contra el visor. Si alguien
  regenera el contrato sin ellos, `ContratoTest` falla por
  `PUT /dispositivos/{instalacionId}/token`: no es un error del test.
  El 24/11 se sumó, con la misma excepción, el filtro `cardCode` de
  `GET /estados-de-cuenta` (de ms-comercial), según
  `docs/superpowers/handoffs/2026-11-24-estado-de-cuenta-filtrado.md`. Ese
  cambio no tiene prueba acá que lo delate si se pierde: lo cubre la de
  ms-comercial. El mismo día entró `buscar` en `GET /productos`
  (`docs/superpowers/handoffs/2026-11-24-buscar-productos.md`); ese sí lo
  cuida `ContratoTest`, que exige `buscar` entre los parámetros de
  `GET /productos`. `ContratoDeRespuestasTest` no alcanza: valida cuerpos, no
  parámetros.
