<?php

declare(strict_types=1);

namespace Maestros\Domain\Socios;

use Core\Contracts\Repository;
use Maestros\Domain\Grupos\IdDeGrupo;

interface SocioRepository extends Repository
{
    /**
     * Los que ms-comercial tiene que tener: con línea, que deja afuera a la
     * semilla, y sin baja. Inactivos incluidos: comercial no decide quién
     * los ve (EM5).
     *
     * @return list<Socio>
     */
    public function conLineaYSinBaja(): array;

    /**
     * Los mismos, de un grupo: los que tienen que recibir su nombre nuevo
     * cuando cambia (NG2).
     *
     * @return list<Socio>
     */
    public function conLineaYSinBajaDelGrupo(IdDeGrupo $grupo): array;
}
