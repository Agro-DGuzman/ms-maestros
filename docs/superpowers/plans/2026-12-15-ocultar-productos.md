# Ocultar productos — plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que el área oculte un producto de la App desde su ficha en el back-office, y lo vuelva a mostrar, sin que ningún envío de SAP lo cambie.

**Architecture:** Una columna `oculto_el` en `maestros.producto`, que la ingesta nunca nombra, y un `whereNull` más en `VisibilidadDeProductos`, la única definición de lo que la App ve. Dos peticiones de Maestros (`OcultarProducto`, `MostrarProducto`) que despacha un handler del back-office (`CambiarOculto`), el que además asienta el cambio. Volver a mostrar anuncia el producto si nunca se anunció, en la misma transacción.

**Tech Stack:** PHP 8.4, Laravel 13, Pest 5, SQL Server en Azure y SQLite en memoria en las pruebas.

**Spec:** `docs/superpowers/specs/2026-12-15-ocultar-productos-design.md`. Las decisiones OP1–OP14 se citan por número.

## Global Constraints

- `declare(strict_types=1);` en todo archivo de `src/` y de `database/`.
- El código de andamiaje va en inglés y el de negocio en español. Los comentarios y los mensajes de commit van en español y explican el porqué, no el qué.
- Maestros no referencia `Identidad\`: los handlers de Maestros **no** usan `RelojDelSistema`. El momento llega como dato de la petición.
- `Domain/` y `Application/` no conocen Eloquent ni Laravel.
- Ningún código de la ingesta (`EloquentReplicaDeProductos::replicar`, `::darDeBaja`, `ProductoIngresado`) nombra `oculto_el` (OP1).
- Los contratos (`contrato/*.yaml`) no se editan.
- Cada archivo de prueba tiene que poder correr solo. Las funciones globales de Pest tienen que tener nombres únicos en toda la batería. No se llama desde un archivo a una función declarada en otro.
- Antes de cada commit: `php vendor/bin/pest`, `php vendor/bin/phpstan analyse --memory-limit=1G` y `php vendor/bin/pint --test`, los tres en verde.
- Si `php` no está en el PATH de la shell, anteponé `C:\Users\dguzman\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.NTS.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe`.
- `/docs` está en el `.gitignore`: los archivos de `docs/` se agregan con `git add -f`.
- Todo commit termina con la línea `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **Dos clics seguidos en «Volver a mostrar»**, o dos operadores a la vez: un solo anuncio y un solo asiento. → Tarea 3, `mostrarlo dos veces anuncia una sola vez`. Tarea 4, `repetir la accion no asienta nada`.
2. **Volver a mostrar un producto sin código de artículo**: no anuncia y no falla, porque `anunciarSiEsNuevo` pide un `string`. → Tarea 3, `volver a mostrar uno sin codigo no anuncia ni falla`.
3. **Guardar la descripción o los enlaces de un producto oculto**: sigue oculto (OP10). → Tarea 4, `guardar descripcion y enlaces no cambia lo oculto`.
4. **Una categoría con todos sus productos visibles ocultos**: sale de `/categorias`, y filtrar por ella responde 200 con la lista vacía, no 404 (OP3). → Tarea 1, `una categoria con todos sus visibles ocultos sale de categorias`.
5. **Una baja de SAP y un alta posterior de un producto oculto**: sigue oculto, porque `replicar` limpia `dado_de_baja_el` pero no toca `oculto_el`. → Tarea 1, `ningun envio de SAP muestra un producto oculto`.

---

### Task 1: La columna y la regla de visibilidad

**Files:**
- Modify: `database/sql/maestros-productos.sql`, para agregar el bloque al final, después del de `anunciado_el`.
- Create: `database/migrations/maestros/2026_12_15_000100_ocultar_productos.php`
- Modify: `src/Maestros/Infrastructure/Persistence/VisibilidadDeProductos.php`
- Modify: `tests/Soporte/CatalogoDeEjemplo.php`
- Test: `tests/Feature/Maestros/ProductosTest.php`
- Test: `tests/Feature/Ingesta/RutasDeIngestaDeProductosTest.php`

**Interfaces:**
- Produces: la columna `oculto_el` (`DATETIMEOFFSET NULL` en SQL Server, `dateTimeTz` nullable en SQLite). Nula quiere decir «no oculto».
- Produces: `CatalogoDeEjemplo::ocultar(string $nombre): void`. Pone `oculto_el = '2026-12-15 12:00:00'` en el producto con ese nombre y, si no existe, lanza `RuntimeException`, igual que `idDe`.

- [ ] **Step 1: Write the failing tests**

En `ProductosTest.php`:

```php
it('un producto oculto no aparece en el listado ni en la busqueda', function () {
    CatalogoDeEjemplo::ocultar('Gliforte 68 SG');

    expect(codigosListados('/v1/productos'))->toBe(['A-0219', 'S-0101'])
        ->and(codigosListados('/v1/productos?buscar=gliforte'))->toBe([]);
});

it('el detalle y los documentos de un producto oculto responden 404', function (string $url) {
    CatalogoDeEjemplo::ocultar('Gliforte 68 SG');

    $this->getJson($url, CON_SESION)->assertStatus(404)->assertJsonPath('error.code', ['RECURSO_NO_ENCONTRADO']);
})->with(['/v1/productos/A-0142', '/v1/productos/A-0142/documentos']);

it('una categoria con todos sus visibles ocultos sale de categorias', function () {
    CatalogoDeEjemplo::ocultar('Sorgo Jisunú 101');

    expect(array_column($this->getJson('/v1/categorias', CON_SESION)->json('data.items'), 'codigo'))->toBe(['herbicidas'])
        ->and(codigosListados('/v1/productos?categoria=semillas'))->toBe([]);
});
```

En `RutasDeIngestaDeProductosTest.php`:

```php
it('ningun envio de SAP muestra un producto oculto', function () {
    CatalogoDeEjemplo::ocultar('Gliforte 68 SG');

    reemplazarProductoPorIngesta('A-0142', ['itemCode' => 'A-0142', 'vigenteDesde' => '2026-10-17T12:00:00Z'])->assertStatus(200);
    darDeBajaProductoPorIngesta('A-0142')->assertStatus(204);
    crearProductoPorIngesta(['itemCode' => 'A-0142', 'vigenteDesde' => now()->addMinute()->toIso8601ZuluString()])->assertStatus(201);

    expect(columnasDelProducto('A-0142')['oculto_el'])->not->toBeNull()
        ->and(columnasDelProducto('A-0142')['dado_de_baja_el'])->toBeNull();
});

it('la ingesta no anuncia un producto oculto aunque SAP lo active', function () {
    crearProductoPorIngesta(['itemCode' => 'N-0001', 'nombre' => 'NUEVO 1 L', 'activo' => false])->assertStatus(201);
    CatalogoDeEjemplo::ocultar('NUEVO 1 L');

    reemplazarProductoPorIngesta('N-0001', ['itemCode' => 'N-0001', 'nombre' => 'NUEVO 1 L', 'activo' => true, 'vigenteDesde' => '2026-10-17T12:00:00Z'])
        ->assertStatus(200);

    expect(productosAnunciados())->toBe([])
        ->and(columnasDelProducto('N-0001')['anunciado_el'])->toBeNull();
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php vendor/bin/pest tests/Feature/Maestros/ProductosTest.php tests/Feature/Ingesta/RutasDeIngestaDeProductosTest.php`
Expected: FAIL. `CatalogoDeEjemplo::ocultar` todavía no existe.

- [ ] **Step 3: Add the column**

En `maestros-productos.sql`, al final, un bloque con el mismo formato que el de `anunciado_el`:
- un encabezado `/* ---------- Lo que el área oculta de la App --- */`;
- un comentario que diga por qué: es del back-office y la ingesta nunca la nombra, así que ningún envío de SAP la limpia; nula es visible;
- `IF COL_LENGTH('maestros.producto', 'oculto_el') IS NULL ALTER TABLE maestros.producto ADD oculto_el DATETIMEOFFSET NULL;` seguido de `GO`.

La migración copia la forma de `2026_11_16_000300_anunciar_productos_nuevos.php`, pero sin marcar datos:
- con `sqlsrv`, corre los lotes de `LotesDeScript::de('maestros-productos.sql')`;
- con SQLite, `Schema::table('maestros_producto', …)` agrega `dateTimeTz('oculto_el')->nullable()`;
- `down()` borra la columna en los dos motores.

- [ ] **Step 4: Add the rule and the seed helper**

En `VisibilidadDeProductos::consulta()`, agregá `->whereNull('p.oculto_el')` después de `whereNull('p.dado_de_baja_el')`. El docblock suma «y no oculto» a la regla.

Agregá `CatalogoDeEjemplo::ocultar(string $nombre): void`, con el valor que fija la sección Interfaces. Su docblock dice que simula lo que hace el back-office.

- [ ] **Step 5: Run the tests to verify they pass**

Run: `php vendor/bin/pest tests/Feature/Maestros/ProductosTest.php tests/Feature/Ingesta/RutasDeIngestaDeProductosTest.php`
Expected: PASS, todas las pruebas, también las que ya existían.

- [ ] **Step 6: Commit**

```bash
git add -- database/sql/maestros-productos.sql database/migrations/maestros/2026_12_15_000100_ocultar_productos.php src/Maestros/Infrastructure/Persistence/VisibilidadDeProductos.php tests/Soporte/CatalogoDeEjemplo.php tests/Feature/Maestros/ProductosTest.php tests/Feature/Ingesta/RutasDeIngestaDeProductosTest.php
git commit -m "feat(productos): un producto oculto no es visible para la App"
```

---

### Task 2: Lo que el back-office lee y escribe del catálogo

**Files:**
- Modify: `src/Maestros/Application/Productos/ProductoAdministrable.php`
- Modify: `src/Maestros/Application/Productos/FiltroDeEnlaces.php`
- Modify: `src/Maestros/Application/Productos/CatalogoAdministrable.php`
- Modify: `src/Maestros/Infrastructure/Persistence/EloquentCatalogoAdministrable.php`
- Test: `tests/Unit/Maestros/ProductoAdministrableTest.php`
- Test: `tests/Feature/Maestros/CatalogoAdministrableTest.php`

**Interfaces:**
- Consumes: la columna `oculto_el` (Tarea 1).
- Produces:
  - `ProductoAdministrable`: un parámetro nuevo **al final** del constructor, `public ?DateTimeImmutable $ocultoEl = null`. Así las llamadas posicionales que ya existen siguen andando.
  - `ProductoAdministrable::estaOculto(): bool`.
  - `ProductoAdministrable::porQueNoSeVe(): ?string`. Si el producto está oculto, empieza con `'Está oculto.'`. Si además hay un motivo de SAP, va después, separado por un espacio: `'Está oculto. Está inactivo en SAP.'`. `visibleEnApp()` no cambia.
  - `FiltroDeEnlaces::Ocultos`, con el valor `'ocultos'`.
  - `CatalogoAdministrable::ocultar(int $id, DateTimeImmutable $momento): bool`. Devuelve `true` solo si esta llamada lo ocultó.
  - `CatalogoAdministrable::mostrar(int $id): bool`. Devuelve `true` solo si esta llamada lo volvió a mostrar.

- [ ] **Step 1: Write the failing tests**

En `ProductoAdministrableTest.php`:

```php
it('oculto va primero y se suma al motivo de SAP', function (bool $activo, bool $deSap, ?string $motivo) {
    $p = new ProductoAdministrable(1, 'A-1', 'X', 'Herbicidas', $activo, false, $deSap, null,
        new EnlacesDeProducto(null, null, null, null), new DateTimeImmutable('2026-12-15T12:00:00Z'));

    expect($p->estaOculto())->toBeTrue()
        ->and($p->visibleEnApp())->toBeFalse()
        ->and($p->porQueNoSeVe())->toBe($motivo);
})->with([
    'solo oculto' => [true, true, 'Está oculto.'],
    'oculto e inactivo en SAP' => [false, true, 'Está oculto. Está inactivo en SAP.'],
]);
```

En `CatalogoAdministrableTest.php`:

```php
it('ocultar y mostrar dicen si cambiaron algo', function () {
    $id = CatalogoDeEjemplo::idDe('Gliforte 68 SG');
    $momento = new DateTimeImmutable('2026-12-15T15:30:00Z');

    expect($this->catalogo->ocultar($id, $momento))->toBeTrue()
        ->and($this->catalogo->ocultar($id, $momento))->toBeFalse()
        ->and($this->catalogo->buscar($id)?->ocultoEl?->format('Y-m-d H:i'))->toBe('2026-12-15 15:30')
        ->and($this->catalogo->mostrar($id))->toBeTrue()
        ->and($this->catalogo->mostrar($id))->toBeFalse()
        ->and($this->catalogo->buscar($id)?->estaOculto())->toBeFalse();
});

