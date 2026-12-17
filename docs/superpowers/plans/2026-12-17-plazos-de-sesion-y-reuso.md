# Plazos de la sesión y reuso del refresh token — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** que un refresh token reusado más de 2 minutos después de usarse cierre la sesión, y que la sesión dure 7 días de inactividad y 30 de duración máxima.

**Architecture:** la sesión (`SesionDeAplicacion`) pasa a conocer sus refresh tokens (solo hashes) y decide sola si uno presentado es vigente, reintento, reuso o desconocido. Una tabla nueva, `identidad.tokens_de_renovacion`, los guarda; el repositorio bloquea la fila de la sesión al renovar. `RenovarSesionHandler` aplica la decisión. Los plazos son configuración del realm de Keycloak; en Azure se cambian a mano con `kcadm.sh` después del despliegue.

**Tech Stack:** PHP 8.4, Laravel 13, Pest, SQLite en las pruebas, SQL Server en Azure, Keycloak.

**Spec:** `docs/superpowers/specs/2026-12-17-plazos-de-sesion-y-reuso-design.md` (PS1–PS12).

## Global Constraints

- La tolerancia es **120 segundos**, fija en el código; justo 120 todavía es reintento (PS5).
- Inactividad **604800** s (7 días), duración máxima **2592000** s (30 días, igual que `SESION_DIAS`), `revokeRefreshToken: false` (PS1, PS2, PS6).
- Ni el refresh token ni su hash van a un log, tampoco dentro de una `QueryException`: toda consulta que lleve un hash pasa por `sinValoresEnElError` (PS7).
- El error para todo rechazo es `REFRESH_TOKEN_INVALIDO` (401). El contrato no cambia (PS8).
- `declare(strict_types=1);` en todo archivo nuevo; Domain y Application no conocen Laravel ni Eloquent (`EstructuraTest`). `Psr\Log\LoggerInterface` sí está permitido en Application.
- Dobles nuevos en `tests/Dobles/`. Cada archivo de prueba corre solo.
- Si Pest se queda sin memoria: `php -d memory_limit=1G vendor/bin/pest …`.
- `CLAUDE.md` trae un cambio sin commitear ajeno a este plan (los números de prueba). Antes de la tarea 4 se commitea aparte, con su propio mensaje.
- **Despliegue (no es una tarea de código):** la migración de la tarea 2 va contra Azure **antes del push**; los plazos en Keycloak, **después** de que la revisión nueva funcione (spec §8).

## Review Focus

1. **Dos renovaciones de verdad simultáneas en réplicas distintas** (SQL Server): la segunda tiene que esperar a la primera y contar como reintento. SQLite no lo reproduce: el revisor verifica que `lockForUpdate` sobre la sesión ocurre antes de leer sus tokens y dentro de la transacción de `RenovarSesion`.
2. **Un token viejo de una sesión ya cerrada** responde 401 sin línea de reuso y sin revocar en Keycloak. Prueba en la tarea 3.
3. **Keycloak caído durante un reuso:** la sesión queda cerrada igual y responde `REFRESH_TOKEN_INVALIDO`, no 503. Prueba en la tarea 3.
4. **La tabla nueva no existe** (migración olvidada en Azure): la `QueryException` no lleva el hash. Prueba en la tarea 2.
5. **Un reintento de una persona dada de baja en SAP** cierra la sesión como hoy: el reintento no se saltea el control del contexto. Prueba en la tarea 3.

---

### Task 1: La regla, en la sesión

**Files:**
- Create: `src/Identidad/Domain/Sesiones/TokenDeRenovacion.php`
- Create: `src/Identidad/Domain/Sesiones/Presentacion.php`
- Modify: `src/Identidad/Domain/Sesiones/SesionDeAplicacion.php`
- Modify: `src/Identidad/Application/Auth/IniciarSesion/IniciarSesionHandler.php` (solo la llamada a `asociarRefresh`)
- Modify: `src/Identidad/Application/Auth/RenovarSesion/RenovarSesionHandler.php` (solo la llamada a `asociarRefresh`; la reescritura es de la tarea 3)
- Test: `tests/Unit/Identidad/RenovacionDeSesionTest.php`

