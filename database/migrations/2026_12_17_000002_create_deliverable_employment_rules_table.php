<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 4 (quién entrega), RF3: matriz de obligatoriedad por vinculación de
 * un entregable — reemplaza `deliverables.is_mandatory` (un solo valor para
 * todos) como fuente real de obligatorio/opcional/no aplica. Una fila por
 * cada EmploymentType presente en el entregable (nunca se borran filas
 * sueltas: Deliverable::syncEmploymentRules() siempre reemplaza el juego
 * completo). `is_mandatory` en `deliverables`/`deliverable_templates` se
 * deja intacto (dato histórico, sin lectores nuevos) — no se borra en este
 * prompt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliverable_employment_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deliverable_id')->constrained('deliverables')->cascadeOnDelete();
            $table->string('employment_type');
            $table->string('rule');
            $table->timestamps();

            $table->unique(['deliverable_id', 'employment_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverable_employment_rules');
    }
};
