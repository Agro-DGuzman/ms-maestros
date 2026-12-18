<?php

declare(strict_types=1);

namespace Maestros\Application\Ingesta\PublicarSocios;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Contracts\Transactor;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Maestros\Application\Eventos\RegistroDeSocioActualizado;
use Maestros\Domain\Socios\SocioRepository;

/**
 * Cada corrida le pisa a comercial la foto de todos los socios, con un sello
 * nuevo: sirve para republicar. De la lista se toma solo el código; el socio
 * y su grupo se leen dentro de su transacción, bloqueado, para no publicar
 * una copia que una ingesta cambió mientras la corrida avanzaba.
 */
final readonly class PublicarSociosHandler implements RequestHandler
{
    public function __construct(
        private SocioRepository $socios,
        private RegistroDeSocioActualizado $registro,
        private Transactor $transactor,
    ) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof PublicarSocios);

        $encolados = 0;

        foreach ($this->socios->conLineaYSinBaja() as $socio) {
            $resultado = $this->transactor->transaction(
                fn (): Result => ResultWithValue::of($this->registro->registrar($socio->codigoDeSocio())),
            );

            if ($resultado instanceof ResultWithValue && $resultado->value() === true) {
                $encolados++;
            }
        }

        return ResultWithValue::of($encolados);
    }
}
