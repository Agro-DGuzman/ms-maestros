<?php

declare(strict_types=1);

use Identidad\Domain\Sesiones\IdDeSesion;
use Identidad\Domain\Sesiones\Presentacion;
use Identidad\Domain\Sesiones\SesionDeAplicacion;
use Identidad\Domain\Sesiones\TokenDeRenovacion;
use Maestros\Domain\Contactos\IdDePersona;

const MOMENTO_CERO_DE_LA_RENOVACION = '2026-12-17T12:00:00Z';

function alSegundo(int $segundos): DateTimeImmutable
{
    return (new DateTimeImmutable(MOMENTO_CERO_DE_LA_RENOVACION))->modify("{$segundos} seconds");
}

function sesionParaRenovar(): SesionDeAplicacion
{
    return SesionDeAplicacion::abrir(
        IdDeSesion::desde('s-1'),
        IdDePersona::desde('p-8f2b1c40'),
        null,
        alSegundo(0),
        alSegundo(30 * 86400),
    );
}

/** `vigente`, `usado@<s>` o `descartado@<s>`, en segundos desde el momento cero. */
function estadoDelToken(SesionDeAplicacion $sesion, string $refreshToken): string
{
    $cero = new DateTimeImmutable(MOMENTO_CERO_DE_LA_RENOVACION);

    foreach ($sesion->tokensDeRenovacion() as $token) {
        if ($token->hash !== TokenDeRenovacion::hashDe($refreshToken)) {
            continue;
        }

        if ($token->usadoEn !== null) {
            return 'usado@'.($token->usadoEn->getTimestamp() - $cero->getTimestamp());
        }

        if ($token->descartadoEn !== null) {
            return 'descartado@'.($token->descartadoEn->getTimestamp() - $cero->getTimestamp());
        }

        return 'vigente';
    }

    return 'no registrado';
}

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

it('un token que la sesion no conoce es desconocido', function () {
    expect(sesionParaRenovar()->presentar('otro', alSegundo(0)))->toBe(Presentacion::Desconocido);
});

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
