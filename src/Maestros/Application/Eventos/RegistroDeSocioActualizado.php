<?php

declare(strict_types=1);

namespace Maestros\Application\Eventos;

use Maestros\Domain\Grupos\GrupoEconomico;
use Maestros\Domain\Socios\Socio;

/**
 * El único camino por el que sale un `maestros.socio.actualizado`: así ningún
 * evento sale sin su sello, y comercial nunca recibe un `ocurridoEn` repetido.
 */
final readonly class RegistroDeSocioActualizado
{
    public function __construct(
        private SellosDePublicacion $sellos,
        private SalidaDeEventos $salida,
    ) {}

    /**
     * Sin línea no hay evento (EM4) y el sello no se toca: ese socio no está
     * en comercial.
     */
    public function registrar(Socio $socio, ?GrupoEconomico $grupo): bool
    {
        if ($socio->lineaDeCredito() === null) {
            return false;
        }

        $codigo = $socio->codigoDeSocio();
        $sello = SelloDePublicacion::siguiente($socio->vigenteDesde(), $this->sellos->ultimoDe($codigo));
        $evento = SocioActualizado::de($socio, $grupo, $sello);
        assert($evento instanceof EventoSaliente);

        $this->salida->registrar($evento);
        $this->sellos->guardar($codigo, $sello);

        return true;
    }
}
