<?php

declare(strict_types=1);

namespace BackOffice\Application\Catalogo\CambiarOculto;

use BackOffice\Domain\Catalogo\CambioDeCatalogo;
use BackOffice\Domain\Catalogo\RegistroDeCambiosDelCatalogo;
use Core\Contracts\Mediator;
use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Identidad\Application\Contracts\RelojDelSistema;
use Maestros\Application\Productos\MostrarProducto\MostrarProducto;
use Maestros\Application\Productos\OcultarProducto\OcultarProducto;
use Maestros\Application\Productos\OcultoCambiado;

/**
 * El back-office no sabe ocultar productos: despacha el caso de uso de
 * Maestros y asienta lo que cambió, igual que `ActualizarDescripcionHandler`.
 * Lee la hora una sola vez, así el asiento y el anuncio dicen el mismo momento.
 */
final readonly class CambiarOcultoHandler implements RequestHandler
{
    public function __construct(
        private Mediator $mediator,
        private RegistroDeCambiosDelCatalogo $registro,
        private RelojDelSistema $reloj,
    ) {}

    /** El valor es 1 si cambió, y 0 si ya estaba así. */
    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof CambiarOculto);

        $momento = $this->reloj->ahora();

        $resultado = $this->mediator->send($peticion->oculto
            ? new OcultarProducto($peticion->idProducto, $momento)
            : new MostrarProducto($peticion->idProducto, $momento));

        if ($resultado->isFailure()) {
            return $resultado;
        }

        assert($resultado instanceof ResultWithValue);
        $cambiado = $resultado->value();
        assert($cambiado instanceof OcultoCambiado);

        if (! $cambiado->cambio) {
            return ResultWithValue::of(0);
        }

        $this->registro->asentar(CambioDeCatalogo::nuevo(
            operador: $peticion->operador,
            idProducto: $cambiado->idProducto,
            itemCode: $cambiado->itemCode,
            campo: 'oculto',
            anterior: $cambiado->oculto ? 'no' : 'sí',
            nuevo: $cambiado->oculto ? 'sí' : 'no',
            direccionIp: $peticion->direccionIp,
            ocurrioEl: $momento,
        ));

        return ResultWithValue::of(1);
    }
}
