<?php

declare(strict_types=1);

use Core\Contracts\Mediator;
use Core\Results\ResultWithValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maestros\Application\Productos\MostrarProducto\MostrarProducto;
use Maestros\Application\Productos\OcultarProducto\OcultarProducto;
use Maestros\Application\Productos\OcultoCambiado;
use Tests\Soporte\CatalogoDeEjemplo;

uses(RefreshDatabase::class);

beforeEach(function () {
    CatalogoDeEjemplo::sembrar();
});

/** @return list<array<string, mixed>> los sobres de maestros.producto.nuevo que quedaron en el outbox */
function anunciosEnElOutbox(): array
{
    return DB::table('maestros_evento_saliente')->where('tipo', 'maestros.producto.nuevo')
        ->pluck('sobre')->map(fn ($s): array => (array) json_decode((string) $s, true))->values()->all();
}

function mostrarDeNuevo(string $nombre, string $momento = '2026-12-15T15:00:00Z'): OcultoCambiado
{
    $resultado = app(Mediator::class)->send(new MostrarProducto(CatalogoDeEjemplo::idDe($nombre), new DateTimeImmutable($momento)));
    assert($resultado instanceof ResultWithValue);
    $cambiado = $resultado->value();
    assert($cambiado instanceof OcultoCambiado);

    return $cambiado;
}

/** Como lo deja un producto que se ocultó antes de verse nunca: sin la marca de NP12. */
function ocultoSinAnunciar(string $nombre): void
{
    CatalogoDeEjemplo::ocultar($nombre);
    DB::table(CatalogoDeEjemplo::tabla('producto'))->where('nombre', $nombre)->update(['anunciado_el' => null]);
}

// OP7: se anuncia la primera vez que se ve, lo haya hecho visible SAP o el
// back-office, y con el momento de mostrarlo: con la vigencia de SAP,
// ms-comercial lo descartaría por viejo.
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

// OP9: el aviso que ya salió queda en la bandeja de ms-comercial.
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
