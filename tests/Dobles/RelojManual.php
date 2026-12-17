<?php

declare(strict_types=1);

namespace Tests\Dobles;

use DateTimeImmutable;
use Identidad\Application\Contracts\RelojDelSistema;

/**
 * Un solo reloj que la prueba hace avanzar. Ligar otro RelojFijo en cada paso
 * dependería de cuándo el contenedor arma cada handler.
 */
final class RelojManual implements RelojDelSistema
{
    private DateTimeImmutable $ahora;

    public function __construct(string $momento)
    {
        $this->ahora = new DateTimeImmutable($momento);
    }

    public function ahora(): DateTimeImmutable
    {
        return $this->ahora;
    }

    public function avanzar(int $segundos): void
    {
        $this->ahora = $this->ahora->modify("+{$segundos} seconds");
    }
}
