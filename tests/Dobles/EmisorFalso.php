<?php

declare(strict_types=1);

namespace Tests\Dobles;

use Core\Results\Error;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Identidad\Application\Contracts\EmisorDeToken;
use Identidad\Application\Contracts\TokenEmitido;
use Maestros\Domain\Contactos\IdDePersona;

final class EmisorFalso implements EmisorDeToken
{
    public bool $caido = false;

    public bool $renovacionCaida = false;

    public bool $revocacionCaida = false;

    /** @var list<string> */
    public array $pedidos = [];

    /** @var list<string> los refresh tokens con los que se pidió renovar */
    public array $renovados = [];

    /** @var list<string> */
    public array $revocados = [];

    public function emitirPara(IdDePersona $persona, string $contrasena): ResultWithValue
    {
        $this->pedidos[] = $persona->value();

        if ($this->caido) {
            return ResultWithValue::failure(self::noDisponible());
        }

        return ResultWithValue::of(new TokenEmitido('jwt-de-prueba', 'refresh-de-prueba', 900));
    }

    /** Cada renovación da otro refresh: `refresh-2`, `refresh-3`… */
    public function renovar(string $refreshToken): ResultWithValue
    {
        if ($this->renovacionCaida) {
            return ResultWithValue::failure(self::noDisponible());
        }

        $this->renovados[] = $refreshToken;

        return ResultWithValue::of(new TokenEmitido('jwt-2', 'refresh-'.(count($this->renovados) + 1), 900));
    }

    public function revocar(string $refreshToken): Result
    {
        $this->revocados[] = $refreshToken;

        return $this->revocacionCaida ? Result::failure(self::noDisponible()) : Result::success();
    }

    private static function noDisponible(): Error
    {
        return Error::problem('IDENTIDAD_NO_DISPONIBLE', 'El proveedor de identidad no responde');
    }
}