**Interfaces:**
- Produces:
  - `final readonly class TokenDeRenovacion { __construct(public string $hash, public DateTimeImmutable $emitidoEn, public ?DateTimeImmutable $usadoEn = null, public ?DateTimeImmutable $descartadoEn = null) }`, con `static hashDe(string $refreshToken): string` (sha256), `estaVigente(): bool`, `dejoDeSerVigenteEn(): ?DateTimeImmutable` (`usadoEn ?? descartadoEn`), `usadoEl(DateTimeImmutable): self`, `descartadoEl(DateTimeImmutable): self`.
  - `enum Presentacion { case Vigente; case Reintento; case Reuso; case Desconocido; }`
  - En `SesionDeAplicacion`:
    - `public const TOLERANCIA_DE_REINTENTO_EN_SEGUNDOS = 120;`
    - `reconstituir(…, ?string $refreshHash = null, ?DateTimeImmutable $tokenPushActualizadoEn = null, array $tokensDeRenovacion = [])` — nuevo último parámetro, `list<TokenDeRenovacion>`.
    - `asociarRefresh(string $refreshToken, DateTimeImmutable $ahora): void` — **cambia la firma**: registra el token como vigente y sigue escribiendo `refreshHash`.
    - `presentar(string $refreshToken, DateTimeImmutable $ahora): Presentacion`
    - `renovar(string $presentado, string $nuevo, DateTimeImmutable $ahora): void` — lanza `LogicException` si `presentar` no da `Vigente` ni `Reintento`.
    - `tokensDeRenovacion(): list<TokenDeRenovacion>`

`presentar`, en este orden:
1. Token registrado y vigente → `Vigente`.
2. Registrado y no vigente: si `$ahora <= dejoDeSerVigenteEn() + 120 s` → `Reintento`, si no → `Reuso`.
3. No registrado pero igual a `refreshHash` (sesión anterior al cambio, PS9) → `Vigente`.
4. Si no → `Desconocido`.

`renovar`:
- **Si era `Vigente`:** el presentado pasa a usado. Si solo estaba en la columna, se agrega como usado, con `emitidoEn = $ahora`. Los demás vigentes pasan a descartados.
- **Si era `Reintento`:** no se toca a nadie. La tolerancia se cuenta desde que dejó de ser vigente, no desde el reintento.
- **En los dos casos:** se agrega `$nuevo` como vigente y `refreshHash` pasa a ser su hash.

- [ ] **Step 1: Escribir las pruebas que fallan** en `tests/Unit/Identidad/RenovacionDeSesionTest.php`, con una sesión de `unaSesion()`-estilo propia del archivo (función con otro nombre, p. ej. `sesionParaRenovar()`) y `T = 2026-12-17T12:00:00Z`:

```php
it('un token recien emitido esta vigente', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    expect($s->presentar('r0', alSegundo(1)))->toBe(Presentacion::Vigente)
        ->and($s->refreshHash())->toBe(hash('sha256', 'r0'));
});

it('renovar con el vigente lo usa y descarta a los otros vigentes', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    $s->renovar('r0', 'r1', alSegundo(0));
    $s->renovar('r0', 'r2', alSegundo(30));          // reintento: r1 y r2 vigentes
    $s->renovar('r2', 'r3', alSegundo(60));

    expect(estadoDelToken($s, 'r1'))->toBe('descartado@60')
        ->and(estadoDelToken($s, 'r2'))->toBe('usado@60')
        ->and(estadoDelToken($s, 'r3'))->toBe('vigente')
        ->and($s->refreshHash())->toBe(hash('sha256', 'r3'));
});

it('un token usado hace 120 segundos es reintento y uno usado hace 121 es reuso', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    $s->renovar('r0', 'r1', alSegundo(0));
    expect($s->presentar('r0', alSegundo(120)))->toBe(Presentacion::Reintento)
        ->and($s->presentar('r0', alSegundo(121)))->toBe(Presentacion::Reuso);
});

it('un token descartado sigue la misma frontera', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    $s->renovar('r0', 'r1', alSegundo(0));
    $s->renovar('r0', 'r2', alSegundo(30));
    $s->renovar('r2', 'r3', alSegundo(60));   // r1 queda descartado en 60

    expect($s->presentar('r1', alSegundo(180)))->toBe(Presentacion::Reintento)
        ->and($s->presentar('r1', alSegundo(181)))->toBe(Presentacion::Reuso);
});

it('un reintento no descarta a los vigentes ni reinicia la tolerancia', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    $s->renovar('r0', 'r1', alSegundo(0));
    $s->renovar('r0', 'r2', alSegundo(100));
    expect(estadoDelToken($s, 'r1'))->toBe('vigente')
        ->and($s->presentar('r0', alSegundo(121)))->toBe(Presentacion::Reuso);
});

it('un token que la sesion no conoce es desconocido', fn () =>
    expect(sesionParaRenovar()->presentar('otro', alSegundo(0)))->toBe(Presentacion::Desconocido));

it('el hash de la columna vieja cuenta como vigente y al renovar queda usado', function () {
    $s = SesionDeAplicacion::reconstituir(
        IdDeSesion::desde('s-1'),
        IdDePersona::desde('p-8f2b1c40'),
        null,
        alSegundo(-3600),
        alSegundo(30 * 86400),
        null,
        refreshHash: hash('sha256', 'r-viejo'),
    );
    expect($s->presentar('r-viejo', alSegundo(0)))->toBe(Presentacion::Vigente);
    $s->renovar('r-viejo', 'r1', alSegundo(0));
    expect(estadoDelToken($s, 'r-viejo'))->toBe('usado@0')
        ->and($s->presentar('r-viejo', alSegundo(121)))->toBe(Presentacion::Reuso);
});

it('no renueva con un token reusado', function () {
    $s = sesionParaRenovar();
    $s->asociarRefresh('r0', alSegundo(0));
    $s->renovar('r0', 'r1', alSegundo(0));

    expect(fn () => $s->renovar('r0', 'r9', alSegundo(121)))->toThrow(LogicException::class);
});
```

