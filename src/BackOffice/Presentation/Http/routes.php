<?php

declare(strict_types=1);

use BackOffice\Presentation\Http\AccesosController;
use BackOffice\Presentation\Http\IngresoConContrasenaController;
use BackOffice\Presentation\Http\ProductosController;
use BackOffice\Presentation\Http\SesionController;
use Illuminate\Support\Facades\Route;

/*
 * Once rutas, ninguna bajo /v1/. `backoffice.ip` envuelve tambien a entrar,
 * al formulario y al callback: la restriccion por IP es anterior al login, no
 * posterior.
 */
Route::prefix('admin')->name('admin.')->middleware(['web', 'backoffice.ip'])->group(function (): void {
    Route::get('/entrar', [SesionController::class, 'entrar'])->name('entrar');
    Route::get('/callback', [SesionController::class, 'callback'])->name('callback');

    // Solo responden con el autenticador de contraseña puesto; con cualquier
    // otro dan 404. Se van junto con el piloto.
    Route::get('/formulario', [IngresoConContrasenaController::class, 'formulario'])->name('formulario');
    Route::post('/verificar', [IngresoConContrasenaController::class, 'verificar'])->name('verificar');

    Route::middleware('backoffice.sesion')->group(function (): void {
        Route::post('/salir', [SesionController::class, 'salir'])->name('salir');

        Route::middleware('backoffice.permiso:accesos')->group(function (): void {
            Route::get('/contactos', [AccesosController::class, 'index'])->name('contactos');
            Route::post('/contactos/{id}/habilitar', [AccesosController::class, 'habilitar'])->name('habilitar');
            Route::post('/contactos/{id}/deshabilitar', [AccesosController::class, 'deshabilitar'])->name('deshabilitar');
            Route::get('/contactos/{id}/historial', [AccesosController::class, 'historial'])->name('historial');
        });

        Route::middleware('backoffice.permiso:catalogo')->group(function (): void {
            Route::get('/productos', [ProductosController::class, 'index'])->name('productos');
            Route::get('/productos/{id}', [ProductosController::class, 'mostrar'])->whereNumber('id')->name('producto');
            Route::post('/productos/{id}', [ProductosController::class, 'guardar'])->whereNumber('id')->name('producto.guardar');
            Route::post('/productos/{id}/ocultar', [ProductosController::class, 'ocultar'])->whereNumber('id')->name('producto.ocultar');
            Route::post('/productos/{id}/mostrar', [ProductosController::class, 'volverAMostrar'])->whereNumber('id')->name('producto.mostrar');
        });
    });
});
