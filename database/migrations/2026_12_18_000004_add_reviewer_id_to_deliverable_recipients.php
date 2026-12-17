<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 5 (revisores asignados y reparto), RF10/RF13: a quién le toca
 * ESTE destinatario cuando el entregable está en modo Repartido — en
 * Compartido se deja null a propósito (el nivel 0 de ReviewerResolver usa
 * todo el pool, no esta columna). Nunca se borra al reasignar: sigue
 * siendo el valor "último conocido" aunque la evidencia ya esté decidida
 * (Aprobada/Exenta) — RF13 solo exige que el reparto automático no TOQUE
 * esas filas, no que esta columna deba quedar vacía. nullOnDelete (no
 * cascade): si se borra el usuario revisor, el destinatario no desaparece,
 * solo pierde su revisor puntual y cae de nuevo a la cascada normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverable_recipients', function (Blueprint $table) {
            $table->foreignId('reviewer_id')->nullable()->after('is_mandatory')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('deliverable_recipients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewer_id');
        });
    }
};