Funciones del archivo, con estos nombres para no chocar con las de otros archivos:
- `sesionParaRenovar()`: arma la sesión con `SesionDeAplicacion::abrir`, iniciada en `T` y que vence 30 días después;
- `alSegundo(int $segundos)`: devuelve `T + $segundos`;
- `estadoDelToken($s, $token)`: busca en `tokensDeRenovacion()` por `TokenDeRenovacion::hashDe($token)` y devuelve `vigente`, `usado@<s>` o `descartado@<s>`, en segundos desde `T`.

- [ ] **Step 2: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Unit/Identidad/RenovacionDeSesionTest.php`
Expected: FAIL — `Class "Identidad\Domain\Sesiones\Presentacion" not found`.

- [ ] **Step 3: Implementar `TokenDeRenovacion`, `Presentacion` y los métodos de `SesionDeAplicacion`** con las firmas de arriba. `IniciarSesionHandler` pasa `$ahora` a `asociarRefresh`; `RenovarSesionHandler` pasa `$this->reloj->ahora()`.

- [ ] **Step 4: Correr el archivo y la suite**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Unit/Identidad/RenovacionDeSesionTest.php` y `composer test`
Expected: PASS en los dos.

- [ ] **Step 5: Commit**

`git commit -m "feat(sesion): la sesión decide si un refresh token es vigente, reintento o reuso"` con los archivos de la tarea.

---

### Task 2: Guardar los tokens y bloquear la sesión al renovar

**Files:**
- Create: `database/migrations/identidad/2026_12_17_000100_crear_tokens_de_renovacion.php`
- Create: `src/Identidad/Infrastructure/Persistence/TokenDeRenovacionRecord.php`
- Modify: `src/Identidad/Infrastructure/Persistence/EloquentSesionRepository.php`
- Modify: `src/Identidad/Domain/Sesiones/SesionRepository.php`
- Modify: `tests/Dobles/SesionesQueSeCierranAlLeerlas.php` (delega el método nuevo)
- Test: `tests/Feature/Identidad/TokensDeRenovacionTest.php`

