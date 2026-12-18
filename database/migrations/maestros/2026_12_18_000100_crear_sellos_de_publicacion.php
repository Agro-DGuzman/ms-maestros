<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * El sello de publicación de cada socio (NG1 de
 * `2026-12-18-nombre-del-grupo-a-todos-sus-socios-design.md`). Tabla propia y
 * no una columna de `socios`: la réplica no la toca, y una revisión vieja
 * tampoco. Precisión 6 porque el sello avanza de a un microsegundo. Ningún
 * socio arranca con sello: sin sello, lo último publicado fue su vigencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->tabla('sellos_de_publicacion'), function (Blueprint $tabla): void {
            $tabla->string('codigo_de_socio', 15)->primary();
            $tabla->dateTimeTz('publicado_hasta', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tabla('sellos_de_publicacion'));
    }

    private function tabla(string $nombre): string
    {
        return DB::getDriverName() === 'sqlsrv' ? "maestros.{$nombre}" : "maestros_{$nombre}";
    }
};
