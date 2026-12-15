<?php

declare(strict_types=1);

use BackOffice\Domain\Operadores\IdDeOperador;
use BackOffice\Domain\Operadores\Operador;
use BackOffice\Domain\Operadores\Permiso;
use BackOffice\Presentation\Http\SesionDeOperador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Soporte\CatalogoDeEjemplo;

uses(RefreshDatabase::class);

beforeEach(function () {
    CatalogoDeEjemplo::sembrar();
    SesionDeOperador::guardar(new Operador(IdDeOperador::desdeOid('oid-5'), 'Rosa Vaca', 'rosa@agropartners.com.bo', Permiso::todos()));
    $this->gliforte = CatalogoDeEjemplo::idDe('Gliforte 68 SG');
});

/** @return list<object> los asientos de ocultar y mostrar */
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

// OP10: ocultar es una acción aparte; el formulario de descripción y enlaces
// no puede ocultar ni mostrar nada sin querer.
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
