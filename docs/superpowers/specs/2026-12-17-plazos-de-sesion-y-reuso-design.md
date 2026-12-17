# ms-maestros — plazos de la sesión y reuso del refresh token

*Diseño cerrado el 17/12/2026. Los términos (sesión, inactividad, duración
máxima) están en `GLOSSARY.md`.*

## 1. Para qué

Hoy la **sesión** de la App se cae a los **30 minutos sin uso** y a las **10
horas** aunque se use todo el día. Nadie eligió esos plazos: el refresh token
que guarda la App es el de Keycloak, y el realm de Azure
(`docker/keycloak/agropartners-realm.produccion.json`) solo fija el token de
acceso en 5 minutos; lo demás quedó con los valores por defecto de Keycloak.
Nuestra tabla de sesiones dice 30 días (`SESION_DIAS`), pero Keycloak corta
antes.

Cada vez que la sesión se cae, la persona vuelve a pedir el código: es un
WhatsApp de autenticación que Meta cobra, y además rompe el desbloqueo con
huella que describe el contrato (`POST /auth/refresh`).

El cambio tiene dos partes:

- **Plazos:** 7 días de **inactividad** y 30 días de **duración máxima**.
- **Reuso:** con sesiones de 30 días, un refresh token copiado vale mucho más.
  El contrato ya promete que presentar un refresh token usado revoca la cadena
  y cierra la sesión; hoy el token viejo se rechaza pero la sesión sigue
  abierta. Esto lo cumple, con una tolerancia para la mala señal del campo.

## 2. Objetivos, no objetivos y lo que lo haría un fracaso

**Objetivos**

- Quien usa la App al menos una vez por semana no vuelve a pedir el código
  hasta 30 días después de haber entrado.
- Un refresh token usado que vuelve a presentarse más de 2 minutos después
  cierra la sesión, para el dueño y para quien lo copió.

**No objetivos**

- Cambiar el contrato o avisarle al equipo de la App: el endpoint, la forma de
  la respuesta y el error no cambian (decidido).
- Mostrar los cierres por reuso en el back-office.
- Plazos distintos por persona, por plataforma o por cliente de Keycloak.
- Tocar el token de acceso (5 minutos) o `SESION_DIAS` (30).
- Detectar un reuso dentro de los 2 minutos de tolerancia.
- Limpiar los registros de tokens de sesiones viejas.

**Lo que lo haría un fracaso aunque funcione**

- Que el despliegue saque de la App a quien tiene una sesión abierta.
- Que un reintento con mala señal, o dos renovaciones a la vez, saquen a la
  persona de la App.
- Que un refresh token, o su hash, termine en un log.
- Que los plazos se alarguen en Azure antes de que la detección de reuso esté
  desplegada: serían sesiones de 30 días sin protección.

## 3. Cómo se construye: lo que se consideró

**Dónde viven los plazos**

| | Camino | Qué cuesta | |
|---|---|---|---|
| (a) | **Configuración del realm de Keycloak**: inactividad y duración máxima de la sesión de Keycloak. | Dos valores. En Azure se cambian con `kcadm.sh`, porque el JSON del realm solo se importa sobre una base vacía. Sin código. | **Elegido** |
| (b) | ms-maestros emite su propio refresh token, atado a nuestra sesión de 30 días, y le pide a Keycloak un token nuevo con la contraseña de la bóveda en cada renovación. | Más código y un despliegue; Keycloak deja de decidir plazos. | Descartado: la sesión de 30 días ya existe en nuestra tabla, y basta con que Keycloak deje de cortar antes. |
| (c) | Tokens *offline* de Keycloak (`offline_access`). | Cambio de código y de *scope*, y los plazos siguen siendo valores del realm. | Descartado: el mismo resultado que (a), con más cambio. |

**Dónde se detecta el reuso**

