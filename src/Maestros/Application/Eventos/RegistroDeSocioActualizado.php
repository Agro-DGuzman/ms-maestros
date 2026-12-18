<?php

declare(strict_types=1);

namespace Maestros\Application\Eventos;

use Maestros\Domain\Grupos\GrupoEconomico;
use Maestros\Domain\Grupos\GrupoRepository;
use Maestros\Domain\Socios\CodigoDeSocio;
use Maestros\Domain\Socios\Socio;
use Maestros\Domain\Socios\SocioRepository;

/**
 * El único camino por el que sale un `maestros.socio.actualizado`: así ningún
 * evento sale sin su sello, y comercial nunca recibe un `ocurridoEn` repetido.
 */
final readonly class RegistroDeSocioActualizado
{
    public function __construct(
        private SellosDePublicacion $sellos,
        private SalidaDeEventos $salida,
        private SocioRepository $socios,
        private GrupoRepository $grupos,
    ) {}

    /**
     * Primero bloquea y después lee el socio: el sello hace que comercial
     * aplique lo último que salió, así que lo que sale tiene que ser lo último
     * guardado. Una copia leída antes del bloqueo podía ser más vieja que el
     * evento anterior (una baja que entró en el medio) y la pisaba.
     *
     * `$grupoLeido` ahorra releer el grupo cuando quien publica ya lo tiene (el
     * resto de un grupo, cientos de socios); vale solo si el socio sigue en él.
     *
     * Sin línea no hay evento (EM4) y el sello no se toca: ese socio no está
     * en comercial.
     */
    public function registrar(CodigoDeSocio $codigo, ?GrupoEconomico $grupoLeido = null): bool
    {
        $ultimo = $this->sellos->ultimoDe($codigo);
        $socio = $this->socios->find($codigo);

        if (! $socio instanceof Socio || $socio->lineaDeCredito() === null) {
            return false;
        }

        $sello = SelloDePublicacion::siguiente($socio->vigenteDesde(), $ultimo);
        $evento = SocioActualizado::de($socio, $this->grupoDe($socio, $grupoLeido), $sello);
        assert($evento instanceof EventoSaliente);

        $this->salida->registrar($evento);
        $this->sellos->guardar($codigo, $sello);

        return true;
    }

    /** Un grupo que no está guardado viaja como `null`, igual que no tener grupo. */
    private function grupoDe(Socio $socio, ?GrupoEconomico $leido): ?GrupoEconomico
    {
        $id = $socio->grupo();

        if ($id === null) {
            return null;
        }

        if ($leido !== null && $leido->idDeGrupo()->equals($id)) {
            return $leido;
        }

        $grupo = $this->grupos->find($id);

        return $grupo instanceof GrupoEconomico ? $grupo : null;
    }
}
