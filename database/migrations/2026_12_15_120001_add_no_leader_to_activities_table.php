<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            // Prompt 2, RF10: "Sin líder: revisa coordinación" como opción
            // de la actividad, no con nombres fijos en el código. Default
            // false y sin backfill — ninguna actividad existente cambia de
            // comportamiento (PAD/Capacitación/Preparación de clase siguen
            // llegando a coordinación hoy solo porque nadie las lideró
            // nunca; esta opción la deja explícita, Coordinación la marca
            // a mano cuando corresponda).
            $table->boolean('no_leader')->default(false)->after('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('no_leader');
        });
    }
};
