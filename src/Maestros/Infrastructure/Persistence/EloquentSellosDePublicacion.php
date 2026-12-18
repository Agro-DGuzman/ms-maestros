<?php

declare(strict_types=1);

namespace Maestros\Infrastructure\Persistence;

use App\Persistence\InstanteUtc;
use DateTimeImmutable;
use Maestros\Application\Eventos\SellosDePublicacion;
use Maestros\Domain\Socios\CodigoDeSocio;

final class EloquentSellosDePublicacion implements SellosDePublicacion
{
    public function ultimoDe(CodigoDeSocio $socio): ?DateTimeImmutable
    {
        // Se bloquea la fila del socio y no la del sello: la del sello puede no
        // existir todavía, y una fila que no existe no se puede bloquear.
        SocioRecord::query()->whereKey($socio->value())->lockForUpdate()->first();

        $sello = SelloDePublicacionRecord::query()->find($socio->value());

        return $sello instanceof SelloDePublicacionRecord ? InstanteUtc::leido($sello->publicado_hasta) : null;
    }

    public function guardar(CodigoDeSocio $socio, DateTimeImmutable $sello): void
    {
        SelloDePublicacionRecord::query()->updateOrCreate(
            ['codigo_de_socio' => $socio->value()],
            ['publicado_hasta' => InstanteUtc::paraGuardar($sello)],
        );
    }
}
