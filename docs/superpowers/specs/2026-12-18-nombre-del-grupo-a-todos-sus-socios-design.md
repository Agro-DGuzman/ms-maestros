# El nombre del grupo económico llega a todos sus socios

Fecha: 18/12/2026. Responde al pedido de ms-comercial
(`../ms-comercial/docs/superpowers/handoffs/2026-12-18-nombre-del-grupo-economico.md`).

## 1. Para qué

ms-comercial empieza a mostrar el **nombre del grupo económico** en el estado
de cuenta en PDF: «Grupo económico: {nombre} ● Socio: {razón social}…». Lo toma
de `grupoEconomico.nombre` en `maestros.socio.actualizado`, el evento que ya
publicamos, y lo guarda en `comercial.socio.nombre_de_grupo`. Su lado ya está
en producción (migración corrida, código en su `main`, commit `8baeaab`).

Hoy el nombre no les llega bien por dos razones:

- **Los socios que comercial ya tiene los guardó sin nombre.** Son 2186 socios
  publicados, 2115 con grupo. Volver a publicarlos con `eventos:publicar-socios`
  no sirve: cada evento sale con la vigencia guardada del socio, la misma que
  comercial ya tiene, y comercial solo reemplaza un socio con un `ocurridoEn`
  **estrictamente** mayor (`SocioReplicado::debeReemplazarA`). Lo descarta sin
  error.
- **Cuando un grupo cambia de nombre, solo se publica el socio que trajo el
  cambio.** El grupo entra únicamente dentro de un socio
  (`ReplicarSocioHandler::escribirGrupo`). Los demás socios del grupo llevan el
  nombre viejo hasta su próximo evento propio. Hay 1008 grupos y la mayoría
  tiene un solo socio, así que ese «próximo evento» puede tardar meses.

**Lo que se busca:** que el PDF muestre el nombre desde ya, y que un nombre
nuevo llegue a todo el grupo con el primer socio de ese grupo que mande SAP.

## 2. Metas, no-metas y lo que lo haría un fracaso

**Metas**

- Una republicación única deja el nombre del grupo en todos los socios con
  línea y sin baja que comercial ya tiene. Los dados de baja no lo necesitan:
  el alcance responde 403 para un socio que no es visible, así que nadie pide
  su estado de cuenta.
- Cuando cambia lo que publicamos de un grupo, sale el evento de **cada** socio
  de ese grupo, con la foto completa de siempre.
- Comercial nunca descarta un evento nuestro por fecha.

**No-metas**

- Cambiar la forma del evento, el topic o las suscripciones. El evento ya trae
  `grupoEconomico.{codigo, nombre, segmento}`.
- Cambiar nada en ms-comercial ni en el Sincronizador.
- Republicar los socios dados de baja o sin línea cuando cambia su grupo: se
  publican los mismos que `eventos:publicar-socios` (con línea y sin baja).

**Sería un fracaso, aunque funcione**

- Que comercial pierda una foto real de SAP —una línea de crédito, una razón
  social, una baja— porque un evento nuestro salió con una fecha demasiado
  adelantada. Es el riesgo que avisó comercial de republicar «con la hora de
  ahora».
- Que un evento salga con un `ocurridoEn` igual al anterior del mismo socio:
  comercial lo descarta y nadie se entera.
- Que cambie el orden en que ms-maestros acepta fotos de SAP. La regla de la
  réplica (`Vigencia::esMasNuevo` contra `vigente_desde`) no se toca.

## 3. Enfoques

1. **Un sello por socio que siempre avanza (elegido).** ms-maestros guarda,
   para cada socio, el `ocurridoEn` del último evento que publicó. Cada evento
   nuevo sale con el mayor entre la vigencia del socio y ese sello más un
   microsegundo. Como ms-maestros ya descarta las fotos viejas, todo lo que
   publica es más nuevo que lo anterior, y el sello lo hace explícito para
   comercial. Resuelve la republicación, el cambio de nombre y una foto de SAP
   que llega tarde, sin usar la hora del reloj.
2. **La vigencia del grupo.** Cada evento sale con la mayor entre la vigencia
   del socio y la de su grupo. Sirve para el cambio de nombre, pero no para la
   republicación: en un grupo de un solo socio las dos vigencias son iguales y
   comercial descarta el evento. Para republicar habría que usar la hora
   actual, que es justo el riesgo del §2.
