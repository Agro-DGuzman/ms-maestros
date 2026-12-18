<?php

declare(strict_types=1);

use Core\Contracts\Mediator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maestros\Application\Ingesta\DarDeBajaSocio\DarDeBajaSocio;
use Maestros\Application\Ingesta\GrupoIngresado;
use Maestros\Application\Ingesta\OperacionDeIngesta;
use Maestros\Application\Ingesta\ReplicarSocio\ReplicarSocio;
use Maestros\Application\Ingesta\SocioIngresado;
use Maestros\Domain\Grupos\IdDeGrupo;
use Maestros\Domain\Socios\CodigoDeSocio;
use Maestros\Domain\Socios\SocioRepository;
use Maestros\Infrastructure\Persistence\EloquentSocioRepository;
use Tests\Dobles\SociosConListaVieja;
use Tests\Soporte\Contrato;
use Tests\Soporte\CuerpoDeIngesta;

/*
 * NG2: cuando cambia lo que se publica de un grupo, sale el evento de cada
 * otro socio del grupo con línea y sin baja. Sin eso, el nombre nuevo llega a
 * comercial solo en el socio que lo trajo.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->artisan('maestros:importar', ['archivo' => database_path('semillas/maestros-ejemplo.json')]);

    crear(CuerpoDeIngesta::socio());
    crear(CuerpoDeIngesta::socio(cardCode: 'C-900002', contactos: []));
    crear(CuerpoDeIngesta::socio(cardCode: 'C-900003', contactos: []));
    app(Mediator::class)->send(new DarDeBajaSocio(CodigoDeSocio::desde('C-900003'), new DateTimeImmutable('2026-10-05T12:10:00Z')));
    crear(CuerpoDeIngesta::socio(cardCode: 'C-900004', contactos: []));
    DB::table('maestros_socios')->where('codigo_de_socio', 'C-900004')->update(['linea_de_credito' => null]);

    vaciarOutbox();
});

function crear(SocioIngresado $socio): void
{
    app(Mediator::class)->send(new ReplicarSocio(OperacionDeIngesta::Crear, null, $socio, new DateTimeImmutable('2026-10-05T12:30:00Z')));
}

function reemplazar(SocioIngresado $socio): void
{
    app(Mediator::class)->send(new ReplicarSocio(OperacionDeIngesta::Reemplazar, $socio->cardCode, $socio, new DateTimeImmutable('2026-10-05T12:30:00Z')));
}

function vaciarOutbox(): void
{
    DB::table('maestros_evento_saliente')->delete();
}

/**
 * Los sobres del outbox por cardCode, validados contra el contrato.
 *
 * @return array<string, array<string, mixed>>
 */
function sobresPorSocio(): array
{
    $sobres = [];

    foreach (DB::table('maestros_evento_saliente')->get() as $fila) {
        $sobre = json_decode((string) $fila->sobre, true, 64, JSON_THROW_ON_ERROR);
        expect(Contrato::diferenciasDeEsquema($sobre, 'eventos-de-dominio-v1.yaml', 'SocioActualizado'))->toBe([]);
        $sobres[$sobre['datos']['cardCode']] = $sobre;
    }

    return $sobres;
}

/**
 * Ordenados: los eventos de una misma ingesta pueden empatar en `creado_en`.
 *
 * @return list<string>
 */
function codigosPublicados(): array
{
    $codigos = array_keys(sobresPorSocio());
    sort($codigos);

    return $codigos;
}

/** @return array<string, mixed> */
function sobreDe(string $cardCode): array
{
    return sobresPorSocio()[$cardCode];
}

it('un nombre nuevo publica a cada otro socio del grupo con linea y sin baja', function () {
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba Renombrado', 'Agroindustrial'), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900001', 'C-900002'])
        ->and(sobreDe('C-900002')['datos']['grupoEconomico']['nombre'])->toBe('Grupo Prueba Renombrado')
        ->and(sobreDe('C-900002')['ocurridoEn'])->toBe('2026-10-05T12:00:00.000002Z');
});

it('un segmento nuevo tambien publica al grupo', function () {
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba', 'Ganadero'), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900001', 'C-900002'])
        ->and(sobreDe('C-900002')['datos']['grupoEconomico']['segmento'])->toBe('Ganadero');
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

it('un segmento vacio, igual al guardado, no publica a nadie mas', function () {
    // El controlador recorta y deja pasar "", y el grupo lo guarda como null:
    // comparar contra el cuerpo crudo republicaba el grupo en cada envío.
    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba', ''), vigenteDesde: '2026-10-05T13:00:00Z'));
    vaciarOutbox();

    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba', ''), vigenteDesde: '2026-10-05T14:00:00Z'));

    expect(codigosPublicados())->toBe(['C-900001']);
});

it('el resto del grupo sale como esta guardado, no como se leyo la lista', function () {
    // La lista se leyó antes de la baja de C-900002; la publicación del grupo
    // llega después. Con la copia vieja y un sello nuevo, comercial le quitaba
    // la baja.
    $lista = app(SocioRepository::class)->conLineaYSinBajaDelGrupo(IdDeGrupo::desde('GRP-900'));
    app(Mediator::class)->send(new DarDeBajaSocio(CodigoDeSocio::desde('C-900002'), new DateTimeImmutable('2026-10-05T12:20:00Z')));
    app()->instance(SocioRepository::class, new SociosConListaVieja(app(EloquentSocioRepository::class), $lista));
    vaciarOutbox();

    reemplazar(CuerpoDeIngesta::socio(grupo: new GrupoIngresado('GRP-900', 'Grupo Prueba Renombrado', 'Agroindustrial'), vigenteDesde: '2026-10-05T13:00:00Z'));

    expect(sobreDe('C-900002')['datos']['deBaja'])->toBeTrue()
        ->and(sobreDe('C-900002')['datos']['grupoEconomico']['nombre'])->toBe('Grupo Prueba Renombrado')
        ->and(sobreDe('C-900002')['ocurridoEn'])->toBe('2026-10-05T12:20:00.000002Z');
});
