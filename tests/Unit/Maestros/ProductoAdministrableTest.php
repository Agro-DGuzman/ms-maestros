<?php

declare(strict_types=1);

use Maestros\Application\Productos\EnlacesDeProducto;
use Maestros\Application\Productos\ProductoAdministrable;

/**
 * El motivo tiene que ser el primero que lo deja afuera, y nombrar a SAP solo
 * cuando el producto llegó de SAP: uno cargado desde la web nunca pasó por ahí.
 */
it('dice por que no se ve, en orden', function (bool $activo, bool $baja, bool $deSap, ?string $codigo, ?string $categoria, ?string $motivo) {
    $p = new ProductoAdministrable(1, $codigo, 'X', $categoria, $activo, $baja, $deSap, null, new EnlacesDeProducto(null, null, null, null));

    expect($p->porQueNoSeVe())->toBe($motivo);
})->with([
    'dado de baja gana a inactivo' => [false, true, true, 'A-1', 'Herbicidas', 'Está dado de baja.'],
    'inactivo en SAP' => [false, false, true, 'A-1', 'Herbicidas', 'Está inactivo en SAP.'],
    'inactivo de la web' => [false, false, false, 'A-1', 'Herbicidas', 'Está inactivo.'],
    'sin codigo' => [true, false, false, null, 'Herbicidas', 'No tiene código de artículo.'],
    'sin categoria' => [true, false, true, 'A-1', null, 'No tiene categoría.'],
    'visible' => [true, false, true, 'A-1', 'Herbicidas', null],
]);

/**
 * Oculto es la decisión del área y va primero; el motivo de SAP se suma, no se
 * reemplaza: si SAP lo reactiva, el área tiene que saber que sigue oculto (OP11).
 */
it('oculto va primero y se suma al motivo de SAP', function (bool $activo, bool $deSap, ?string $motivo) {
    $p = new ProductoAdministrable(1, 'A-1', 'X', 'Herbicidas', $activo, false, $deSap, null,
        new EnlacesDeProducto(null, null, null, null), new DateTimeImmutable('2026-12-15T12:00:00Z'));

    expect($p->estaOculto())->toBeTrue()
        ->and($p->visibleEnApp())->toBeFalse()
        ->and($p->porQueNoSeVe())->toBe($motivo);
})->with([
    'solo oculto' => [true, true, 'Está oculto.'],
    'oculto e inactivo en SAP' => [false, true, 'Está oculto. Está inactivo en SAP.'],
]);