3. **Que comercial acepte una fecha igual si cambió el nombre.** Descartado:
   cambia una regla que ms-comercial dejó estricta a propósito, y el pedido es
   resolverlo de este lado.

## 4. El diseño

### NG1. El sello de publicación

- Cada socio tiene un **sello de publicación**: el `ocurridoEn` del último
  `maestros.socio.actualizado` que se registró para él en el outbox.
- **El `ocurridoEn` de todo evento del socio es
  `max(vigencia del socio, sello) + 1 µs`**, y ese valor pasa a ser el sello
  nuevo, en la misma transacción que registra el evento. Nunca sale una
  vigencia tal cual: una revisión vieja, durante el solapamiento del despliegue
  o tras volver atrás, publica la vigencia sin avanzar el sello, y repetirla
  sería un evento que comercial descarta sin avisar.
- **Un socio sin sello** se trata como si su sello fuera su vigencia guardada:
  todo lo publicado antes de este cambio salió con la vigencia
  (`SocioActualizado::de`), así que comercial tiene como mucho eso. Su primer
  evento sale con `vigencia + 1 µs`.
- *(Decisión del diseño, tras la revisión: una primera versión usaba
  `max(vigencia, sello + 1 µs)`, que repite la vigencia cuando el sello quedó
  atrás por una revisión vieja.)*
- El valor viaja con microsegundos, como ya permite el contrato («hasta 6
  decimales»). La vigencia de la réplica sigue truncada al segundo; el sello
  no.
- La regla vale para los tres caminos que hoy publican el socio: la ingesta
  (`ReplicarSocioHandler`, también cuando un socio deja de ser cliente), la
  baja (`DarDeBajaSocioHandler`) y `eventos:publicar-socios`
  (`PublicarSociosHandler`), y para el nuevo de NG2.

**Consecuencia aceptada:** el `ocurridoEn` deja de ser exactamente la hora de
lectura de SAP; puede ir unos microsegundos adelante. Nadie lo usa como hora:
comercial lo usa solo para ordenar.

### NG2. Cuando cambia el grupo, se publica todo el grupo

- Cuando la ingesta de un socio **escribe su grupo** y lo que se publica de
  ese grupo cambió —el grupo no estaba guardado, o cambió el `nombre` o el
  `segmento`—, se registra `maestros.socio.actualizado` de **cada otro socio
  de ese grupo con línea y sin baja**, con su foto guardada y el grupo nuevo.
- En la misma transacción que la ingesta: si el outbox falla, no queda ni el
  grupo ni el socio, igual que hoy.
- Si la vigencia del grupo no es más nueva (`escribirGrupo` no escribe), no se
  publica a nadie más.
- Un grupo que no estaba guardado también cuenta: los socios que lo
  referenciaban salieron con `grupoEconomico: null`.

### NG3. La republicación única

- Después del despliegue, se corre **`eventos:publicar-socios` una vez**. Con
  NG1, cada socio sale con `vigencia + 1 µs` (o su sello + 1 µs), estrictamente
  después de lo que comercial tiene, y comercial guarda el nombre.
- Son unos 2186 eventos; el consumidor los publica de a 50 por vuelta.
- Se corre igual que la migración: desde la imagen local apuntada a Azure, o
  desde la consola del Container App. La descripción del comando, que hoy dice
  que es solo para la puesta en marcha, se actualiza.
- **Los seis socios pasados a SOGIMA a mano** (16/12, para que `70741828` vea
  notas de crédito: 10721, 11125, 10132, 11337, 10050 y 10269) salen en esta
  republicación con SOGIMA, y comercial los guarda así. No hace falta esperar a
  revertirlos: **la reversión suma un paso**, publicar otra vez esos seis
  después de devolverles su grupo (por ejemplo, volver a correr
  `eventos:publicar-socios`). Con NG1, comercial ya no descarta esa segunda
  publicación. *(Decisión del diseño.)*

### NG4. El contrato de eventos

`contrato/eventos-de-dominio-v1.yaml` es copia idéntica de la de ms-comercial y
no se edita acá. La única diferencia hoy es la descripción de `GrupoEconomico`
(«Comercial guarda solo el código» contra «guarda el código y el nombre»): se
reemplaza el archivo por la copia de ms-comercial.

