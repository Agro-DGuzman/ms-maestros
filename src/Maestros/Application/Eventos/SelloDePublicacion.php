<?php

declare(strict_types=1);

namespace Maestros\Application\Eventos;

use DateTimeImmutable;
use DateTimeZone;

/**
 * El `ocurridoEn` de cada `maestros.socio.actualizado` (NG1). ms-comercial
 * reemplaza un socio solo con un `ocurridoEn` estrictamente mayor, y descarta
 * sin error uno igual: por eso nunca sale una vigencia tal cual, sino un
 * microsegundo después de lo último publicado de ese socio. Una revisión
 * vieja que publicó la vigencia sin conocer el sello queda cubierta igual.
 */
final class SelloDePublicacion
{
    /** Sin sello, lo último publicado fue la vigencia guardada. */
    public static function siguiente(DateTimeImmutable $vigencia, ?DateTimeImmutable $sello): DateTimeImmutable
    {
        $ultimo = $sello !== null && $sello > $vigencia ? $sello : $vigencia;

        return $ultimo->setTimezone(new DateTimeZone('UTC'))->modify('+1 microsecond');
    }
}
