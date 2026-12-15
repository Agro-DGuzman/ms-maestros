<?php

declare(strict_types=1);

namespace Maestros\Application\Productos\OcultarProducto;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\Error;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Maestros\Application\Productos\CatalogoAdministrable;
use Maestros\Application\Productos\OcultoCambiado;
use Maestros\Application\Productos\ProductoAdministrable;

/**
 * Ocultar es una decisión del back-office que ningún envío de SAP cambia
 * (OP1), y no publica nada: el aviso que ya salió queda en la bandeja (OP9).
 */
final readonly class OcultarProductoHandler implements RequestHandler
{
    public function __construct(private CatalogoAdministrable $catalogo) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof OcultarProducto);

        $producto = $this->catalogo->buscar($peticion->idProducto);

        if (! $producto instanceof ProductoAdministrable) {
            return ResultWithValue::failure(
                Error::notFound('PRODUCTO_NO_ENCONTRADO', 'No existe el producto {id}', $peticion->idProducto),
            );
        }

        $cambio = $this->catalogo->ocultar($producto->id, $peticion->momento);

        return ResultWithValue::of(new OcultoCambiado($producto->id, $producto->itemCode, true, $cambio));
    }
}