**Interfaces:**
- Consumes: `TokenDeRenovacion`, `SesionDeAplicacion::reconstituir(…, tokensDeRenovacion:)` y `tokensDeRenovacion()` de la tarea 1.
- Produces:
  - Tabla `identidad.tokens_de_renovacion` (en SQLite, `identidad_tokens_de_renovacion`, con el mismo `tabla()` de las otras migraciones del esquema). Columnas: `hash` string(64), clave primaria; `id_de_sesion` string(40), con índice; `emitido_en` dateTimeTz; `usado_en` dateTimeTz nullable; `descartado_en` dateTimeTz nullable.
  - En `SesionRepository`: `porRefreshHash(string $hash): ?SesionDeAplicacion` cambia de alcance, y se agrega `porRefreshHashParaRenovar(string $hash): ?SesionDeAplicacion`. Las dos buscan primero en la tabla de tokens y, si no está, en `sesiones.refresh_token_hash`. La segunda además toma la fila de la sesión con `lockForUpdate()` **antes** de leer sus tokens (PS11).
  - Las dos cargan **solo** los tokens vigentes de la sesión más el presentado. Una sesión de 30 días junta miles de tokens usados.
  - `save()` y `add()` hacen upsert por `hash` de cada token de la sesión y no borran nunca uno. Las sesiones que se leen por otro camino (`abiertasDe`…) llegan sin tokens y no tocan la tabla.
  - Toda consulta que lleve un hash pasa por `sinValoresEnElError`, también las de `porRefreshHash`.

- [ ] **Step 1: Escribir las pruebas que fallan** en `tests/Feature/Identidad/TokensDeRenovacionTest.php` (con `RefreshDatabase`, sin HTTP; arman la sesión con `SesionDeAplicacion::abrir` y la guardan con el repositorio):

```php
it('el login deja su token registrado como vigente', function () {
    // sesión abierta + asociarRefresh('r0', T) + save
    $fila = TokenDeRenovacionRecord::query()->find(hash('sha256', 'r0'));
    expect($fila)->not->toBeNull()
        ->and($fila->usado_en)->toBeNull()
        ->and($fila->descartado_en)->toBeNull();
});

it('encuentra la sesion por cualquier token registrado, usado o no', function () {
    // r0 → r1 → r2, guardando cada vez
    expect(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'r0'))?->idDeSesion()->value())
        ->toBe($id);
});

it('carga solo los tokens vigentes y el presentado', function () {
    // r0 → r1 → r2 → r3 (r0, r1, r2 usados)
    $s = app(SesionRepository::class)->porRefreshHashParaRenovar(hash('sha256', 'r1'));
    expect(array_map(fn ($t) => $t->hash, $s->tokensDeRenovacion()))
        ->toEqualCanonicalizing([hash('sha256', 'r1'), hash('sha256', 'r3')]);
});

it('encuentra una sesion anterior al cambio por la columna vieja', function () {
    // fila de sesiones con refresh_token_hash = hash('r-viejo') y ningún token en la tabla
    expect(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'r-viejo')))->not->toBeNull();
});

it('si falta la tabla de tokens, el error no lleva el hash', function () {
    Schema::drop('identidad_tokens_de_renovacion');
    $hash = hash('sha256', 'r0');
    try {
        app(SesionRepository::class)->porRefreshHash($hash);
        $this->fail('tenía que fallar');
    } catch (QueryException $e) {
        expect($e->getMessage())->not->toContain($hash);
    }
});
```

- [ ] **Step 2: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Identidad/TokensDeRenovacionTest.php`
Expected: FAIL — `Class "…TokenDeRenovacionRecord" not found` o la tabla no existe.

- [ ] **Step 3: Implementar la migración, `TokenDeRenovacionRecord`** (`TablaConEsquema`, `tablaEn('identidad', 'tokens_de_renovacion')`, clave `hash` string sin incremento, sin timestamps, casts `immutable_datetime`) **y los cambios del repositorio y del puerto**. Las fechas se escriben con `'Y-m-d H:i:s'`, como las de `aFila`. El doble `SesionesQueSeCierranAlLeerlas` delega `porRefreshHashParaRenovar` en la base.

- [ ] **Step 4: Correr el archivo y la suite**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Identidad/TokensDeRenovacionTest.php` y `composer test`
Expected: PASS en los dos.

- [ ] **Step 5: Commit**

`git commit -m "feat(sesion): guardar los refresh tokens de cada sesión y bloquearla al renovar"`.

---

### Task 3: Renovar con la regla, y cerrar por reuso

**Files:**
- Modify: `src/Identidad/Application/Auth/RenovarSesion/RenovarSesionHandler.php`
- Modify: `src/Identidad/Application/Auth/CerrarSesion/CerrarSesionHandler.php` (usa `TokenDeRenovacion::hashDe` en lugar de `hash('sha256', …)`)
- Modify: `tests/Dobles/EmisorFalso.php`
- Create: `tests/Dobles/RelojManual.php`
- Test: `tests/Feature/Identidad/ReusoDelRefreshTest.php`

