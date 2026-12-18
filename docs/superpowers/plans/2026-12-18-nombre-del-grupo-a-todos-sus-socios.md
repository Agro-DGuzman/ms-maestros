# El nombre del grupo a todos sus socios — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que cada `maestros.socio.actualizado` salga con un `ocurridoEn` estrictamente mayor que el anterior del mismo socio, que un cambio de grupo publique a todo el grupo, y que `eventos:publicar-socios` sirva para republicar.

**Architecture:** Una regla pura (`SelloDePublicacion::siguiente`) calcula el `ocurridoEn`; un puerto (`SellosDePublicacion`) guarda el último sello de cada socio en una tabla propia, leído con bloqueo sobre la fila del socio; un servicio de aplicación (`RegistroDeSocioActualizado`) es el único camino para registrar el evento del socio. La ingesta usa ese servicio también para cada otro socio del grupo cuando cambia lo que se publica del grupo.

**Tech Stack:** PHP 8.4, Laravel 13, Pest, Larastan nivel 9, SQLite en pruebas, SQL Server en Azure.

**Spec:** `docs/superpowers/specs/2026-12-18-nombre-del-grupo-a-todos-sus-socios-design.md` (NG1–NG5).

## Global Constraints

- `declare(strict_types=1);` en todo archivo nuevo de `src/`. Nombres de negocio en español, andamiaje en inglés; comentarios explican por qué.
- `Maestros\Application` y `Maestros\Domain` no conocen Eloquent ni Laravel: el sello se lee y escribe por el puerto.
- **Regla NG1, exacta:** `ocurridoEn = max(vigencia del socio, sello) + 1 µs`, en UTC; sin sello, `sello = vigencia`. Nunca sale una vigencia tal cual.
- El sello nuevo se guarda en la misma transacción que registra el evento. Un socio sin línea no publica ni toca su sello.
- `ocurridoEn` se formatea `Y-m-d\TH:i:s.u\Z` (6 decimales, lo que admite el contrato).
- `Vigencia::esMasNuevo` y `vigente_desde` de la réplica no cambian.
- La forma del evento, el topic y las suscripciones no cambian.
- `contrato/eventos-de-dominio-v1.yaml` no se edita a mano: se reemplaza por la copia de ms-comercial.
- Antes de cada commit: `php C:/Users/dguzman/AppData/Local/Programs/Composer/composer.phar test`, `… stan` y `… lint -- --test` en verde. Pest suelto: `php -d memory_limit=1G vendor/bin/pest <archivo>`.

## Review Focus

1. **Dos publicaciones del mismo socio a la vez en SQL Server** (la ingesta del socio Y y el cambio de grupo que trae el socio X): tienen que salir con sellos distintos. SQLite no lo reproduce: el revisor verifica que `ultimoDe` bloquea la fila del socio en `maestros.socios` (que siempre existe) **antes** de leer el sello, dentro de la transacción del caso de uso.
2. **Microsegundos en SQL Server:** la columna es `datetimeoffset(6)` y se escribe con microsegundos y zona; un sello leído tiene que volver idéntico. La batería solo lo prueba en SQLite; el revisor mira la migración y el formato de escritura, y el despliegue lo comprueba con una consulta.
3. **El grupo `1000` (~636 socios) cambia de nombre:** una sola ingesta registra ~636 eventos. El grupo se pasa ya leído (sin una consulta de grupo por socio) y no hay trabajo cuadrático; el revisor estima el tiempo de esa ingesta.
4. **Una revisión vieja publicó la vigencia sin avanzar el sello** (solapamiento del despliegue o vuelta atrás): la republicación no repite esa vigencia. Prueba en la tarea 1.
5. **`eventos:publicar-socios` corrido dos veces** (p. ej. después de revertir lo de SOGIMA): la segunda sale estrictamente después de la primera. Prueba en la tarea 1.

---

### Task 1: El sello de publicación