Con NG1 deja de ser cierta otra frase del contrato, la de ED3: «`ocurridoEn` es
el `vigenteDesde` con el que ms-maestros guardó ese socio». Pasa a ser «el
`vigenteDesde` guardado o algo después, estrictamente creciente por socio». El
contrato es de ms-comercial, así que **se les pide que lo enmienden** (NG5) y,
cuando lo hagan, se vuelve a copiar. Mientras tanto la copia sigue idéntica a
la de ellos, con esa frase inexacta. *(Decisión del diseño.)*

### NG5. Lo que se le responde a ms-comercial

Al terminar, se le responde a su handoff punto por punto (1 y 2: NG1 y NG2; 4:
NG4; 5: NG3), se les pide enmendar ED3 (NG4) y, sobre el 3, que **no sabemos si el Sincronizador manda los
socios cuando cambia `@GRUPOECO_SEGMENT`**: el grupo sale de esa tabla de
usuario, apuntada desde `OCRD`, no de `OCRG`. Si no los manda, el nombre nuevo
llega igual, pero recién con el primer socio del grupo que SAP mande por otro
motivo. La pregunta es para el equipo del Sincronizador.

## 5. Restricciones

- **La estructura nueva tiene que existir en Azure antes que la imagen que la
  usa**: la ingesta de socios la lee en cada envío, y sin ella cada envío del
  Sincronizador responde 500. La migración va antes del push, como las
  anteriores.
- La versión vieja, que sigue atendiendo entre la migración y el despliegue (y
  de nuevo si se vuelve atrás), no sabe del sello y publica con la vigencia.
  NG1 lo cubre: todo evento nuevo sale con `max(vigencia, sello) + 1 µs`,
  estrictamente después de lo que publicó la versión vieja.
- Ningún cambio en la regla de la réplica (`Vigencia`), en la forma del evento
  ni en las suscripciones.
- `Maestros\Application` no conoce Eloquent: el sello se lee y escribe por un
  puerto.

## 6. Pruebas que tiene que haber

- Un socio republicado sin cambios sale con un `ocurridoEn` estrictamente
  mayor que su evento anterior; dos republicaciones seguidas, también entre sí.
- Un socio sin sello sale con `vigencia + 1 µs`; uno con sello, con
  `max(vigencia, sello) + 1 µs`.
- La ingesta de un socio con una vigencia más nueva que su sello sale con
  `vigencia + 1 µs`; con un sello más nuevo que su vigencia (lo que deja una
  republicación), con `sello + 1 µs`.
- Un socio cuya vigencia publicó una revisión vieja sin avanzar el sello
  (sello < vigencia) no repite esa vigencia al republicarse.
- Un cambio de nombre de grupo publica a cada otro socio del grupo con línea y
  sin baja, con el nombre nuevo, y a ninguno dado de baja ni sin línea.
- Un grupo que llega con el mismo nombre y segmento no publica a nadie más.
- Un grupo con vigencia vieja (no se escribe) no publica a nadie más.
- La baja y el socio que deja de ser cliente también avanzan el sello.
- El `ocurridoEn` publicado cumple el patrón del contrato (hasta 6 decimales).
- La copia del contrato de eventos es idéntica a la de ms-comercial (la prueba
  ya existente, si la hay, o un diff a mano).

## 7. Despliegue

1. Migración contra Azure, antes del push.
2. Push a `azure` y a `origin`.
3. Con la versión nueva arriba, `eventos:publicar-socios` una vez.
4. Comprobar en comercial-db que `nombre_de_grupo` se llenó (lo hace ms-comercial
   o el usuario: esa base no es nuestra).
5. Responder el handoff (NG5), con el pedido de enmendar ED3.
6. Cuando se revierta lo de SOGIMA, republicar esos seis socios (NG3).

## 8. Lo que queda para quien lo construya

- Dónde vive el sello: tabla propia o columna de `maestros.socios`, y su tipo
  (con microsegundos). Mi elección: **tabla propia, por código de socio**, para
  no tocar lo que la réplica escribe del socio y para que la versión vieja no
  la pise.
- Cómo se evita que dos transacciones avancen el mismo sello al mismo tiempo
  (por ejemplo, la ingesta de un socio y el cambio de grupo de otro socio del
  mismo grupo). Mi elección: **leer el sello con bloqueo** dentro de la
  transacción, como `porRefreshHashParaRenovar`.
- La consulta de los socios de un grupo con línea y sin baja.
- Si el evento se arma con el sello adentro de `SocioActualizado::de` o afuera.
