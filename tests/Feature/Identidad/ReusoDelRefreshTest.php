<?php

declare(strict_types=1);

use Identidad\Application\Contracts\BovedaDeContrasenas;
use Identidad\Application\Contracts\EmisorDeToken;
use Identidad\Application\Contracts\EnviadorDeDesafio;
use Identidad\Application\Contracts\RelojDelSistema;
use Identidad\Application\Contracts\VerificadorDeToken;
use Identidad\Domain\Sesiones\SesionDeAplicacion;
use Identidad\Domain\Sesiones\SesionRepository;
use Identidad\Infrastructure\Persistence\SesionRecord;
use Identidad\Infrastructure\Persistence\TokenDeRenovacionRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use Maestros\Domain\Contactos\IdDePersona;
use Psr\Log\LoggerInterface;
use Tests\Dobles\EmisorFalso;
use Tests\Dobles\EnviadorQueRecuerda;
use Tests\Dobles\LoggerEspia;
use Tests\Dobles\RelojManual;
use Tests\Dobles\VerificadorFalso;
use Tests\Soporte\ReplicaDeEjemplo;

uses(RefreshDatabase::class);

const LINEA_DE_REUSO = 'Sesión cerrada por reuso del refresh token';
const CABECERAS_DEL_LOGOUT_TRAS_REUSO = ['Authorization' => 'Bearer token-bueno'];

beforeEach(function () {
    $this->artisan('maestros:importar', ['archivo' => database_path('semillas/maestros-ejemplo.json')]);

    $this->reloj = new RelojManual('2026-12-17T12:00:00Z');
    $this->log = new LoggerEspia;
    $this->emisor = new EmisorFalso;
    $this->enviador = new EnviadorQueRecuerda;
    $this->app->instance(RelojDelSistema::class, $this->reloj);
    $this->app->instance(LoggerInterface::class, $this->log);
    $this->app->instance(EmisorDeToken::class, $this->emisor);
    $this->app->instance(EnviadorDeDesafio::class, $this->enviador);
    $this->app->instance(VerificadorDeToken::class, new VerificadorFalso(ReplicaDeEjemplo::MONICA));

    app(BovedaDeContrasenas::class)->guardar(IdDePersona::desde(ReplicaDeEjemplo::MONICA), 'la-contrasena');

    $id = (string) $this->postJson('/v1/auth/otp', ['telefono' => '70741828'])->json('data.otpId');
    $login = $this->postJson('/v1/auth/login', [
        'otpId' => $id,
        'codigo' => $this->enviador->ultimoCodigo,
        'dispositivo' => ['instalacionId' => '3f1c9a20-8d44-4b6e-9d21-6a7f0c4b18ee', 'plataforma' => 'android'],
    ])->assertOk();

    $this->r0 = (string) $login->json('data.tokens.refreshToken');
});

/** @return TestResponse<JsonResponse> */
function refrescar(string $token): TestResponse
{
    return test()->postJson('/v1/auth/refresh', ['refreshToken' => $token]);
}

/** @return list<array{nivel: string, mensaje: string, contexto: array<array-key, mixed>}> */
function lineasDeReuso(): array
{
    return array_values(array_filter(
        test()->log->registros,
        fn (array $r): bool => $r['mensaje'] === LINEA_DE_REUSO,
    ));
}

/** @return list<SesionDeAplicacion> */
function abiertasDeMonica(): array
{
    return app(SesionRepository::class)->abiertasDe(IdDePersona::desde(ReplicaDeEjemplo::MONICA));
}

it('renueva varias veces seguidas con el ultimo token', function () {
    refrescar($this->r0)->assertOk()->assertJsonPath('data.refreshToken', 'refresh-2');
    $this->reloj->avanzar(300);
    refrescar('refresh-2')->assertOk()->assertJsonPath('data.refreshToken', 'refresh-3');
    $this->reloj->avanzar(300);
    refrescar('refresh-3')->assertOk()->assertJsonPath('data.refreshToken', 'refresh-4');
});

it('reusar un token usado hace 3 minutos cierra la sesion, revoca y deja una linea', function () {
    $sesion = abiertasDeMonica()[0]->idDeSesion()->value();
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertStatus(401)->assertJsonPath('error.code', ['REFRESH_TOKEN_INVALIDO']);
    refrescar('refresh-2')->assertStatus(401);

    $registros = (string) json_encode($this->log->registros);

    expect(abiertasDeMonica())->toBe([])
        ->and($this->emisor->revocados)->toBe([$this->r0])
        ->and(lineasDeReuso())->toHaveCount(1)
        ->and(lineasDeReuso()[0]['nivel'])->toBe('warning')
        ->and(lineasDeReuso()[0]['contexto'])->toBe(['persona' => ReplicaDeEjemplo::MONICA, 'sesion' => $sesion])
        ->and($registros)->not->toContain($this->r0)
        ->and($registros)->not->toContain(hash('sha256', $this->r0))
        ->and($registros)->not->toContain('refresh-2')
        ->and($registros)->not->toContain(hash('sha256', 'refresh-2'));
});

it('reintentar dentro de los 2 minutos renueva y deja la sesion abierta', function () {
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(30);

    refrescar($this->r0)->assertOk()->assertJsonPath('data.refreshToken', 'refresh-3');

    expect(abiertasDeMonica())->toHaveCount(1)
        ->and(lineasDeReuso())->toBe([]);
});

