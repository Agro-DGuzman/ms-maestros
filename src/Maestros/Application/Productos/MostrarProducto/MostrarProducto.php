<?php

declare(strict_types=1);

namespace Maestros\Application\Productos\MostrarProducto;

use Core\Contracts\Request;
use Core\Contracts\RequiereTransaccion;
use DateTimeImmutable;

/**
 * El momento viene en la petición porque Maestros no puede usar el reloj de
 * Identidad. Es también el del anuncio, si mostrarlo lo vuelve visible por
 * primera vez.
 */
final readonly class MostrarProducto implements Request, RequiereTransaccion
{
    public function __construct(
        public int $idProducto,
        public DateTimeImmutable $momento,
    ) {}
}
