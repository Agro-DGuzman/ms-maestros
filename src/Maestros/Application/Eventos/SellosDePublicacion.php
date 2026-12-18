<?php

declare(strict_types=1);

namespace Maestros\Application\Eventos;

use DateTimeImmutable;
use Maestros\Domain\Socios\CodigoDeSocio;

/**
 * El `ocurridoEn` del último `maestros.socio.actualizado` registrado de cada
 * socio (NG1). Se lee y se escribe dentro de la transacción que registra el
 * evento.
 */
interface SellosDePublicacion
{
    /**
     * Bloquea al socio antes de leer: dos publicaciones del mismo socio a la
     * vez (su ingesta y el cambio de grupo que trae otro socio) no pueden
     * sacar el mismo sello, porque comercial descartaría la segunda.
     */
    public function ultimoDe(CodigoDeSocio $socio): ?DateTimeImmutable;

    public function guardar(CodigoDeSocio $socio, DateTimeImmutable $sello): void;
}