it('de dos renovaciones con el mismo token sirve cualquiera, y la otra queda descartada', function (string $elegido, string $otro) {
    refrescar($this->r0)->assertOk()->assertJsonPath('data.refreshToken', 'refresh-2');
    refrescar($this->r0)->assertOk()->assertJsonPath('data.refreshToken', 'refresh-3');

    refrescar($elegido)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($otro)->assertStatus(401);
    expect(abiertasDeMonica())->toBe([]);
})->with([
    'sirve la primera' => ['refresh-2', 'refresh-3'],
    'sirve la segunda' => ['refresh-3', 'refresh-2'],
]);

it('una sesion anterior al cambio renueva por la columna vieja, y ese token despues cuenta como usado', function () {
    TokenDeRenovacionRecord::query()->delete();

    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertStatus(401);
    expect(abiertasDeMonica())->toBe([]);
});

it('cada renovacion deja el ultimo token en la columna vieja', function () {
    refrescar($this->r0)->assertOk();

    expect(SesionRecord::query()->sole()->refresh_token_hash)->toBe(hash('sha256', 'refresh-2'));
});

it('cerrar con un token viejo de la sesion la cierra y no cuenta como reuso', function () {
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);

    $this->postJson('/v1/auth/logout', ['refreshToken' => $this->r0], CABECERAS_DEL_LOGOUT_TRAS_REUSO)
        ->assertOk()
        ->assertJsonPath('data.sesionCerrada', true);

    expect(abiertasDeMonica())->toBe([])
        ->and(lineasDeReuso())->toBe([]);
});

it('un token desconocido no cierra nada', function () {
    refrescar('inventado')->assertStatus(401)->assertJsonPath('error.code', ['REFRESH_TOKEN_INVALIDO']);

    expect(abiertasDeMonica())->toHaveCount(1)
        ->and(lineasDeReuso())->toBe([]);
});

it('si Keycloak no renueva, el token sigue vigente', function () {
    $this->emisor->renovacionCaida = true;
    refrescar($this->r0)->assertJsonPath('error.code', ['IDENTIDAD_NO_DISPONIBLE']);

    $this->emisor->renovacionCaida = false;
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertOk();
});

it('un token viejo de una sesion cerrada no cuenta como reuso ni revoca', function () {
    refrescar($this->r0)->assertOk();
    $this->postJson('/v1/auth/logout', ['refreshToken' => 'refresh-2'], CABECERAS_DEL_LOGOUT_TRAS_REUSO)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertStatus(401);

    expect(lineasDeReuso())->toBe([])
        ->and($this->emisor->revocados)->toBe(['refresh-2']);
});

it('con Keycloak caido durante un reuso la sesion queda cerrada igual', function () {
    $this->emisor->revocacionCaida = true;
    refrescar($this->r0)->assertOk();
    $this->reloj->avanzar(180);

    refrescar($this->r0)->assertStatus(401)->assertJsonPath('error.code', ['REFRESH_TOKEN_INVALIDO']);

    expect(abiertasDeMonica())->toBe([]);
});

it('un reintento de una persona dada de baja en SAP cierra la sesion', function () {
    refrescar($this->r0)->assertOk();
    ReplicaDeEjemplo::personaDadaDeBaja('p-8f2b1c40');
    $this->reloj->avanzar(30);

    refrescar($this->r0)->assertStatus(401);

    expect(abiertasDeMonica())->toBe([]);
});

/**
 * El contexto de cada renovación rechazada. El reuso no está acá: tiene su línea.
 *
 * @return list<array<array-key, mixed>>
 */
function renovacionesRechazadas(): array
{
    return array_values(array_map(
        static fn (array $r): array => $r['contexto'],
        array_filter(test()->log->registros, static fn (array $r): bool => $r['mensaje'] === 'Renovación rechazada' && $r['nivel'] === 'warning'),
    ));
}

it('un token desconocido queda en el log sin el token', function () {
    refrescar('inventado')->assertStatus(401);

    $registros = (string) json_encode($this->log->registros);

    expect(renovacionesRechazadas())->toBe([['motivo' => 'token desconocido']])
        ->and($registros)->not->toContain('inventado')
        ->and($registros)->not->toContain(hash('sha256', 'inventado'));
});

it('el rechazo de una sesion conocida dice el motivo, la persona y la sesion', function (Closure $preparar, array $motivo) {
    $sesion = abiertasDeMonica()[0]->idDeSesion()->value();
    $preparar->call($this);

    refrescar($this->r0);

    $registros = (string) json_encode($this->log->registros);

    expect(renovacionesRechazadas())->toBe([[...$motivo, 'persona' => ReplicaDeEjemplo::MONICA, 'sesion' => $sesion]])
        ->and($registros)->not->toContain($this->r0)
        ->and($registros)->not->toContain(hash('sha256', $this->r0));
})->with([
    'cerrada' => [
        fn () => $this->postJson('/v1/auth/logout', ['refreshToken' => $this->r0], CABECERAS_DEL_LOGOUT_TRAS_REUSO)->assertOk(),
        ['motivo' => 'sesión cerrada'],
    ],
    'pasada la duracion maxima' => [
        fn () => $this->reloj->avanzar(31 * 86400),
        ['motivo' => 'sesión vencida'],
    ],
    'dada de baja en SAP' => [
        fn () => ReplicaDeEjemplo::personaDadaDeBaja('p-8f2b1c40'),
        ['motivo' => 'la persona ya no entra a la App'],
    ],
    'Keycloak no la renueva' => [
        fn () => $this->emisor->renovacionCaida = true,
        ['motivo' => 'Keycloak no la renovó', 'error' => 'IDENTIDAD_NO_DISPONIBLE'],
    ],
]);

it('una renovacion que anda no deja rechazos en el log', function () {
    refrescar($this->r0)->assertOk();

    expect(renovacionesRechazadas())->toBe([]);
});
