<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

/*
 * El refresh token de la App es el de Keycloak, así que cuánto dura una sesión
 * lo decide el realm. La duración máxima tiene que ser la misma que nuestra
 * tabla de sesiones: si cambia una y no la otra, la que corta antes gana.
 */
it('los dos realms fijan los plazos de la sesion y dejan apagado el revoke', function (string $archivo) {
    $realm = json_decode((string) file_get_contents(base_path("docker/keycloak/{$archivo}")), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($realm));

    expect($realm['ssoSessionIdleTimeout'] ?? null)->toBe(604800)
        ->and($realm['ssoSessionMaxLifespan'] ?? null)->toBe(Config::integer('identidad.dias_de_sesion') * 86400)
        ->and($realm['revokeRefreshToken'] ?? null)->toBeFalse();
})->with(['agropartners-realm.json', 'agropartners-realm.produccion.json']);
