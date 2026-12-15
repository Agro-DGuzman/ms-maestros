<?php

declare(strict_types=1);

namespace Maestros\Application\Productos\OcultarProducto;

use Core\Contracts\Request;
use Core\Contracts\RequiereTransaccion;
use DateTimeImmutable;

/**
 * El momento viene en la petición porque Maestros no puede usar el reloj de
 * Identidad: lo lee el back-office, el mismo que firma el asiento.
 */
final readonly class OcultarProducto implements Request, RequiereTransaccion
{
    public function __construct(
        public int $idProducto,
        public DateTimeImmutable $momento,
    ) {}
}