it('el filtro de ocultos lista solo los ocultos', function () {
    $this->catalogo->ocultar(CatalogoDeEjemplo::idDe('Gliforte 68 SG'), new DateTimeImmutable('2026-12-15T15:30:00Z'));

    expect(nombresDe($this->catalogo->listar(null, FiltroDeEnlaces::Ocultos)))->toBe(['Gliforte 68 SG']);
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php vendor/bin/pest tests/Unit/Maestros/ProductoAdministrableTest.php tests/Feature/Maestros/CatalogoAdministrableTest.php`
Expected: FAIL. Falla el constructor con 10 argumentos, y no existen `ocultar` ni `FiltroDeEnlaces::Ocultos`.

- [ ] **Step 3: Implement**

- **`ProductoAdministrable`:** agregá `ocultoEl`, `estaOculto()` y la nueva forma de `porQueNoSeVe()`. El motivo de SAP sigue siendo el primero del `match` actual. Actualizá el docblock: devuelve el motivo propio del área y el primero de SAP.
- **`FiltroDeEnlaces`:** el caso nuevo `Ocultos = 'ocultos'`, con un docblock que diga que no es un filtro de enlaces pero vive acá porque es el filtro de la lista.
- **`CatalogoAdministrable`:** las dos firmas nuevas. El docblock dice que la escritura es condicional, así dos operadores a la vez no asientan dos veces.
- **`EloquentCatalogoAdministrable`:**
  - `consulta()` suma `'p.oculto_el'` al select;
  - `aProducto()` lo lee con `new DateTimeImmutable($valor)` cuando es un string no vacío, como `fecha()` en `EloquentReplicaDeProductos`;
  - `listar()` resuelve `FiltroDeEnlaces::Ocultos` con `whereNotNull('p.oculto_el')`;
  - `ocultar()` hace `update(['oculto_el' => self::enUtc($momento), 'actualizado_en' => now()])`, filtrado por `id_producto` y `whereNull('oculto_el')`, y devuelve si la cantidad de filas tocadas es `1`;
  - `mostrar()` hace lo mismo con `whereNotNull('oculto_el')` y pone `oculto_el` en `null`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php vendor/bin/pest tests/Unit/Maestros/ProductoAdministrableTest.php tests/Feature/Maestros/CatalogoAdministrableTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add -- src/Maestros/Application/Productos/ProductoAdministrable.php src/Maestros/Application/Productos/FiltroDeEnlaces.php src/Maestros/Application/Productos/CatalogoAdministrable.php src/Maestros/Infrastructure/Persistence/EloquentCatalogoAdministrable.php tests/Unit/Maestros/ProductoAdministrableTest.php tests/Feature/Maestros/CatalogoAdministrableTest.php
git commit -m "feat(productos): el catálogo administrable sabe ocultar y mostrar"
```

---

### Task 3: Ocultar y volver a mostrar en Maestros, con el anuncio

**Files:**
- Create: `src/Maestros/Application/Productos/OcultoCambiado.php`
- Create: `src/Maestros/Application/Productos/OcultarProducto/OcultarProducto.php`
- Create: `src/Maestros/Application/Productos/OcultarProducto/OcultarProductoHandler.php`
- Create: `src/Maestros/Application/Productos/MostrarProducto/MostrarProducto.php`
- Create: `src/Maestros/Application/Productos/MostrarProducto/MostrarProductoHandler.php`
- Modify: `app/Providers/CoreServiceProvider.php`, para sumar los dos pares a `HANDLERS`.
- Test: `tests/Feature/Maestros/OcultarProductoTest.php`

**Interfaces:**
- Consumes: `CatalogoAdministrable::buscar`, `::ocultar` y `::mostrar` (Tarea 2). `ReplicaDeProductos::anunciarSiEsNuevo(string $itemCode, DateTimeImmutable $momento): ?ProductoAnunciado`. `SalidaDeEventos::registrar(EventoSaliente)`. `ProductoNuevo::de(ProductoAnunciado, DateTimeImmutable): EventoSaliente`.
- Produces:
  - `final readonly class OcultoCambiado(public int $idProducto, public ?string $itemCode, public bool $oculto, public bool $cambio)`. `$oculto` es el estado después de la petición.
  - `final readonly class OcultarProducto(public int $idProducto, public DateTimeImmutable $momento) implements Request, RequiereTransaccion`.
  - `final readonly class MostrarProducto(public int $idProducto, public DateTimeImmutable $momento) implements Request, RequiereTransaccion`.
  - Los dos handlers devuelven `ResultWithValue<OcultoCambiado>`. Si el id no existe, devuelven `Error::notFound('PRODUCTO_NO_ENCONTRADO', 'No existe el producto {id}', $id)`, igual que `CambiarDescripcionDeProductoHandler`.

- [ ] **Step 1: Write the failing tests**

En `OcultarProductoTest.php`, con `RefreshDatabase` y `CatalogoDeEjemplo::sembrar()` en el `beforeEach`. Las funciones globales de este archivo tienen nombres propios:

```php
function anunciosEnElOutbox(): array
{
    return DB::table('maestros_evento_saliente')->where('tipo', 'maestros.producto.nuevo')
        ->pluck('sobre')->map(fn ($s): array => (array) json_decode((string) $s, true))->all();
}

function mostrarDeNuevo(string $nombre, string $momento = '2026-12-15T15:00:00Z'): OcultoCambiado
{
    $resultado = app(Mediator::class)->send(new MostrarProducto(CatalogoDeEjemplo::idDe($nombre), new DateTimeImmutable($momento)));
    assert($resultado instanceof ResultWithValue);

    return $resultado->value();
}

/** Como lo deja un producto que se ocultó antes de verse nunca: sin la marca de NP12. */
function ocultoSinAnunciar(string $nombre): void
{
    CatalogoDeEjemplo::ocultar($nombre);
    DB::table(CatalogoDeEjemplo::tabla('producto'))->where('nombre', $nombre)->update(['anunciado_el' => null]);
}

it('volver a mostrar uno que nunca se anuncio lo anuncia en ese momento', function () {
    ocultoSinAnunciar('Gliforte 68 SG');

    expect(mostrarDeNuevo('Gliforte 68 SG')->cambio)->toBeTrue()
        ->and(anunciosEnElOutbox())->toHaveCount(1)
        ->and(anunciosEnElOutbox()[0]['ocurridoEn'])->toBe('2026-12-15T15:00:00.000000Z')
        ->and(anunciosEnElOutbox()[0]['datos']['itemCode'])->toBe('A-0142')
        ->and((string) DB::table(CatalogoDeEjemplo::tabla('producto'))->where('codigo_articulo', 'A-0142')->value('anunciado_el'))
        ->toStartWith('2026-12-15 15:00:00');
});

it('mostrarlo dos veces anuncia una sola vez', function () {
    ocultoSinAnunciar('Gliforte 68 SG');
    mostrarDeNuevo('Gliforte 68 SG');

    expect(mostrarDeNuevo('Gliforte 68 SG')->cambio)->toBeFalse()
        ->and(anunciosEnElOutbox())->toHaveCount(1);
});

it('volver a mostrar uno ya anunciado no lo anuncia', function () {
    CatalogoDeEjemplo::ocultar('Gliforte 68 SG');

    expect(mostrarDeNuevo('Gliforte 68 SG')->cambio)->toBeTrue()
        ->and(anunciosEnElOutbox())->toBe([]);
});

it('volver a mostrar uno que sigue sin verse no lo anuncia', function () {
    ocultoSinAnunciar('Sin categoría todavía');
    mostrarDeNuevo('Sin categoría todavía');

    expect(anunciosEnElOutbox())->toBe([])
        ->and(DB::table(CatalogoDeEjemplo::tabla('producto'))->where('nombre', 'Sin categoría todavía')->value('anunciado_el'))->toBeNull();
});

it('volver a mostrar uno sin codigo no anuncia ni falla', function () {
    ocultoSinAnunciar('Sin código SAP todavía');

    expect(mostrarDeNuevo('Sin código SAP todavía')->cambio)->toBeTrue()
        ->and(anunciosEnElOutbox())->toBe([]);
});

it('ocultar no publica eventos', function () {
    $resultado = app(Mediator::class)->send(new OcultarProducto(CatalogoDeEjemplo::idDe('Gliforte 68 SG'), new DateTimeImmutable('2026-12-15T15:00:00Z')));

    expect($resultado->isFailure())->toBeFalse()
        ->and(DB::table('maestros_evento_saliente')->count())->toBe(0);
});

it('un id que no existe es PRODUCTO_NO_ENCONTRADO', function (string $clase) {
    $resultado = app(Mediator::class)->send(new $clase(999999, new DateTimeImmutable('2026-12-15T15:00:00Z')));

    expect($resultado->isFailure())->toBeTrue()
        ->and($resultado->error->code)->toBe('PRODUCTO_NO_ENCONTRADO');
})->with([OcultarProducto::class, MostrarProducto::class]);
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php vendor/bin/pest tests/Feature/Maestros/OcultarProductoTest.php`
Expected: FAIL. Las clases `MostrarProducto` y `OcultarProducto` todavía no existen.

- [ ] **Step 3: Implement**

- **`OcultarProductoHandler`:** recibe `CatalogoAdministrable`. Hace `buscar`; si no lo encuentra, falla con `PRODUCTO_NO_ENCONTRADO`. Si lo encuentra, `ocultar($id, $momento)` y devuelve `OcultoCambiado($id, $itemCode, true, $cambio)`.
- **`MostrarProductoHandler`:** recibe `CatalogoAdministrable`, `ReplicaDeProductos` y `SalidaDeEventos`. Hace `buscar`, que falla igual que el otro, y después `mostrar($id)`. Si cambió y el producto tiene `itemCode`, llama a `anunciarSiEsNuevo($itemCode, $momento)`, y si eso devuelve un producto, registra `ProductoNuevo::de($anunciado, $momento)`. Devuelve `OcultoCambiado($id, $itemCode, false, $cambio)`. El comentario del porqué cita OP7: el momento de mostrar es el `ocurridoEn`, porque con la vigencia de SAP ms-comercial descartaría el aviso.
- **Las dos peticiones:** llevan un docblock que diga que el momento es dato de la petición porque Maestros no puede usar el reloj de Identidad.
- **`CoreServiceProvider::HANDLERS`:** sumá `OcultarProducto::class => OcultarProductoHandler::class` y `MostrarProducto::class => MostrarProductoHandler::class`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php vendor/bin/pest tests/Feature/Maestros/OcultarProductoTest.php tests/Architecture`
Expected: PASS, incluidas las reglas de arquitectura.

- [ ] **Step 5: Commit**

```bash
git add -- src/Maestros/Application/Productos/OcultoCambiado.php src/Maestros/Application/Productos/OcultarProducto src/Maestros/Application/Productos/MostrarProducto app/Providers/CoreServiceProvider.php tests/Feature/Maestros/OcultarProductoTest.php
git commit -m "feat(productos): volver a mostrar anuncia el producto si nunca se anunció"
```

---

### Task 4: El back-office: botón, registro, filtro y marca

**Files:**
- Create: `src/BackOffice/Application/Catalogo/CambiarOculto/CambiarOculto.php`
- Create: `src/BackOffice/Application/Catalogo/CambiarOculto/CambiarOcultoHandler.php`
- Modify: `app/Providers/CoreServiceProvider.php`
- Modify: `src/BackOffice/Presentation/Http/ProductosController.php`
- Modify: `src/BackOffice/Presentation/Http/routes.php`
- Modify: `src/BackOffice/Presentation/Views/producto.blade.php`
- Modify: `src/BackOffice/Presentation/Views/productos.blade.php`
- Test: `tests/Feature/BackOffice/OcultarProductosTest.php`

**Interfaces:**
- Consumes: `OcultarProducto`, `MostrarProducto` y `OcultoCambiado` (Tarea 3). `ProductoAdministrable::estaOculto()`, `->ocultoEl` y `FiltroDeEnlaces::Ocultos` (Tarea 2).
- Produces:
  - `final readonly class CambiarOculto(public int $idProducto, public bool $oculto, public Operador $operador, public string $direccionIp) implements Request, RequiereTransaccion`. Su handler devuelve `ResultWithValue<int>`: `1` si cambió y `0` si no, igual que `ActualizarDescripcionHandler`.
  - Las rutas `POST /admin/productos/{id}/ocultar`, con nombre `admin.producto.ocultar`, y `POST /admin/productos/{id}/mostrar`, con nombre `admin.producto.mostrar`. Las dos llevan `whereNumber('id')` y van dentro del grupo `backoffice.permiso:catalogo`.
  - El asiento: `campo` = `'oculto'`, y `anterior`/`nuevo` = `'no'`/`'sí'` al ocultar o `'sí'`/`'no'` al mostrar (OP13).
  - Los mensajes flash: `'Se ocultó en la App.'`, `'Se volvió a mostrar en la App.'` y `'No había cambios.'`.

- [ ] **Step 1: Write the failing tests**

`OcultarProductosTest.php` usa el mismo `beforeEach` que `PantallaDeProductosTest`: `CatalogoDeEjemplo::sembrar()`, la operadora «Rosa Vaca» con `Permiso::todos()` y `$this->gliforte`. Este archivo **no** usa `formularioDeGliforte()` ni `asientos()`, que están declaradas en otro archivo.

```php
function asientosDeOculto(): array
{
    return DB::table('backoffice_cambios_de_catalogo')->where('campo', 'oculto')->orderBy('ocurrio_el')->get()->all();
}

function ocultoEl(int $id): mixed
{
    return DB::table(CatalogoDeEjemplo::tabla('producto'))->where('id_producto', $id)->value('oculto_el');
}

it('ocultar lo saca de la App, lo avisa y lo asienta', function () {
    $this->post("/admin/productos/{$this->gliforte}/ocultar")
        ->assertRedirect("/admin/productos/{$this->gliforte}")
        ->assertSessionHas('aviso', 'Se ocultó en la App.');

    $asiento = asientosDeOculto()[0];
    expect($asiento->valor_anterior)->toBe('no')->and($asiento->valor_nuevo)->toBe('sí')->and($asiento->operador)->toBe('Rosa Vaca');

    $this->get("/admin/productos/{$this->gliforte}")
        ->assertSee('No se ve en la App: Está oculto.')
        ->assertSee('Volver a mostrar')
        ->assertSee('Oculto en la App');
});

it('repetir la accion no asienta nada', function () {
    $this->post("/admin/productos/{$this->gliforte}/ocultar");
    $this->post("/admin/productos/{$this->gliforte}/ocultar")->assertSessionHas('aviso', 'No había cambios.');

    expect(asientosDeOculto())->toHaveCount(1);
});

it('volver a mostrar lo devuelve y lo asienta', function () {
    $this->post("/admin/productos/{$this->gliforte}/ocultar");
    $this->post("/admin/productos/{$this->gliforte}/mostrar")->assertSessionHas('aviso', 'Se volvió a mostrar en la App.');

    // Los dos asientos pueden caer en el mismo segundo: se buscan por valor, no por orden.
    expect(asientosDeOculto())->toHaveCount(2)
        ->and(array_column(asientosDeOculto(), 'valor_nuevo'))->toEqualCanonicalizing(['sí', 'no']);
    $this->get("/admin/productos/{$this->gliforte}")->assertSee('Se ve en la App')->assertSee('Ocultar en la App');
});

it('la lista filtra los ocultos y los marca', function () {
    $this->post("/admin/productos/{$this->gliforte}/ocultar");

    $this->get('/admin/productos?filtro=ocultos')->assertSee('Gliforte 68 SG')->assertDontSee('Atrazina 90 WG');
    $this->get('/admin/productos')->assertSee('title="Está oculto."', false);
});

it('un oculto inactivo en SAP muestra los dos motivos', function () {
    DB::table(CatalogoDeEjemplo::tabla('producto'))->where('id_producto', $this->gliforte)->update(['activo' => false, 'origen_esquema' => 'AGRO_P6']);
    $this->post("/admin/productos/{$this->gliforte}/ocultar");

    $this->get("/admin/productos/{$this->gliforte}")->assertSee('Está oculto. Está inactivo en SAP.');
});

it('guardar descripcion y enlaces no cambia lo oculto', function () {
    $this->post("/admin/productos/{$this->gliforte}/ocultar");

    $this->post("/admin/productos/{$this->gliforte}", [
        'descripcion' => 'Otra',
        'imagen_url' => 'https://cdn.agropartners.com.bo/productos/A-0142.webp',
        'ficha_tecnica_url' => '', 'hoja_seguridad_url' => '', 'registro_sanitario_url' => '',
    ])->assertRedirect("/admin/productos/{$this->gliforte}");

    expect(ocultoEl($this->gliforte))->not->toBeNull();
});

it('sin el permiso de catalogo responde 403 y no asienta', function () {
    SesionDeOperador::guardar(new Operador(IdDeOperador::desdeOid('oid-6'), 'Luis Paz', 'luis@agropartners.com.bo', [Permiso::Accesos]));

    $this->post("/admin/productos/{$this->gliforte}/ocultar")->assertStatus(403);
    $this->post("/admin/productos/{$this->gliforte}/mostrar")->assertStatus(403);

    expect(asientosDeOculto())->toBe([])->and(ocultoEl($this->gliforte))->toBeNull();
});

it('un id que no existe es 404', function () {
    $this->post('/admin/productos/999999/ocultar')->assertNotFound();
    $this->post('/admin/productos/abc/mostrar')->assertNotFound();
});
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php vendor/bin/pest tests/Feature/BackOffice/OcultarProductosTest.php`
Expected: FAIL. Las rutas todavía no existen.

- [ ] **Step 3: Implement the request and its handler**

`CambiarOcultoHandler` recibe `Mediator`, `RegistroDeCambiosDelCatalogo` y `RelojDelSistema`, como `ActualizarDescripcionHandler`.
- Lee `$momento = $this->reloj->ahora()` una sola vez.
- Despacha `OcultarProducto` o `MostrarProducto` con ese momento. Si falla, devuelve el fallo tal cual.
- Si no cambió, devuelve `0`.
- Si cambió, asienta `CambioDeCatalogo::nuevo(...)` con `campo: 'oculto'`, los valores de OP13 y `ocurrioEl: $momento`, y devuelve `1`.

Registrá `CambiarOculto::class => CambiarOcultoHandler::class` en `HANDLERS`.

- [ ] **Step 4: Implement the controller and the routes**

`ProductosController` suma `ocultar(Request $pedido, int $id): RedirectResponse` y `mostrar(Request $pedido, int $id): RedirectResponse`. Los dos delegan en un privado, `cambiarOculto(Request $pedido, int $id, bool $oculto): RedirectResponse`:
- empieza con `productoOAbortar($id)`, que da el 404;
- despacha `CambiarOculto` con `$this->operador()` y `(string) $pedido->ip()`;
- redirige a `admin.producto` con `error` si falla, o con `aviso` usando los textos de la sección Interfaces.

`routes.php` suma las dos rutas de la sección Interfaces, y el comentario del encabezado pasa de «Nueve rutas» a «Once rutas».

- [ ] **Step 5: Implement the views**

- **`producto.blade.php`:**
  - debajo del párrafo de código, categoría y visibilidad, un formulario `POST` aparte, con `@csrf`;
  - si `estaOculto()`: el texto «Oculto desde {{ ocultoEl->format('d/m/Y H:i') }} UTC» y el botón «Volver a mostrar», que va a `admin.producto.mostrar`;
  - si no: el botón «Ocultar en la App», que va a `admin.producto.ocultar`;
  - en el historial, `campo === 'oculto'` se muestra como «Oculto en la App».
- **`productos.blade.php`:**
  - el `<select>` suma `<option value="ocultos">Ocultos</option>`;
  - en la columna «Se ve en la App», después del «No», agregá ` · Oculto` cuando `estaOculto()`.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `php vendor/bin/pest tests/Feature/BackOffice`
Expected: PASS, también `PantallaDeProductosTest` y `PermisosTest`.

- [ ] **Step 7: Commit**

```bash
git add -- src/BackOffice/Application/Catalogo/CambiarOculto app/Providers/CoreServiceProvider.php src/BackOffice/Presentation/Http/ProductosController.php src/BackOffice/Presentation/Http/routes.php src/BackOffice/Presentation/Views/producto.blade.php src/BackOffice/Presentation/Views/productos.blade.php tests/Feature/BackOffice/OcultarProductosTest.php
git commit -m "feat(backoffice): ocultar y volver a mostrar un producto desde su ficha"
```

---

### Task 5: Lo que queda escrito, y la batería entera

**Files:**
- Modify: `CLAUDE.md`
- Modify: `docs/superpowers/specs/2026-11-10-notificaciones-push-design.md`
- Modify: `src/Maestros/Application/Productos/CatalogoDeProductos.php`, solo el comentario.
- Modify: `database/sql/maestros-productos.sql`, solo los comentarios de las líneas 25-27 y 78.
- Modify: `tests/Soporte/CatalogoDeEjemplo.php`, solo el docblock de la clase.

- [ ] **Step 1: Update the docs**

- **`CLAUDE.md`**, en «El catálogo de productos»:
  - «Para la App un producto existe solo si está activo, sin baja, tiene `codigo_articulo` (…) y tiene categoría» suma «y no está oculto».
  - El párrafo «La descripción y los cuatro enlaces del catálogo los administra el back-office» suma que **ocultar** también es del back-office (`oculto_el`), que la ingesta nunca la nombra, que volver a mostrar anuncia el producto si nunca se anunció, y que el diseño está en `docs/superpowers/specs/2026-12-15-ocultar-productos-design.md`.
- **El spec de push:** en la celda «Por qué» de NP11, agregá *(Corregida el 15/12: la visibilidad ya no cambia solo por la ingesta; volver a mostrar desde el back-office también anuncia. Ver OP7 de `2026-12-15-ocultar-productos-design.md`.)*
- **`CatalogoDeProductos.php` y `maestros-productos.sql`:** los comentarios que enumeran la regla de visibilidad, y el de la línea 78 que dice «Dar de baja es poner 0», pasan a remitir a `VisibilidadDeProductos`, que es la única definición, en lugar de repetirla.
- **`CatalogoDeEjemplo`:** el docblock dice «tres que no, cada uno oculto por una razón distinta». Cambialo a «cada uno afuera por una razón distinta». En el glosario, «oculto» es ahora una de esas razones.

- [ ] **Step 2: Run the whole battery**

Run: `php vendor/bin/pest`
Expected: PASS, sin pruebas saltadas.

Run: `php vendor/bin/phpstan analyse --memory-limit=1G`
Expected: `[OK] No errors`.

Run: `php vendor/bin/pint --test`
Expected: sin archivos para corregir.

- [ ] **Step 3: Commit**

```bash
git add -- CLAUDE.md src/Maestros/Application/Productos/CatalogoDeProductos.php database/sql/maestros-productos.sql tests/Soporte/CatalogoDeEjemplo.php
git add -f -- docs/superpowers/specs/2026-11-10-notificaciones-push-design.md
git commit -m "docs(catalogo): ocultar productos queda escrito donde se lee la regla"
```

---

## Después del plan: el despliegue (lo hace el usuario)

Este plan no despliega. Según el spec, §8:

1. Correr la migración contra Azure desde la imagen local, **antes del push**. Hace falta `.env.azure`, que no está en esta máquina.
2. `git push azure main` y `git push origin main`.
3. Ocultar a mano, desde la ficha, los productos que hoy se ven y no deberían (OP14).
