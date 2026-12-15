<?php

declare(strict_types=1);

namespace Maestros\Application\Productos\MostrarProducto;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\Error;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Maestros\Application\Eventos\ProductoNuevo;
use Maestros\Application\Eventos\SalidaDeEventos;
use Maestros\Application\Ingesta\ReplicaDeProductos;
use Maestros\Application\Productos\CatalogoAdministrable;
use Maestros\Application\Productos\OcultoCambiado;
use Maestros\Application\Productos\ProductoAdministrable;

/**
 * Volver a mostrar puede hacer visible por primera vez un producto que nunca
 * se anunció, y entonces se anuncia acá, en la misma transacción (OP7). Si no,
 * quedaría visible sin anunciar y lo anunciaría el próximo envío de SAP, quizá
 * semanas después.
 */
final readonly class MostrarProductoHandler implements RequestHandler
{
    public function __construct(
        private CatalogoAdministrable $catalogo,
        private ReplicaDeProductos $replica,
        private SalidaDeEventos $salida,
    ) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof MostrarProducto);

        $producto = $this->catalogo->buscar($peticion->idProducto);

        if (! $producto instanceof ProductoAdministrable) {
            return ResultWithValue::failure(
                Error::notFound('PRODUCTO_NO_ENCONTRADO', 'No existe el producto {id}', $peticion->idProducto),
            );
        }

        $cambio = $this->catalogo->mostrar($producto->id);

        if ($cambio && $producto->itemCode !== null) {
            $anunciado = $this->replica->anunciarSiEsNuevo($producto->itemCode, $peticion->momento);

            // El momento de mostrarlo y no la vigencia de SAP: ms-comercial
            // solo anuncia lo de los últimos 7 días, y descartaría el aviso.
            if ($anunciado !== null) {
                $this->salida->registrar(ProductoNuevo::de($anunciado, $peticion->momento));
            }
        }

        return ResultWithValue::of(new OcultoCambiado($producto->id, $producto->itemCode, false, $cambio));
    }
}
