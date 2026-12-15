<?php

declare(strict_types=1);

use App\Persistence\LotesDeScript;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * `oculto_el` es la decisión del back-office de no mostrar un producto en la
 * App (OP1). Ningún producto existente se oculta al migrar: lo que hoy se ve y
 * no debería lo oculta el área a mano, para que quede asentado a su nombre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            foreach (LotesDeScript::de('maestros-productos.sql') as $lote) {
                DB::unprepared($lote);
            }

            return;
        }

        Schema::table('maestros_producto', function (Blueprint $tabla): void {
            $tabla->dateTimeTz('oculto_el')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlsrv') {
            DB::statement('ALTER TABLE maestros.producto DROP COLUMN oculto_el');

            return;
        }

        Schema::table('maestros_producto', function (Blueprint $tabla): void {
            $tabla->dropColumn('oculto_el');
        });
    }
};