**Interfaces:**
- Consumes: `presentar`, `renovar`, `cerrar` de la tarea 1, y `porRefreshHashParaRenovar` y `porRefreshHash` de la tarea 2.
- Produces:
  - `RenovarSesionHandler::__construct(SesionRepository, EmisorDeToken, RelojDelSistema, DirectorioDeContactos, LoggerInterface $log)`.
  - La línea de PS7: `$log->warning('Sesión cerrada por reuso del refresh token', ['persona' => <id de persona>, 'sesion' => <id de sesión>])`.
  - `RelojManual implements RelojDelSistema`: `__construct(string $momento)` y `avanzar(int $segundos): void`.
  - `EmisorFalso`:
    - `renovar` devuelve `refresh-2`, `refresh-3`… en cada llamada (el primero sigue siendo `refresh-2`, que la prueba de hoy espera) y anota el token en `public array $renovados`;
    - `public bool $renovacionCaida` → falla con `IDENTIDAD_NO_DISPONIBLE`;
    - `revocar` anota el token en `public array $revocados`, y con `public bool $revocacionCaida` devuelve un fallo.

El handler, en este orden. Toda escritura va después de decidir, para que un fallo de Keycloak no deje nada escrito (PS12):
1. Busca con `porRefreshHashParaRenovar(TokenDeRenovacion::hashDe($token))`. Si no hay sesión o no está abierta, responde `refreshInvalido`.
2. Si es `Reuso`: `cerrar`, `save`, `revocar($token)` ignorando el resultado, la línea de log, y responde `refreshInvalido`. Si es `Desconocido`, responde `refreshInvalido`.
3. Si no hay contexto, cierra como hoy.
4. `emisor->renovar($token)`. Si falla, devuelve ese fallo sin guardar nada.
5. `renovar($token, $nuevo, $ahora)`, `save` y devuelve el token.

- [ ] **Step 1: Escribir las pruebas que fallan** en `tests/Feature/Identidad/ReusoDelRefreshTest.php`.

Su `beforeEach` es el de `RenovarYCerrarTest`, con estos cambios:
- antes del OTP liga `RelojDelSistema` a `$this->reloj = new RelojManual('2026-12-17T12:00:00Z')` y `LoggerInterface` a `$this->log = new LoggerEspia`;
- guarda `$this->r0 = $this->login->json('data.tokens.refreshToken')`.

Las funciones del archivo llegan al caso con `test()`, como las de `IngresoConContrasenaTest`, porque una función global no tiene `$this`:
- `refrescar(string $token)`: hace el `postJson('/v1/auth/refresh')` y devuelve la respuesta;
- `lineasDeReuso()`: filtra `test()->log->registros` por el mensaje de PS7;
- `abiertasDeMonica()`: llama a `abiertasDe(IdDePersona::desde(ReplicaDeEjemplo::MONICA))`.

`RelojManual` es un solo objeto que avanza, y no un `RelojFijo` que se vuelve a ligar: así no importa cuándo el contenedor arma cada handler.

