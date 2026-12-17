# ms-maestros

Maestros e identidad de Agropartners: la réplica de SAP que consulta la App
(socios, contactos, catálogo) y el ingreso de las personas a la App.

## Catálogo

**Producto**:
Un artículo de SAP tal como lo muestra la App: cada artículo es un producto,
así que dos presentaciones del mismo agroquímico son dos productos.
_Avoid_: Artículo (para hablar de la App), tarjeta, ítem

**Visible**:
Un **Producto** que la App muestra: activo en SAP, no **dado de baja**, con
código de artículo, con categoría y no **oculto**. Lo que no es visible no
existe para la App, sin importar el motivo.
_Avoid_: Publicado, habilitado, disponible

**Oculto**:
Un **Producto** que el área decidió no mostrar en la App, aunque SAP lo tenga
activo. Es una decisión del back-office que ningún envío de SAP cambia.
_Avoid_: Deshabilitado, despublicado, inactivo

**Volver a mostrar**:
Deshacer la decisión de ocultar un **Producto**; vuelve a ser **visible** solo
si nada más se lo impide.
_Avoid_: Desocultar, publicar, habilitar, reactivar

**Anunciar**:
Avisar a los socios que hay un **Producto** nuevo. Pasa una sola vez, la
primera vez que el producto es **visible**, lo haya hecho visible SAP o el
back-office.
_Avoid_: Notificar, publicar, lanzar

**Dar de baja**:
La baja lógica de un **Producto** que ordena SAP; un envío posterior de SAP
puede devolverlo.
_Avoid_: Borrar, eliminar, ocultar

## Acceso

**Sesión**:
El tiempo que una persona queda adentro de la App en un teléfono sin volver a
pedir el código por WhatsApp. Termina por **inactividad**, al cumplir su
**duración máxima**, cuando la persona sale, o cuando se cierra por seguridad.
_Avoid_: Refresh token, login, token

**Inactividad**:
El plazo que una **sesión** aguanta sin que la persona use la App; pasado ese
plazo, vuelve a entrar con el código.
_Avoid_: Timeout, idle, vencimiento

**Duración máxima**:
El plazo de una **sesión** desde que la persona entró, la use o no; pasado ese
plazo, vuelve a pedir el código aunque use la App todos los días.
_Avoid_: Vida del token, expiración

**Deshabilitar**:
Quitarle a una persona el acceso a la App. Nunca se usa para productos.
_Avoid_: Bloquear, dar de baja, ocultar