| | Camino | | |
|---|---|---|---|
| (i) | **En ms-maestros, en la renovación.** Toda renovación pasa por `/auth/refresh`: la App nunca habla con Keycloak. | | **Elegido** |
| (ii) | «Revoke Refresh Token» de Keycloak. | Rechaza el token viejo pero no cierra la sesión, y su tolerancia se mide en cantidad de usos, no en tiempo: el reintento con mala señal fallaría igual. | Descartado; además tiene que quedar **apagado** (PS6). |

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| PS1 | **Inactividad: 7 días.** `ssoSessionIdleTimeout = 604800` en el realm `agropartners`. | Lo eligió el usuario: quien abre la App una vez por semana sigue adentro. |
| PS2 | **Duración máxima: 30 días.** `ssoSessionMaxLifespan = 2592000`, igual que `SESION_DIAS` (30). Si cambia uno, cambia el otro. | Hoy son 10 horas sin que nadie lo haya elegido. Con 30 días, nuestra tabla y Keycloak dicen lo mismo. |
| PS3 | **Los valores van en los dos JSON del realm** (`agropartners-realm.produccion.json` y, para que local se comporte igual, `agropartners-realm.json`) **y en Azure se cambian con `kcadm.sh`.** Los plazos por cliente quedan sin fijar, así heredan los del realm. | `--import-realm` saltea un realm que ya existe (`IGNORE_EXISTING`, ver el `Dockerfile`): cambiar el JSON solo afecta a un realm nuevo. |
| PS4 | **Cada refresh token que se emite para una sesión queda registrado**, solo su hash, con cuándo se emitió y cuándo dejó de estar **vigente**. Al presentar uno en `/auth/refresh`: | Es lo mínimo para distinguir un reintento de una copia. |
| | • **Vigente** → se renueva. Ese token pasa a **usado** y los demás vigentes de la sesión pasan a **descartados**, los dos en ese momento. El nuevo queda vigente. | Si la App pidió dos renovaciones a la vez, la que use primero decide la cadena, y la otra respuesta queda fuera. |
| | • **Usado o descartado hace 2 minutos o menos** → es un **reintento**: se renueva normalmente, sin descartar a los demás vigentes. El nuevo queda vigente junto a ellos. | Una respuesta perdida por mala señal o dos pedidos a la vez: la App guarda la última respuesta que le llegó, y cualquiera de las vigentes tiene que servirle. |
| | • **Usado o descartado hace más de 2 minutos** → es un **reuso**: se cierra la sesión, se revoca en Keycloak con el token presentado (si Keycloak falla, la sesión queda cerrada igual), se escribe la línea de PS7 y se responde `REFRESH_TOKEN_INVALIDO`. | Lo que promete el contrato: se revoca la cadena y la sesión se cierra. El dueño y quien copió quedan afuera, y los dos vuelven a la pantalla del código. |
| | • **Desconocido** → `REFRESH_TOKEN_INVALIDO`, como hoy. No se cierra nada. | No se sabe de quién es. |
| | El reuso se mira apenas se encuentra la sesión abierta, antes del control del contexto que ya existe (baja en SAP o dos grupos). | Un reuso cierra la sesión pase lo que pase con el contexto. |
| PS5 | **La tolerancia es de 2 minutos, fija en el código** (no es variable de entorno), contada desde que el token presentado dejó de estar vigente. Justo 2 minutos todavía es reintento. | Lo eligió el usuario. Es una regla de seguridad, no algo para ajustar por ambiente. |
| PS6 | **«Revoke Refresh Token» de Keycloak queda apagado**, y se escribe explícito en los JSON (`revokeRefreshToken: false`). | El reintento de PS4 le presenta a Keycloak un refresh token ya usado. Hoy Keycloak lo acepta porque esa opción está apagada por defecto. Si alguien la prende, los reintentos fallan y la persona vuelve a pedir el código; la seguridad no empeora, pero se pierde la tolerancia. |
| PS7 | **Cada cierre por reuso escribe una línea de advertencia en el log** con el id de la persona y el de la sesión. Nunca el token ni su hash. Tampoco por la puerta de atrás: toda consulta del repositorio que lleve un hash pasa por `sinValoresEnElError`, también `porRefreshHash`, que hoy no lo hace. | Para poder explicar por qué sacaron a alguien. Va por `Psr\Log\LoggerInterface`, como `DarDeBajaSocioHandler`. Una `QueryException` (por ejemplo, si falta la tabla en Azure) escribe los valores de la consulta en el log. |
| PS8 | **Todos reciben el mismo error**: `REFRESH_TOKEN_INVALIDO`, igual que una sesión vencida. El contrato no cambia y no se avisa al equipo de la App. | Decidido. La App ya sabe qué hacer con ese error. |
| PS9 | **Las sesiones abiertas sobreviven al despliegue.** Si el hash presentado no está en el registro nuevo, se busca en `sesiones.refresh_token_hash` y, si está ahí, se trata como vigente; al renovar, queda registrado como usado. Y mientras exista esa columna, cada renovación sigue escribiendo en ella el último token emitido. | Entre la migración y el despliegue corre la versión vieja, que sigue rotando tokens solo en esa columna: sin esto, quien renovó en ese rato quedaría afuera. Seguir escribiéndola permite volver a la revisión anterior sin sacar a nadie. La columna se borra en una entrega posterior. |
| PS10 | **`POST /auth/logout` cierra la sesión con cualquier token registrado de ella**, vigente o no, y eso nunca cuenta como reuso. | Quien quiere salir no extiende nada; y quien tiene un token viejo podría cerrar la sesión igual renovando después de 2 minutos. |
| PS11 | **Las renovaciones de una misma sesión van de a una.** La segunda de dos que llegan a la vez espera a la primera y cuenta como reintento (con `lockForUpdate` sobre la sesión o un `update` condicional sobre el token; lo elige quien lo construya). *(Decisión de diseño, señalada por la revisión.)* | `ms-maestros` corre hasta 3 réplicas. Sin esto, las dos verían el token como vigente, la segunda descartaría el token nuevo de la primera, y la persona quedaría afuera cinco minutos después. |
| PS12 | **Si Keycloak no renueva, no se marca nada.** El token presentado no pasa a usado y no se descarta ningún otro: se decide qué pasa, se llama a Keycloak, y solo si respondió bien se escribe. Cerrar por reuso, en cambio, no depende de Keycloak. *(Decisión de diseño, señalada por la revisión.)* | Un corte de Keycloak de más de 2 minutos cerraría por reuso a todos los que intentaron renovar en ese rato. Y como un `Result` fallido confirma la transacción, lo escrito antes de la llamada quedaría. |

