# ms-maestros — ocultar productos

*Diseño cerrado el 15/12/2026. Los términos (producto, visible, oculto, volver a
mostrar, anunciar, dar de baja, deshabilitar) están en `GLOSSARY.md`.*

## 1. Para qué

Hay productos que hoy se ven en la App y el área no quiere mostrar. La App
muestra todo artículo de SAP activo, sin baja, con código y con categoría, y la
única palanca para sacar uno es SAP: el back-office solo edita la descripción y
los cuatro enlaces. Esto agrega una decisión propia del área: **ocultar** un
producto de la App sin tocar SAP, y **volver a mostrarlo**.

## 2. Objetivos, no objetivos y lo que lo haría un fracaso

**Objetivos**

- Desde la ficha del producto en `/admin/productos`, ocultarlo y volver a
  mostrarlo, de a uno.
- Que un producto oculto no exista para la App, igual que uno inactivo o sin
  categoría.
- Que ningún envío de SAP lo vuelva a mostrar.
- Ocultar a mano, después del despliegue, los productos que hoy se ven y no
  deberían.

**No objetivos**

- Pedir o guardar un motivo al ocultar. Queda para más adelante.
- Ocultar de a varios, por categoría o por socio.
- Que la App muestre un producto oculto como «no disponible».
- Que llegue oculto un artículo nuevo de SAP para que el área lo apruebe.
- Retirar de la bandeja de ms-comercial un aviso de «producto nuevo» ya enviado.

**Lo que lo haría un fracaso aunque funcione**

- Que un envío de SAP —un `POST`, un `PUT`, o un `DELETE` seguido de un `POST`—
  vuelva a mostrar un producto oculto.
- Que la App distinga un producto oculto de uno que no existe, o que el
  contrato tenga que cambiar.
- Que un producto se anuncie dos veces, o que se anuncie uno que ya existía.
- Que un producto que se vuelve visible por primera vez desde el back-office no
  se anuncie nunca, o se anuncie días después con el próximo envío de SAP.

## 3. Cómo se construye: lo que se consideró

**Dónde vive la decisión** (la eligió el área):

- **(a) En el back-office, elegida.** Una marca propia de ms-maestros que la
  ingesta nunca nombra, como la descripción y los enlaces. Se aplica en el
  momento y queda en el registro de cambios del catálogo.
- **(b) En SAP**, con un campo de usuario de `OITM` que mande el Sincronizador.
  Exige al equipo del Sincronizador y enmendar el contrato de ingesta. Además,
  esos campos suelen llegar en blanco y, por la regla «un dato vacío de SAP no
  borra nada», un blanco nunca podría volver a mostrar un producto.

**Dónde se guarda la marca** *(decisión de diseño, no hablada)*:

- **Una columna `oculto_el` en `maestros.producto`, elegida.** Sigue el patrón
  de `dado_de_baja_el` y `anunciado_el`: nula es «no oculto». La consulta de
  visibilidad la filtra sin un join más, y la ficha puede decir desde cuándo.
- **Una tabla aparte de productos ocultos.** Separa mejor lo que es del
  back-office, pero agrega un join a cada consulta del catálogo para guardar
  un solo dato. La separación ya la da la regla de que la ingesta nunca nombra
  las columnas del back-office.