**Files:**
- Create: `src/Maestros/Application/Eventos/SelloDePublicacion.php`
- Create: `src/Maestros/Application/Eventos/SellosDePublicacion.php`
- Create: `src/Maestros/Application/Eventos/RegistroDeSocioActualizado.php`
- Create: `src/Maestros/Infrastructure/Persistence/SelloDePublicacionRecord.php`
- Create: `src/Maestros/Infrastructure/Persistence/EloquentSellosDePublicacion.php`
- Create: `database/migrations/maestros/2026_12_18_000100_crear_sellos_de_publicacion.php`
- Modify: `src/Maestros/Application/Eventos/SocioActualizado.php`
- Modify: `src/Maestros/Application/Ingesta/ReplicarSocio/ReplicarSocioHandler.php`, `src/Maestros/Application/Ingesta/DarDeBajaSocio/DarDeBajaSocioHandler.php`, `src/Maestros/Application/Ingesta/PublicarSocios/PublicarSociosHandler.php`
- Modify: `app/Providers/ModulosServiceProvider.php` (binding del puerto)
- Test: `tests/Unit/Maestros/SelloDePublicacionTest.php` (nuevo), `tests/Unit/Maestros/SocioActualizadoTest.php`, `tests/Feature/Maestros/SellosDePublicacionTest.php` (nuevo), `tests/Feature/Maestros/EventosDeSocioTest.php`, `tests/Feature/Maestros/PublicarSociosTest.php`

**Interfaces:**
- Produces:
  - `SelloDePublicacion::siguiente(DateTimeImmutable $vigencia, ?DateTimeImmutable $sello): DateTimeImmutable` — pura, devuelve UTC.
  - `interface SellosDePublicacion { public function ultimoDe(CodigoDeSocio $socio): ?DateTimeImmutable; public function guardar(CodigoDeSocio $socio, DateTimeImmutable $sello): void; }` — `ultimoDe` bloquea la fila del socio en `maestros.socios` antes de leer.
  - `SocioActualizado::de(Socio $socio, ?GrupoEconomico $grupo, DateTimeImmutable $ocurridoEn): ?EventoSaliente` — el tercer parámetro es nuevo y obligatorio.
  - `final readonly class RegistroDeSocioActualizado { __construct(SellosDePublicacion $sellos, SalidaDeEventos $salida); public function registrar(Socio $socio, ?GrupoEconomico $grupo): bool; }` — `false` sin tocar nada si el socio no tiene línea.
  - Tabla `maestros.sellos_de_publicacion` (`maestros_sellos_de_publicacion` en SQLite): `codigo_de_socio` string(15) primaria, `publicado_hasta` `dateTimeTz(…, 6)`.

- [ ] **Step 1: Escribir las pruebas unitarias de la regla**

En `tests/Unit/Maestros/SelloDePublicacionTest.php`:

```php
it('sin sello sale la vigencia mas un microsegundo', function () {
    expect(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T12:00:00Z'), null)->format('Y-m-d\TH:i:s.u\Z'))
        ->toBe('2026-10-05T12:00:00.000001Z');
});

it('con un sello mas viejo que la vigencia sale la vigencia mas un microsegundo', function () {
    expect(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T13:00:00Z'), new DateTimeImmutable('2026-10-05T12:00:00.000001Z'))->format('Y-m-d\TH:i:s.u\Z'))
        ->toBe('2026-10-05T13:00:00.000001Z');
});

it('con un sello mas nuevo que la vigencia sale el sello mas un microsegundo', function () {
    expect(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T12:00:00Z'), new DateTimeImmutable('2026-10-05T12:00:00.000004Z'))->format('Y-m-d\TH:i:s.u\Z'))
        ->toBe('2026-10-05T12:00:00.000005Z');
});

it('una vigencia con desfase sale en UTC', function () {
    $siguiente = SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T08:00:00-04:00'), null);
    expect($siguiente->getTimezone()->getName())->toBe('UTC')
        ->and($siguiente->format('Y-m-d\TH:i:s.u\Z'))->toBe('2026-10-05T12:00:00.000001Z');
});
```

En `tests/Unit/Maestros/SocioActualizadoTest.php`, cada `SocioActualizado::de(...)` recibe un tercer argumento. Las aserciones de `ocurridoEn` pasan a afirmar el instante recibido: `'arma el sobre de la spec…'` con `new DateTimeImmutable('2026-10-29T14:00:00.000007Z')` espera `'2026-10-29T14:00:00.000007Z'`; `'un ocurridoEn con desfase…'` pasa `new DateTimeImmutable('2026-10-29T10:00:00.000001-04:00')` y espera `'2026-10-29T14:00:00.000001Z'`.

