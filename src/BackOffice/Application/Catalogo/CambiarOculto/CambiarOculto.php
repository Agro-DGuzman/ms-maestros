<?php

declare(strict_types=1);

namespace BackOffice\Application\Catalogo\CambiarOculto;

use BackOffice\Domain\Operadores\Operador;
use Core\Contracts\Request;
use Core\Contracts\RequiereTransaccion;

/**
 * Transaccional: ocultar o mostrar, el anuncio que eso pueda disparar y su
 * asiento se confirman juntos, o ninguno.
 */
final readonly class CambiarOculto implements Request, RequiereTransaccion
{
    public function __construct(
        public int $idProducto,
        /** true oculta; false vuelve a mostrar. */
        public bool $oculto,
        public Operador $operador,
        public string $direccionIp,
    ) {}
}