- **Un `BIT oculto`.** Equivalente, pero pierde el «desde cuándo» y rompe con
  cómo se escriben las otras marcas de la tabla.

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| OP1 | **Ocultar es del back-office.** Ningún envío de SAP lee ni escribe `oculto_el`: ni `replicar` ni `darDeBaja` de la ingesta la nombran, y `ProductoIngresado` no la trae. | Es la misma garantía que protege la descripción y los enlaces: si la ingesta no nombra la columna, no hay camino por el que la pise. |
| OP2 | **Oculto es un motivo más para no ser visible.** `VisibilidadDeProductos::consulta()` agrega `whereNull('p.oculto_el')`. De ahí salen el listado, la búsqueda, el detalle, los documentos, `/categorias` y el anuncio, así que todos lo respetan sin tocarlos uno por uno. | Es la única definición de «lo que la App puede ver». Su propio comentario pide cambiarla junto con el anuncio y con `porQueNoSeVe()`. |
| OP3 | **La App no distingue un producto oculto de uno que no existe.** El detalle y los documentos responden 404 `RECURSO_NO_ENCONTRADO`, como hoy un producto inactivo. Una categoría cuyos productos visibles estaban todos ocultos desaparece de `/categorias`, y filtrar por ella devuelve una lista vacía, no un error. **Consecuencia aceptada:** `/categorias` se cachea una hora, así que la categoría puede seguir apareciendo hasta una hora después. | El contrato no cambia y la App no se entera de por qué un producto no está. |
| OP4 | **Se oculta de a un producto y para todos los socios.** Cada artículo de SAP es un producto: para esconder «ALVO» entero se ocultan sus dos presentaciones. | Es lo que pidió el área; por categoría o por socio no hace falta hoy. |
| OP5 | **Se puede ocultar cualquier producto**, aunque hoy no se vea por otro motivo (inactivo, dado de baja, sin categoría, sin código). Volver a mostrarlo lo hace visible solo si nada más se lo impide. | Así un producto inactivo en SAP que se oculta no aparece si SAP lo reactiva. |
| OP6 | **Un artículo nuevo de SAP llega visible**, como hoy. Si nadie lo ocultó, se anuncia en el momento. **Consecuencia aceptada:** un producto que no se quiere mostrar puede anunciarse antes de que alguien llegue a ocultarlo, porque no existe hasta que SAP lo manda. | Ocultar es la excepción («ciertos productos»). Que todo artículo nuevo necesite una aprobación dejaría productos fuera de la App esperando a que alguien se acuerde. |
| OP7 | **Un producto se anuncia una sola vez, la primera vez que es visible, lo haya hecho visible SAP o el back-office.** Volver a mostrar, en la misma transacción, llama a `anunciarSiEsNuevo` y, si devuelve un producto, registra `ProductoNuevo` en el outbox. El `ocurridoEn` del evento y el `anunciado_el` son el momento de volver a mostrarlo, no la vigencia de SAP. Un producto que ya se anunció no se vuelve a anunciar. | Corrige el supuesto de NP11 («la visibilidad solo cambia por la ingesta»), que con esto deja de valer. Sin esto, el producto quedaría visible y sin anunciar, y el próximo envío de SAP lo anunciaría ese día, quizá semanas después. Con la vigencia de SAP como `ocurridoEn`, ms-comercial descartaría el aviso, porque solo anuncia lo de los últimos 7 días. |
| OP8 | **La ingesta tampoco anuncia un producto oculto.** Sale solo de OP2: `anunciarSiEsNuevo` pregunta por la visibilidad, y un producto oculto no es visible. Si después se vuelve a mostrar, OP7 lo anuncia. | — |
| OP9 | **Ocultar no publica eventos.** Un aviso de «producto nuevo» que ya salió queda en la bandeja de ms-comercial; quien lo abra y busque el producto no lo encuentra. | Retirarlo exigiría un evento nuevo en el contrato compartido y cambios en ms-comercial, por un caso raro. |
| OP10 | **Se hace desde la ficha del producto**, con un botón «Ocultar en la App» o «Volver a mostrar» según el estado. Es una acción aparte del formulario de descripción y enlaces: no viaja en ese `POST`. **No se pide motivo.** | Es la acción que el área va a usar pocas veces, sobre un producto que ya está mirando. Separarla del formulario evita que guardar un enlace oculte o muestre algo sin querer. |
| OP11 | **La lista gana un filtro «Ocultos»** (`filtro=ocultos`, como `sin-imagen`). La columna «Se ve en la App» y la ficha dicen «Oculto» **junto con** cualquier otro motivo que el producto tenga para no verse, no en su lugar. La ficha de un producto oculto dice desde cuándo. | Hoy `porQueNoSeVe()` devuelve el primer motivo. Si un producto está inactivo en SAP y además oculto, el área tiene que ver las dos cosas: si SAP lo reactiva, sigue sin verse por la decisión de ella. |
| OP12 | **Exige el permiso `catalogo`**, el mismo de la descripción y los enlaces. | Hoy quien entra con contraseña tiene todos los permisos; uno nuevo no separaría nada hasta que esté Entra. |
| OP13 | **Cada ocultar y cada volver a mostrar queda en `backoffice.cambios_de_catalogo`**, con quién, cuándo y desde qué IP, igual que un cambio de enlace. *(Decisión de diseño: `campo` = `oculto`, `valor_anterior`/`valor_nuevo` = `no`/`sí`; el historial lo muestra como «Oculto en la App».)* Ocultar un producto ya oculto, o mostrar uno visible, no asienta nada. | El registro existente ya resuelve quién hizo qué, y la columna `campo` es texto a propósito. |
| OP14 | **Los productos que hoy se ven y no deberían se ocultan a mano**, desde la ficha, después del despliegue. No hay carga masiva. | Lo eligió el área. Así cada uno queda en el registro a nombre de quien lo ocultó, y no hay código que se use una sola vez. |