```php
it('renueva varias veces seguidas con el ultimo token', function () {
    refrescar($this->r0)->assertOk();                       // refresh-2
    $this->reloj->avanzar(300); refrescar('refresh-2')->assertOk();
    $this->reloj->avanzar(300); refrescar('refresh-3')->assertOk();
});

it('reusar un token usado hace 3 minutos cierra la sesion, revoca y deja una linea', function () {
    $sesion = abiertasDeMonica()[0]->idDeSesion()->value();
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertStatus(401)->assertJsonPath('error.code', ['REFRESH_TOKEN_INVALIDO']);
    refrescar('refresh-2')->assertStatus(401);

    $registros = json_encode($this->log->registros);
    expect(abiertasDeMonica())->toBe([])
        ->and($this->emisor->revocados)->toBe([$this->r0])
        ->and(lineasDeReuso())->toHaveCount(1)
        ->and(lineasDeReuso()[0]['nivel'])->toBe('warning')
        ->and(lineasDeReuso()[0]['contexto'])->toBe(['persona' => ReplicaDeEjemplo::MONICA, 'sesion' => $sesion])
        ->and($registros)->not->toContain($this->r0)->not->toContain(hash('sha256', $this->r0))
        ->and($registros)->not->toContain('refresh-2')->not->toContain(hash('sha256', 'refresh-2'));
});

it('reintentar dentro de los 2 minutos renueva y deja la sesion abierta', function () {
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(30);
    refrescar($this->r0)->assertOk()->assertJsonPath('data.refreshToken', 'refresh-3');
    expect(abiertasDeMonica())->toHaveCount(1)->and(lineasDeReuso())->toBe([]);
});

it('de dos renovaciones con el mismo token sirve cualquiera, y la otra queda descartada', function (string $elegido, string $otro) {
    refrescar($this->r0)->assertOk();   // refresh-2
    refrescar($this->r0)->assertOk();   // refresh-3
    refrescar($elegido)->assertOk();
    $this->reloj->avanzar(180);
    refrescar($otro)->assertStatus(401);
    expect(abiertasDeMonica())->toBe([]);
})->with([['refresh-2', 'refresh-3'], ['refresh-3', 'refresh-2']]);

it('una sesion anterior al cambio renueva por la columna vieja, y ese token despues cuenta como usado', function () {
    TokenDeRenovacionRecord::query()->delete();
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);
    refrescar($this->r0)->assertStatus(401);
});

it('cada renovacion deja el ultimo token en la columna vieja', function () {
    refrescar($this->r0)->assertOk();
    expect(SesionRecord::query()->sole()->refresh_token_hash)->toBe(hash('sha256', 'refresh-2'));
});

it('cerrar con un token viejo de la sesion la cierra y no cuenta como reuso', function () {
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);
    $this->postJson('/v1/auth/logout', ['refreshToken' => $this->r0], ['Authorization' => 'Bearer token-bueno'])
        ->assertOk()->assertJsonPath('data.sesionCerrada', true);
    expect(lineasDeReuso())->toBe([]);
});

it('un token desconocido no cierra nada', function () {
    refrescar('inventado')->assertStatus(401);
    expect(abiertasDeMonica())->toHaveCount(1);
});

it('si Keycloak no renueva, el token sigue vigente', function () {
    $this->emisor->renovacionCaida = true;
    refrescar($this->r0)->assertJsonPath('error.code', ['IDENTIDAD_NO_DISPONIBLE']);
    $this->emisor->renovacionCaida = false;
    $this->reloj->avanzar(180);
    refrescar($this->r0)->assertOk();
});

// Review Focus 2
it('un token viejo de una sesion cerrada no cuenta como reuso ni revoca', function () {
    refrescar($this->r0)->assertOk();
    $this->postJson('/v1/auth/logout', ['refreshToken' => 'refresh-2'], ['Authorization' => 'Bearer token-bueno'])->assertOk();
    $this->reloj->avanzar(180);
    refrescar($this->r0)->assertStatus(401);
    expect(lineasDeReuso())->toBe([])->and($this->emisor->revocados)->toBe(['refresh-2']);
});

// Review Focus 3
it('con Keycloak caido durante un reuso la sesion queda cerrada igual', function () {
    $this->emisor->revocacionCaida = true;
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);
    refrescar($this->r0)->assertStatus(401)->assertJsonPath('error.code', ['REFRESH_TOKEN_INVALIDO']);
    expect(abiertasDeMonica())->toBe([]);
});

// Review Focus 5
it('un reintento de una persona dada de baja en SAP cierra la sesion', function () {
    refrescar($this->r0)->assertOk();
    ReplicaDeEjemplo::personaDadaDeBaja('p-8f2b1c40');
    $this->reloj->avanzar(30);
    refrescar($this->r0)->assertStatus(401);
    expect(abiertasDeMonica())->toBe([]);
});
```

- [ ] **Step 2: Correrlas y verlas fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Identidad/ReusoDelRefreshTest.php`
Expected: FAIL. Por ejemplo, la de reuso: la sesión sigue abierta y `lineasDeReuso()` está vacía.

- [ ] **Step 3: Implementar el handler, los cambios del logout y los dobles**

- [ ] **Step 4: Correr el archivo, `RenovarYCerrarTest` y la suite**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Identidad/ReusoDelRefreshTest.php tests/Feature/Identidad/RenovarYCerrarTest.php` y `composer test`
Expected: PASS.

- [ ] **Step 5: Commit**

`git commit -m "feat(sesion): un refresh token reusado después de 2 minutos cierra la sesión"`.

---

### Task 4: Los plazos en el realm y lo que queda escrito

