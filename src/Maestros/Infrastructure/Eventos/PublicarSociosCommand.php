<?php

declare(strict_types=1);

namespace Maestros\Infrastructure\Eventos;

use Core\Contracts\Mediator;
use Core\Results\ResultWithValue;
use Illuminate\Console\Command;
use Maestros\Application\Ingesta\PublicarSocios\PublicarSocios;

/**
 * Le manda a ms-comercial la foto de todos sus socios. Se corre a mano: en la
 * puesta en marcha, después de que comercial borre los suyos (paso 3 del 12.3
 * de su guía), y cada vez que haya que republicar, por ejemplo tras un cambio
 * hecho a mano en la base. Se puede repetir porque cada evento sale con un
 * sello posterior al anterior del mismo socio, y comercial no lo descarta.
 */
final class PublicarSociosCommand extends Command
{
    protected $signature = 'eventos:publicar-socios';

    protected $description = 'Pone en el outbox la foto de cada socio con línea y sin baja, con un sello nuevo';

    public function handle(Mediator $mediator): int
    {
        $resultado = $mediator->send(new PublicarSocios);

        $encolados = $resultado instanceof ResultWithValue && $resultado->isSuccess ? $resultado->value() : null;

        if (! is_int($encolados)) {
            $this->error('No se pudo encolar los socios: '.$resultado->error->description);

            return self::FAILURE;
        }

        $this->info("Socios en la cola: {$encolados}.");

        return self::SUCCESS;
    }
}