- [ ] **Step 2: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Unit/Maestros/SelloDePublicacionTest.php tests/Unit/Maestros/SocioActualizadoTest.php`
Expected: FAIL — `Class "Maestros\Application\Eventos\SelloDePublicacion" not found` y los `ocurridoEn` de `SocioActualizadoTest` todavía con la vigencia.

- [ ] **Step 3: Implementar `SelloDePublicacion::siguiente` y el tercer parámetro de `SocioActualizado::de`**

`siguiente`: el mayor de los dos (sin sello, la vigencia), pasado a UTC, `->modify('+1 microsecond')`. `SocioActualizado::de` usa `$ocurridoEn` en lugar de `$socio->vigenteDesde()`; el comentario del `ocurridoEn` explica NG1.

- [ ] **Step 4: Escribir las pruebas de persistencia y de los tres caminos**

`tests/Feature/Maestros/SellosDePublicacionTest.php` (con `RefreshDatabase`, la semilla importada y `C-900001` creado por la ingesta):

```php
it('un socio sin sello devuelve null', function () {
    expect(app(SellosDePublicacion::class)->ultimoDe(CodigoDeSocio::desde('C-900099')))->toBeNull();
});

it('guarda y lee el sello con sus microsegundos', function () {
    $sellos = app(SellosDePublicacion::class);
    $sellos->guardar(CodigoDeSocio::desde('C-900001'), new DateTimeImmutable('2026-10-05T12:00:00.000123Z'));

    expect($sellos->ultimoDe(CodigoDeSocio::desde('C-900001'))?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'))
        ->toBe('2026-10-05T12:00:00.000123Z');
});

it('guardar otra vez deja el ultimo', function () { /* guardar .000001 y .000009 → ultimoDe = .000009 */ });
```

En `tests/Feature/Maestros/EventosDeSocioTest.php`:
- `'reemplazar deja otro evento…'` espera `'2026-10-05T13:00:00.000001Z'` en `$sobres[1]`.
- `'el ocurridoEn es el vigenteDesde guardado, al segundo…'` se renombra `'el ocurridoEn es la vigencia guardada mas un microsegundo'` y espera `'2026-10-05T12:00:00.000001Z'`.
- `'el DELETE deja la baja con el momento de la baja'` espera `'2026-10-05T15:00:00.000001Z'`.
- `'un socio que pasa a proveedor deja su baja'` afirma además que el `ocurridoEn` de la baja es el momento de la baja más un microsegundo.
- `'la baja de un socio sin linea se guarda sin evento'` afirma además que `maestros_sellos_de_publicacion` no tiene fila para ese socio.
- `'si el outbox falla no queda el socio'` afirma además que no queda fila en `maestros_sellos_de_publicacion`.
- Nueva: `'cada evento deja el sello con el ocurridoEn que publico'`: tras crear `C-900001`, la fila de `maestros_sellos_de_publicacion` vale `2026-10-05T12:00:00.000001Z` al leerla con `ultimoDe`.

En `tests/Feature/Maestros/PublicarSociosTest.php`:
- `'encola un evento por socio con linea y sin baja'` espera `'2026-10-05T12:00:00.000002Z'` (la ingesta del `beforeEach` dejó el sello en `.000001`).
- Nueva: `'dos republicaciones seguidas salen estrictamente crecientes'`: dos veces `PublicarSocios`; para `C-900001`, los `ocurridoEn` son `…12:00:00.000002Z` y `…12:00:00.000003Z`.
- Nueva: `'una vigencia publicada por una revision vieja no se repite'`: `DB::table('maestros_socios')->where('codigo_de_socio', 'C-900001')->update(['vigente_desde' => '2026-10-05 13:00:00'])` (el sello queda en `.000001`, como lo deja una revisión que no lo conoce); `PublicarSocios` → `ocurridoEn` de `C-900001` es `'2026-10-05T13:00:00.000001Z'`.

- [ ] **Step 5: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Maestros/SellosDePublicacionTest.php tests/Feature/Maestros/EventosDeSocioTest.php tests/Feature/Maestros/PublicarSociosTest.php`
Expected: FAIL — falta `SellosDePublicacion` (target class does not exist / no binding) y la tabla; los `ocurridoEn` siguen en `.000000`.

- [ ] **Step 6: Implementar la tabla, el puerto, el servicio y los tres caminos**

- Migración: `Schema::create` con el helper `tabla()` de las migraciones de maestros; `publicado_hasta` con precisión 6 (en SQL Server, `datetimeoffset(6)`). `down` la borra.
- `SelloDePublicacionRecord`: `TablaConEsquema`, `tablaEn('maestros', 'sellos_de_publicacion')`, clave string sin incremento, sin timestamps.
- `EloquentSellosDePublicacion::ultimoDe`: primero `SocioRecord::query()->whereKey($codigo)->lockForUpdate()->first()` (la fila del sello puede no existir todavía y no se puede bloquear), después lee `publicado_hasta` y lo devuelve como `DateTimeImmutable` sin perder microsegundos. `guardar`: `updateOrCreate` por código, escribiendo con `InstanteUtc::paraGuardar`.
- `RegistroDeSocioActualizado::registrar`: si `lineaDeCredito()` es `null`, `false`. Si no: `$sello = SelloDePublicacion::siguiente($socio->vigenteDesde(), $this->sellos->ultimoDe($codigo))`, arma el evento con ese sello, `salida->registrar`, `sellos->guardar`, `true`.
- Los tres handlers dejan de llamar a `SocioActualizado::de` y a `SalidaDeEventos` directo: reciben `RegistroDeSocioActualizado` y le pasan el socio guardado y su grupo. `DarDeBajaSocioHandler` conserva su `warning` cuando `registrar` devuelve `false`. `PublicarSociosHandler` cuenta los `true`.
- Binding `SellosDePublicacion::class → EloquentSellosDePublicacion::class` junto al de `SalidaDeEventos`.

- [ ] **Step 7: Correr las pruebas de la tarea y la batería**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Unit/Maestros tests/Feature/Maestros`
Expected: PASS.
Run: `composer test`, `composer stan`, `composer lint -- --test` (vía `composer.phar`)
Expected: todo en verde; `EstructuraTest` sin violaciones (el puerto y el servicio no usan Eloquent).

- [ ] **Step 8: Commit**

```bash
git add src/Maestros database/migrations/maestros/2026_12_18_000100_crear_sellos_de_publicacion.php app/Providers/ModulosServiceProvider.php tests/Unit/Maestros tests/Feature/Maestros
git commit -m "feat(eventos): cada evento del socio sale después del anterior, con su sello"
```

---

### Task 2: Cuando cambia el grupo, se publica todo el grupo

**Files:**
- Modify: `src/Maestros/Domain/Socios/SocioRepository.php`, `src/Maestros/Infrastructure/Persistence/EloquentSocioRepository.php`
- Modify: `src/Maestros/Application/Ingesta/ReplicarSocio/ReplicarSocioHandler.php`
- Modify: cualquier doble de `SocioRepository` en `tests/Dobles/` que lo implemente
- Test: `tests/Feature/Maestros/GrupoATodosSusSociosTest.php` (nuevo)

**Interfaces:**
- Consumes: `RegistroDeSocioActualizado::registrar(Socio, ?GrupoEconomico): bool` (tarea 1).
- Produces:
  - `SocioRepository::conLineaYSinBajaDelGrupo(IdDeGrupo $grupo): array` — `list<Socio>`, ordenados por código, con la misma definición que `conLineaYSinBaja`.
  - `ReplicarSocioHandler::escribirGrupo(IdDeGrupo $id, SocioIngresado $cuerpo): bool` — `true` solo si escribió el grupo **y** no estaba guardado o cambió `nombre` o `segmento`.

- [ ] **Step 1: Escribir las pruebas**

`tests/Feature/Maestros/GrupoATodosSusSociosTest.php`. `beforeEach`: importar la semilla; crear por la ingesta `C-900001` (contactos por defecto), `C-900002` y `C-900003` (con `contactos: []`) en `GRP-900` («Grupo Prueba», «Agroindustrial») con vigencia `12:00`; dar de baja `C-900003`; crear `C-900004` en `GRP-900` con `contactos: []` y dejarle `linea_de_credito` en `null` con `DB::table`; vaciar `maestros_evento_saliente`. Helpers `codigosPublicados(): list<string>` (los `cardCode` del outbox **ordenados**: varios eventos de una misma ingesta pueden empatar en `creado_en`) y `sobreDe(string $cardCode): array`, validados contra el contrato como `sobresDelOutbox`.

```php
it('un nombre nuevo publica a cada otro socio del grupo con linea y sin baja', function () {
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba Renombrado', 'Agroindustrial'), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900001', 'C-900002'])
        ->and(sobreDe('C-900002')['datos']['grupoEconomico']['nombre'])->toBe('Grupo Prueba Renombrado')
        ->and(sobreDe('C-900002')['ocurridoEn'])->toBe('2026-10-05T12:00:00.000002Z');
});