## 5. Dónde vive cada cosa

- **La regla de PS4 y PS5** vive en el dominio de Identidad, alrededor de
  `SesionDeAplicacion`, como lógica pura con la hora como parámetro. Se prueba
  sin base.
- **El registro de tokens** es una tabla nueva en el esquema `identidad`, una
  fila por token: hash (64 caracteres, clave), sesión, emitido, usado y
  descartado. `EloquentSesionRepository` busca la sesión por cualquier hash
  registrado y, si no la encuentra, por `refresh_token_hash` (PS9). Las
  migraciones de `database/migrations/identidad/` siguen su patrón: SQL Server
  en Azure y SQLite en las pruebas.
- **`RenovarSesionHandler`** aplica la regla, llama a `EmisorDeToken::renovar`
  con el token presentado (también en un reintento: PS6) o, si hay reuso, cierra,
  guarda, llama a `EmisorDeToken::revocar` y escribe el log.
- **`IniciarSesionHandler`** registra el token del login como vigente. Sin
  esto, todo dependería de PS9, que desaparece cuando se borre la columna.
- **`CerrarSesionHandler`** busca la sesión de la misma forma (PS10).
- **Los JSON del realm**, en `docker/keycloak/`.

## 6. Pruebas

Unitarias, de la regla, con la hora fija:

- un token vigente renueva, queda usado y descarta a los otros vigentes;
- un token usado hace 120 segundos es reintento, y uno usado hace 121 es reuso;
- un token descartado sigue la misma frontera;
- un reintento no descarta a los vigentes.

De la renovación (`tests/Feature/Identidad/`):

