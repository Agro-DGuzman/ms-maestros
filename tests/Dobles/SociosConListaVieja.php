<?php

declare(strict_types=1);

namespace Tests\Dobles;

use Core\Contracts\EntityId;
use Core\Domain\AggregateRoot;
use Maestros\Domain\Grupos\IdDeGrupo;
use Maestros\Domain\Socios\Socio;
use Maestros\Domain\Socios\SocioRepository;
use Maestros\Infrastructure\Persistence\EloquentSocioRepository;

/**
 * El repositorio real, salvo que las listas devuelven las copias que se
 * leyeron antes: es lo que tiene en la mano una publicación larga (el resto
 * del grupo, o `eventos:publicar-socios`) cuando otra ingesta escribe a uno
 * de esos socios en el medio. Sirve para reproducir esa carrera sin hilos.
 */
final class SociosConListaVieja implements SocioRepository
{
    /** @param  list<Socio>  $lista */
    public function __construct(private EloquentSocioRepository $real, private array $lista) {}

    public function find(EntityId $id): ?Socio
    {
        return $this->real->find($id);
    }

    public function add(AggregateRoot $agregado): void
    {
        $this->real->add($agregado);
    }

    public function save(AggregateRoot $agregado): void
    {
        $this->real->save($agregado);
    }

    public function conLineaYSinBaja(): array
    {
        return $this->lista;
    }

    public function conLineaYSinBajaDelGrupo(IdDeGrupo $grupo): array
    {
        return array_values(array_filter(
            $this->lista,
            static fn (Socio $socio): bool => $socio->grupo()?->equals($grupo) ?? false,
        ));
    }
}
