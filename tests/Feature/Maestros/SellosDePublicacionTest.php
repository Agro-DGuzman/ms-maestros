<?php

declare(strict_types=1);

use Core\Contracts\Mediator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maestros\Application\Eventos\SellosDePublicacion;
use Maestros\Application\Ingesta\OperacionDeIngesta;
use Maestros\Application\Ingesta\ReplicarSocio\ReplicarSocio;
use Maestros\Domain\Socios\CodigoDeSocio;
use Tests\Soporte\CuerpoDeIngesta;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->artisan('maestros:importar', ['archivo' => database_path('semillas/maestros-ejemplo.json')]);

    app(Mediator::class)->send(new ReplicarSocio(OperacionDeIngesta::Crear, null, CuerpoDeIngesta::socio(), new DateTimeImmutable('2026-10-05T12:30:00Z')));
});

function selloEnUtc(?DateTimeImmutable $sello): ?string
{
    return $sello?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

it('un socio sin sello devuelve null', function () {
    expect(app(SellosDePublicacion::class)->ultimoDe(CodigoDeSocio::desde('C-900099')))->toBeNull();
});

it('guarda y lee el sello con sus microsegundos', function () {
    $sellos = app(SellosDePublicacion::class);
    $sellos->guardar(CodigoDeSocio::desde('C-900001'), new DateTimeImmutable('2026-10-05T12:00:00.000123Z'));

    expect(selloEnUtc($sellos->ultimoDe(CodigoDeSocio::desde('C-900001'))))->toBe('2026-10-05T12:00:00.000123Z');
});

it('guardar otra vez deja el ultimo', function () {
    $sellos = app(SellosDePublicacion::class);
    $sellos->guardar(CodigoDeSocio::desde('C-900001'), new DateTimeImmutable('2026-10-05T12:00:00.000001Z'));
    $sellos->guardar(CodigoDeSocio::desde('C-900001'), new DateTimeImmutable('2026-10-05T12:00:00.000009Z'));

    expect(selloEnUtc($sellos->ultimoDe(CodigoDeSocio::desde('C-900001'))))->toBe('2026-10-05T12:00:00.000009Z');
});
