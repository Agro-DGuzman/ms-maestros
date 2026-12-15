<?php

declare(strict_types=1);

namespace Maestros\Application\Productos;

use DateTimeImmutable;

/**
 * Un producto tal como lo ve quien administra el catálogo: también los que la
 * App todavía no muestra, y por qué no los muestra.
 */
final readonly class ProductoAdministrable
{
    public function __construct(
        public int $id,
        public ?string $itemCode,
        public string $nombre,
        /** El nombre de la categoría; null si falta o apunta a una que no existe. */
        public ?string $categoria,
        public bool $activo,
        public bool $dadoDeBaja,
        /** `origen_esquema` no vacío: lo que nunca llegó de SAP lo cargó la web. */
        public bool $llegoDeSap,
        /** La carga el back-office; SAP no la manda (P5). */
        public ?string $descripcion,
        public EnlacesDeProducto $enlaces,
        /** Desde cuándo el área lo ocultó de la App; null si no está oculto. Al final, para no mover a los demás. */
        public ?DateTimeImmutable $ocultoEl = null,
    ) {}

    public function estaOculto(): bool
    {
        return $this->ocultoEl !== null;
    }

    /**
     * La misma regla que `VisibilidadDeProductos`, dicha en palabras: la
     * decisión del área si lo ocultó, y además el primer motivo de SAP que lo
     * deja afuera. Los dos juntos y no uno en lugar del otro: si SAP lo
     * reactiva, el área tiene que saber que sigue oculto por ella (OP11).
     *
     * Solo nombra a SAP cuando el producto llegó de SAP: la baja también la
     * puede poner el comando de la transición, y un producto de la web que
     * está inactivo nunca pasó por SAP.
     */
    public function porQueNoSeVe(): ?string
    {
        $deSap = match (true) {
            $this->dadoDeBaja => 'Está dado de baja.',
            ! $this->activo => $this->llegoDeSap ? 'Está inactivo en SAP.' : 'Está inactivo.',
            $this->itemCode === null => 'No tiene código de artículo.',
            $this->categoria === null => 'No tiene categoría.',
            default => null,
        };

        $motivos = array_filter([$this->estaOculto() ? 'Está oculto.' : null, $deSap]);

        return $motivos === [] ? null : implode(' ', $motivos);
    }

    public function visibleEnApp(): bool
    {
        return $this->porQueNoSeVe() === null;
    }
}
