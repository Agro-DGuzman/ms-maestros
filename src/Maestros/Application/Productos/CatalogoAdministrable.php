<?php

declare(strict_types=1);

namespace Maestros\Application\Productos;

use DateTimeImmutable;

/**
 * El lado del catálogo que se administra desde el back-office: los cuatro
 * enlaces, la descripción y si se oculta de la App. El resto de la ficha viene
 * de SAP por la ingesta.
 */
interface CatalogoAdministrable
{
    /** @return list<ProductoAdministrable> por nombre */
    public function listar(?string $texto, FiltroDeEnlaces $filtro): array;

    public function buscar(int $id): ?ProductoAdministrable;

    public function guardarEnlaces(int $id, EnlacesDeProducto $enlaces): void;

    public function guardarDescripcion(int $id, ?string $descripcion): void;

    /**
     * True solo si esta llamada lo ocultó. La escritura es condicional, así
     * dos operadores a la vez no asientan dos veces lo mismo.
     */
    public function ocultar(int $id, DateTimeImmutable $momento): bool;

    /** True solo si esta llamada lo volvió a mostrar; condicional, como `ocultar`. */
    public function mostrar(int $id): bool;

    /**
     * Por id y no por `itemCode`, porque los productos de la web pueden no
     * tener código. Fija la baja y la vigencia en el momento, igual que un
     * `DELETE` de la ingesta.
     */
    public function darDeBaja(int $id, DateTimeImmutable $momento): void;
}
