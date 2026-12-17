<?php

declare(strict_types=1);

use Identidad\Domain\Sesiones\IdDeSesion;
use Identidad\Domain\Sesiones\SesionDeAplicacion;
use Identidad\Domain\Sesiones\SesionRepository;
use Identidad\Infrastructure\Persistence\SesionRecord;
use Identidad\Infrastructure\Persistence\TokenDeRenovacionRecord;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Maestros\Domain\Contactos\IdDePersona;

uses(RefreshDatabase::class);

/**
 * Abre una sesión con el primer token y la renueva con cada uno de los
 * siguientes, guardándola cada vez, como hace la App.
 */
function sesionConCadena(string ...$tokens): SesionDeAplicacion
{
    $repo = app(SesionRepository::class);
    $momento = new DateTimeImmutable('2026-12-17T12:00:00Z');
    $sesion = SesionDeAplicacion::abrir(
        IdDeSesion::desde('s-cadena'),
        IdDePersona::desde('n-59170741828'),
        null,
        $momento,
        $momento->modify('+30 days'),
    );
    $sesion->asociarRefresh($tokens[0], $momento);
    $repo->save($sesion);

    for ($i = 1; $i < count($tokens); $i++) {
        $momento = $momento->modify('+5 minutes');
        $sesion = $repo->porRefreshHashParaRenovar(hash('sha256', $tokens[$i - 1]));
        assert($sesion instanceof SesionDeAplicacion);
        $sesion->renovar($tokens[$i - 1], $tokens[$i], $momento);
        $repo->save($sesion);
    }

    return $sesion;
}

it('el login deja su token registrado como vigente', function () {
    sesionConCadena('r0');

    $fila = TokenDeRenovacionRecord::query()->find(hash('sha256', 'r0'));

    expect($fila)->not->toBeNull()
        ->and($fila?->id_de_sesion)->toBe('s-cadena')
        ->and($fila?->usado_en)->toBeNull()
        ->and($fila?->descartado_en)->toBeNull();
});

it('encuentra la sesion por cualquier token registrado, usado o no', function () {
    sesionConCadena('r0', 'r1', 'r2');

    expect(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'r0'))?->idDeSesion()->value())->toBe('s-cadena')
        ->and(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'r2'))?->idDeSesion()->value())->toBe('s-cadena');
});

it('guarda que un token se uso', function () {
    sesionConCadena('r0', 'r1');

    expect(TokenDeRenovacionRecord::query()->find(hash('sha256', 'r0'))?->usado_en)->not->toBeNull()
        ->and(TokenDeRenovacionRecord::query()->find(hash('sha256', 'r1'))?->usado_en)->toBeNull();
});

it('carga solo los tokens vigentes y el presentado', function () {
    sesionConCadena('r0', 'r1', 'r2', 'r3');

    $sesion = app(SesionRepository::class)->porRefreshHashParaRenovar(hash('sha256', 'r1'));

    expect(array_map(fn ($t) => $t->hash, $sesion?->tokensDeRenovacion() ?? []))
        ->toEqualCanonicalizing([hash('sha256', 'r1'), hash('sha256', 'r3')]);
});

it('encuentra una sesion anterior al cambio por la columna vieja', function () {
    SesionRecord::query()->create([
        'id_de_sesion' => 's-vieja',
        'id_de_persona' => 'n-59170741828',
        'refresh_token_hash' => hash('sha256', 'r-viejo'),
        'iniciada_en' => '2026-12-17 12:00:00',
        'expira_en' => '2027-01-16 12:00:00',
    ]);

    expect(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'r-viejo'))?->idDeSesion()->value())->toBe('s-vieja')
        ->and(app(SesionRepository::class)->porRefreshHashParaRenovar(hash('sha256', 'r-viejo'))?->idDeSesion()->value())->toBe('s-vieja');
});

it('no encuentra nada con un hash que nadie tiene', function () {
    sesionConCadena('r0');

    expect(app(SesionRepository::class)->porRefreshHash(hash('sha256', 'inventado')))->toBeNull();
});

it('si falta la tabla de tokens, el error no lleva el hash', function () {
    // Es lo que pasaría en Azure con la revisión nueva y la migración olvidada.
    Schema::drop('identidad_tokens_de_renovacion');
    $hash = hash('sha256', 'r0');

    try {
        app(SesionRepository::class)->porRefreshHash($hash);
        $this->fail('Tenía que fallar sin la tabla');
    } catch (QueryException $e) {
        expect($e->getMessage())->not->toContain($hash);
    }
});
