<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Cada refresh token que se emitió para una sesión, solo su hash: sin saber
 * cuándo dejó de ser vigente uno usado, no se distingue un reintento de una
 * copia (docs/superpowers/specs/2026-12-17-plazos-de-sesion-y-reuso-design.md).
 * Tiene que existir en Azure antes que la revisión que la lee: sin ella, cada
 * renovación responde 500.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->tabla('tokens_de_renovacion'), function (Blueprint $tabla): void {
            $tabla->string('hash', 64)->primary();
            $tabla->string('id_de_sesion', 40)->index();
            $tabla->dateTimeTz('emitido_en');
            $tabla->dateTimeTz('usado_en')->nullable();
            $tabla->dateTimeTz('descartado_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tabla('tokens_de_renovacion'));
    }

    private function tabla(string $nombre): string
    {
        return DB::getDriverName() === 'sqlsrv' ? "identidad.{$nombre}" : "identidad_{$nombre}";
    }
};