## 5. Dónde vive cada cosa

Sigue el camino de la descripción y los enlaces: el back-office manda un
comando a Maestros y después asienta el cambio en su propio registro.

- **Maestros, la estructura.** `database/sql/maestros-productos.sql` agrega
  `oculto_el DATETIMEOFFSET NULL` con un `ALTER` idempotente, como los otros.
  La copia de SQLite va en una migración nueva de `database/migrations/maestros/`.
  Nada de la marca va en el script como dato.
- **Maestros, la regla.** `VisibilidadDeProductos::consulta()` (OP2). Además, los
  comentarios que repiten la regla y hoy ni siquiera dicen «sin baja»
  (`CatalogoDeProductos.php`, el encabezado de `maestros-productos.sql`) pasan a
  decirla entera o a remitir a `VisibilidadDeProductos`.
- **Maestros, los comandos.** Dos peticiones en `Maestros\Application\Productos`,
  junto a `CambiarEnlaces` y `CambiarDescripcion`: ocultar y volver a mostrar,
  por `id_producto` y con el **momento** como dato de la petición. Maestros no
  puede usar `RelojDelSistema`, que es de Identidad: lo lee el handler del
  back-office, como ya hace para el registro de cambios, y se lo pasa. Responden
  si cambió algo y `PRODUCTO_NO_ENCONTRADO` si el id no existe. «Si cambió» sale
  de una escritura condicional (`whereNull` o `whereNotNull` sobre `oculto_el`),
  así dos operadores que actúan a la vez no asientan dos veces lo mismo. Volver
  a mostrar hace OP7 dentro de la misma transacción: limpia `oculto_el`, llama a
  `anunciarSiEsNuevo` con ese momento y registra `ProductoNuevo` en el outbox.
  Si el producto no tiene código de artículo, no hay nada que anunciar.
- **Maestros, lo que lee el back-office.** `ProductoAdministrable` recibe
  `ocultoEl`. `porQueNoSeVe()` deja de devolver un solo motivo y devuelve todos
  los que apliquen, con «Oculto» entre ellos (OP11). `visibleEnApp()` sigue
  siendo «ningún motivo». `EloquentCatalogoAdministrable` lee la columna y
  agrega el filtro `ocultos`.
