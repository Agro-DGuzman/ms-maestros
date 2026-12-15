<?php

declare(strict_types=1);

namespace Maestros\Application\Productos;

/** Lo que hace falta para asentar el cambio: qué producto, cómo quedó y si cambió. */
final readonly class OcultoCambiado
{
    public function __construct(
        public int $idProducto,
        public ?string $itemCode,
        /** Cómo quedó después de la petición. */
        public bool $oculto,
        public bool $cambio,
    ) {}
}