- renovar varias veces seguidas con el último token funciona;
- reusar un token usado hace 3 minutos responde `REFRESH_TOKEN_INVALIDO`,
  cierra la sesión, hace que el último token tampoco sirva, revoca en Keycloak
  con el token presentado y escribe una línea que nombra la sesión y la persona
  y no contiene ni el token ni su hash;
- reintentar dentro de los 2 minutos responde un token nuevo y deja la sesión
  abierta;
- dos renovaciones con el mismo token responden las dos; después, cualquiera de
  los dos tokens nuevos renueva, y el otro queda descartado;
- una sesión que solo tiene `refresh_token_hash` (anterior al cambio) renueva, y
  después ese token cuenta como usado;
- cada renovación deja el último token en `refresh_token_hash`;
- cerrar con un token viejo de la sesión la cierra, y no escribe la línea de
  reuso;
- un token desconocido responde `REFRESH_TOKEN_INVALIDO` y no cierra nada;
- el login deja su token registrado como vigente;
- si Keycloak falla al renovar, el token presentado sigue vigente y ningún otro
  queda descartado.

Lo que ninguna prueba automática cubre:
- que Keycloak de Azure acepte un refresh token ya usado (PS6) y que los
  plazos nuevos estén puestos: se comprueban a mano, en el paso 5 del
  despliegue;
- dos renovaciones de verdad simultáneas (PS11): SQLite en memoria no las
  reproduce, así que la prueba solo afirma el resultado en secuencia.

**Supuesto que este repo no puede comprobar:** que la App reintenta dentro de
los 2 minutos y guarda la última respuesta que le llega. Un reintento más
tardío cierra la sesión. Se aceptó con la tolerancia elegida.

## 7. Lo que queda escrito

- **CLAUDE.md**, en «Contratos que no se negocian»: los plazos de la sesión
  viven en el realm de Keycloak y no en el código; el JSON no cambia un realm que
  ya existe; la regla del reuso con su tolerancia; «Revoke Refresh Token» tiene
  que quedar apagado.
- **CLAUDE.md**, en «Pendientes conocidos»: borrar
  `sesiones.refresh_token_hash` en una entrega posterior.
- **`GLOSSARY.md`**: ya tiene sesión, inactividad y duración máxima.

## 8. El orden del despliegue

1. Código y pruebas, con la batería en verde.
2. **La migración de la tabla nueva contra Azure, antes del push.** La revisión
   nueva la lee en cada renovación: sin la tabla, cada `/auth/refresh` responde
   500 y todos quedan afuera a los 5 minutos.
3. Push a `azure` y a `origin`.
4. **Con la revisión nueva funcionando**, en la consola del Container App de
   Keycloak (lo hace el usuario: hace falta la contraseña de administrador):

   ```sh
   /opt/keycloak/bin/kcadm.sh config credentials --server http://localhost:8080 --realm master --user admin
   /opt/keycloak/bin/kcadm.sh update realms/agropartners -s ssoSessionIdleTimeout=604800 -s ssoSessionMaxLifespan=2592000 -s revokeRefreshToken=false
   /opt/keycloak/bin/kcadm.sh get realms/agropartners --fields ssoSessionIdleTimeout,ssoSessionMaxLifespan,revokeRefreshToken
   ```

5. Comprobar con un número de prueba: el refresh token que devuelve
   `/auth/refresh` es un JWT, y su `exp` tiene que quedar unos 7 días adelante.
   Y renovar dos veces con el mismo token dentro del minuto tiene que responder
   las dos. Si las sesiones abiertas antes del paso 4 conservan los plazos
   viejos, se normaliza sola: cada persona entra una vez más y su sesión nueva
   ya nace con los nuevos.

La imagen de Keycloak no se vuelve a publicar en esta entrega: el pipeline no la
construye, y el JSON nuevo no cambia el realm que ya existe. Los valores del
JSON entran la próxima vez que se publique esa imagen, y solo importan para un
realm nuevo.

## 9. Lo que queda para quien lo construya

- Los nombres de las clases, del método de la regla, de la tabla y de sus
  columnas.
- Cómo el doble `EmisorFalso` registra las revocaciones para las pruebas.
- El texto exacto de la línea del log, dentro de PS7.