it('un segmento nuevo tambien publica al grupo', function () {
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba', 'Ganadero'), vigenteDesde: '2026-10-05T13:00:00Z'));
    expect(codigosPublicados())->toBe(['C-900001', 'C-900002']);
});

it('el mismo nombre y segmento no publica a nadie mas', function () {
    reemplazar(CuerpoDeIngesta::socio(vigenteDesde: '2026-10-05T13:00:00Z'));
    expect(codigosPublicados())->toBe(['C-900001']);
});

it('un grupo con vigencia vieja no publica a nadie mas', function () {
    reemplazar(CuerpoDeIngesta::socio(cardCode: 'C-900002', contactos: [], grupo: new GrupoIngresado('GRP-900', 'Nombre de las 14', 'Agroindustrial'), vigenteDesde: '2026-10-05T14:00:00Z'));
    vaciarOutbox();
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Nombre de las 13', 'Agroindustrial'), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900001'])
        ->and(sobreDe('C-900001')['datos']['grupoEconomico']['nombre'])->toBe('Nombre de las 14');
});

it('un grupo que no estaba guardado publica a los socios que lo referenciaban', function () {
    crear(CuerpoDeIngesta::socio(cardCode: 'C-900005', contactos: [], grupo: new GrupoIngresado('GRP-777', 'Grupo Siete', null)));
    DB::table('maestros_grupos')->where('id_de_grupo', 'GRP-777')->delete();
    vaciarOutbox();
    crear(CuerpoDeIngesta::socio(cardCode: 'C-900006', contactos: [], grupo: new GrupoIngresado('GRP-777', 'Grupo Siete', null), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900005', 'C-900006'])
        ->and(sobreDe('C-900005')['datos']['grupoEconomico']['codigo'])->toBe('GRP-777');
});
```

(`crear`, `reemplazar` y `vaciarOutbox` son helpers del archivo sobre `ReplicarSocio` con `OperacionDeIngesta::Crear`/`Reemplazar` y momento `2026-10-05T12:30:00Z`. Los nombres de helpers no pueden chocar con los de otros archivos de prueba: Pest los declara globales.)

- [ ] **Step 2: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Maestros/GrupoATodosSusSociosTest.php`
Expected: FAIL — `'un nombre nuevo…'`, `'un segmento nuevo…'` y `'un grupo que no estaba guardado…'` publican solo al socio ingresado; las otras dos pasan (son guardias).

- [ ] **Step 3: Implementar**

- `conLineaYSinBajaDelGrupo` en el puerto y en Eloquent (y en los dobles que implementen el puerto).
- `escribirGrupo` devuelve `bool` según la Interface; la comparación de `segmento` trata `null` como valor.
- En `handle`, después de registrar el evento del socio ingresado: si `escribirGrupo` devolvió `true`, lee el grupo guardado una vez y llama a `registrar` por cada socio de `conLineaYSinBajaDelGrupo` cuyo código no sea el del ingresado.

- [ ] **Step 4: Correr las pruebas y la batería**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Maestros`
Expected: PASS (incluido `PublicarSociosTest`: su `beforeEach` crea socios del mismo grupo con el mismo nombre, así que no publica de más).
Run: `composer test`, `composer stan`, `composer lint -- --test`
Expected: verde.

- [ ] **Step 5: Commit**

```bash
git add src/Maestros tests/Feature/Maestros/GrupoATodosSusSociosTest.php tests/Dobles
git commit -m "feat(eventos): un cambio de grupo publica a todos los socios del grupo"
```

---

### Task 3: Contrato, comando y documentación

**Files:**
- Modify: `contrato/eventos-de-dominio-v1.yaml` (reemplazado por `../ms-comercial/contrato/eventos-de-dominio-v1.yaml`)
- Modify: `src/Maestros/Infrastructure/Eventos/PublicarSociosCommand.php` (descripción y comentario)
- Modify: `CLAUDE.md`

- [ ] **Step 1: Reemplazar la copia del contrato y comprobar que es idéntica**

Run: `cp ../ms-comercial/contrato/eventos-de-dominio-v1.yaml contrato/eventos-de-dominio-v1.yaml && diff contrato/eventos-de-dominio-v1.yaml ../ms-comercial/contrato/eventos-de-dominio-v1.yaml && echo idénticas`
Expected: `idénticas`, y `git diff --stat` muestra una línea cambiada (la descripción de `GrupoEconomico`).

- [ ] **Step 2: El comando**

`$description`: `'Pone en el outbox la foto de cada socio con línea y sin baja, con un sello nuevo'`. El comentario de la clase dice que sirve en la puesta en marcha y para republicar (p. ej. tras un cambio hecho a mano en la base), porque cada evento sale después del anterior.

- [ ] **Step 3: CLAUDE.md**

En «Los eventos de dominio»:
- El punto «El evento nace en la transacción del socio» deja de decir que el `ocurridoEn` es el `vigenteDesde` al segundo: pasa a ser **`max(vigencia, sello) + 1 µs`**, con el sello de cada socio en `maestros.sellos_de_publicacion`, para que ms-comercial, que reemplaza solo con un `ocurridoEn` estrictamente mayor, nunca descarte un evento nuestro (spec `2026-12-18-nombre-del-grupo-a-todos-sus-socios-design.md`).
- Punto nuevo: **un cambio de nombre o de segmento de un grupo publica a cada socio del grupo** con línea y sin baja.
- El punto de `eventos:publicar-socios` suma que se puede volver a correr para republicar.
- Punto nuevo: **`maestros.sellos_de_publicacion` tiene que existir en Azure antes que la imagen que la usa**: la ingesta de socios la lee en cada envío.

En «Pendientes conocidos»:
- **ms-comercial tiene que enmendar ED3** del contrato de eventos («`ocurridoEn` es el `vigenteDesde`…»); cuando lo haga, se vuelve a copiar.
- **Preguntar al equipo del Sincronizador** si manda los socios cuando cambia `@GRUPOECO_SEGMENT`; si no, un nombre nuevo llega recién con el primer socio del grupo que SAP mande.

- [ ] **Step 4: Batería completa**

Run: `composer test`, `composer stan`, `composer lint -- --test`
Expected: verde.

- [ ] **Step 5: Commit**

```bash
git add contrato/eventos-de-dominio-v1.yaml src/Maestros/Infrastructure/Eventos/PublicarSociosCommand.php CLAUDE.md
git commit -m "docs(eventos): el sello de publicación y el contrato de comercial"
```

---

## Después del código (lo hace quien despliega, spec §7)

1. Migración contra Azure, **antes del push**: `crear_sellos_de_publicacion` tiene que ser la única pendiente.
2. Comprobar en Azure que `publicado_hasta` es `datetimeoffset` de precisión 6.
3. Push a `azure` y a `origin`.
4. Con la versión nueva arriba, `eventos:publicar-socios` una vez (unos 2186 eventos).
5. Comprobar en comercial-db que `nombre_de_grupo` se llenó (ms-comercial o el usuario).
6. Responder el handoff de ms-comercial (NG5), con el pedido de enmendar ED3 y la pregunta para el Sincronizador.
7. Cuando se revierta lo de SOGIMA, republicar esos seis socios.