**Files:**
- Modify: `docker/keycloak/agropartners-realm.json`, `docker/keycloak/agropartners-realm.produccion.json`
- Modify: `CLAUDE.md`
- Test: `tests/Feature/Identidad/RealmDeKeycloakTest.php`

**Interfaces:**
- Consumes: nada de las tareas anteriores.
- Produces: nada que otra tarea use.

- [ ] **Step 1: Escribir la prueba que falla**

```php
it('los dos realms fijan los plazos de la sesion y dejan apagado el revoke', function (string $archivo) {
    $realm = json_decode((string) file_get_contents(base_path("docker/keycloak/{$archivo}")), true, flags: JSON_THROW_ON_ERROR);

    expect($realm['ssoSessionIdleTimeout'] ?? null)->toBe(604800)
        ->and($realm['ssoSessionMaxLifespan'] ?? null)->toBe(Config::integer('identidad.dias_de_sesion') * 86400)
        ->and($realm['revokeRefreshToken'] ?? null)->toBeFalse();
})->with(['agropartners-realm.json', 'agropartners-realm.produccion.json']);
```

- [ ] **Step 2: Correrla y verla fallar**

Run: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Identidad/RealmDeKeycloakTest.php`
Expected: FAIL — `null` no es `604800`.

- [ ] **Step 3: Agregar `ssoSessionIdleTimeout`, `ssoSessionMaxLifespan` y `revokeRefreshToken` en la raíz de los dos JSON**, con la indentación de cada archivo (4 espacios en producción, 2 en desarrollo). No tocar los clientes.

- [ ] **Step 4: Escribir en `CLAUDE.md`**. Primero commitear aparte el cambio previo de los números de prueba (ver Global Constraints).

En «Contratos que no se negocian», después del párrafo de la audiencia del token, va un punto nuevo:

```markdown
- **La sesión dura 7 días sin uso y 30 como máximo, y eso lo decide Keycloak**
  (`docs/superpowers/specs/2026-12-17-plazos-de-sesion-y-reuso-design.md`).
  El refresh token de la App es el de Keycloak, así que los plazos son
  `ssoSessionIdleTimeout` y `ssoSessionMaxLifespan` del realm, y el máximo es
  igual a `SESION_DIAS`: si cambia uno, cambia el otro (`RealmDeKeycloakTest`).
  **El JSON del realm no cambia un realm que ya existe** (`--import-realm`
  saltea uno que está): en Azure se cambian con `kcadm.sh` desde la consola del
  Container App de Keycloak.
  **Un refresh token usado que vuelve más de 2 minutos después cierra la
  sesión** y la revoca en Keycloak; dentro de esos 2 minutos es un reintento y
  renueva. Cada token de la sesión queda en `identidad.tokens_de_renovacion`,
  solo el hash. `revokeRefreshToken` tiene que quedar **apagado**: el reintento
  le presenta a Keycloak un token ya usado, y prendido, la persona vuelve a
  pedir el código.
```

En «Pendientes conocidos», un punto nuevo:

```markdown
- **Borrar `sesiones.refresh_token_hash`** en una entrega posterior: la
  renovación la sigue escribiendo y leyendo solo para que las sesiones abiertas
  antes del cambio, y una vuelta atrás a la revisión anterior, no saquen a
  nadie.
```

- [ ] **Step 5: Correr la batería completa**

Run: `composer test`, `composer stan`, `composer lint -- --test`
Expected: los tres en verde.

- [ ] **Step 6: Commit**

`git commit -m "docs(sesion): los plazos viven en el realm de Keycloak"` con los dos JSON, `CLAUDE.md` y la prueba.

---

## Después del código (lo hace quien despliega, spec §8)

1. Correr la migración contra Azure **antes del push**, desde la imagen local. La receta es la de la memoria del entorno, la misma de ocultar productos, y la única migración pendiente tiene que ser `2026_12_17_000100_crear_tokens_de_renovacion`.
2. `git push azure main` y `git push origin main`.
3. Con la revisión nueva funcionando, el usuario corre los tres `kcadm.sh` del spec en la consola del Container App de Keycloak.
4. Comprobación a mano con un número de prueba:
   - el `exp` del refresh token que devuelve `/auth/refresh` queda unos 7 días adelante;
   - dos renovaciones con el mismo token dentro del minuto responden las dos.