- **BackOffice.** Un handler en `BackOffice\Application\Catalogo` manda el
  comando de Maestros y asienta el `CambioDeCatalogo` si cambió algo (OP13).
  `ProductosController` suma dos rutas `POST` bajo `backoffice.permiso:catalogo`
  —por ejemplo `/admin/productos/{id}/ocultar` y `/admin/productos/{id}/mostrar`—
  que redirigen a la ficha con un mensaje. Las vistas `producto.blade.php` y
  `productos.blade.php` muestran el botón, el estado, el filtro y el historial.
- **El contrato de la App y el de eventos no cambian.** ms-comercial no cambia.

## 6. Pruebas

Primero el test que falla, como siempre. Lo que tiene que quedar cubierto:

- **La App** (`ProductosTest`): un producto oculto no aparece en el listado, ni en
  la búsqueda, ni en el filtro por categoría. Su detalle y sus documentos
  responden 404 `RECURSO_NO_ENCONTRADO`. Su categoría sale de `/categorias` si
  era el único visible. Volver a mostrarlo lo devuelve.
- **La ingesta no lo toca** (`RutasDeIngestaDeProductosTest`): un `PUT` y un
  `POST` aplicados después de ocultar lo dejan oculto. Un `DELETE` seguido de un
  `POST` más nuevo también.
- **El anuncio**:
  - un producto que llega por primera vez ya oculto no se anuncia;
  - volver a mostrar uno que nunca se anunció lo anuncia una vez, con
    `ocurridoEn` y `anunciado_el` en el momento de mostrarlo;
  - volver a mostrar uno ya anunciado no lo anuncia;
  - volver a mostrar uno que sigue sin ser visible por otro motivo no lo
    anuncia, y el envío de SAP que después lo haga visible sí;
  - ocultar no publica ningún evento.
- **El back-office** (`PantallaDeProductosTest`, `ProductoAdministrableTest`):
  - ocultar y volver a mostrar asientan un cambio cada uno;
  - repetir la misma acción no asienta nada;
  - sin el permiso `catalogo` responde 403, y con un id que no existe, 404;
  - el filtro «Ocultos» funciona;
  - la ficha y la lista dicen «Oculto» junto al motivo de SAP;
  - el formulario de descripción y enlaces no cambia el estado oculto.
- **Arquitectura:** las reglas de `EstructuraTest` siguen en verde sin
  relajarlas.

## 7. Lo que queda escrito

- **`CLAUDE.md`**, en «El catálogo de productos»:
  - «Para la App un producto existe solo si…» suma «y no está oculto».
  - El párrafo de la descripción y los cuatro enlaces suma el estado oculto
    como otra cosa que solo administra el back-office y que la ingesta nunca
    nombra.
  - Se nombra este spec.
- **El spec de push** (`2026-11-10-notificaciones-push-design.md`): una nota en
  NP11 que diga que la visibilidad ya no cambia solo por la ingesta, y que
  remita a OP7.
- **`GLOSSARY.md`**, ya escrito.

## 8. El orden del despliegue

La consulta de la App lee `oculto_el`, así que una revisión nueva sin la columna
responde 500 en todo el catálogo. Como dice el `CLAUDE.md`, **la migración se
corre contra Azure desde la imagen local, antes del push**. Después, el push a
`azure` y a `origin`. Por último, el área oculta a mano los productos que hoy
se ven y no deberían (OP14).

## 9. Lo que queda para quien lo construya

- Los nombres de las peticiones, de los handlers y de las rutas.
- El texto de los botones, de los mensajes y de la etiqueta del filtro.
- Si `porQueNoSeVe()` devuelve una lista de textos o algo más rico.
- El orden de los motivos en la lista. Que «Oculto» vaya primero parece lo
  natural.
- Si el handler de volver a mostrar usa `anunciarSiEsNuevo` desde el puerto de
  la ingesta (`ReplicaDeProductos`) o si el método pasa a un puerto compartido.
- Si el filtro «Ocultos» entra en el enum de filtros que ya existe
  (`FiltroDeEnlaces`) o en uno renombrado.
