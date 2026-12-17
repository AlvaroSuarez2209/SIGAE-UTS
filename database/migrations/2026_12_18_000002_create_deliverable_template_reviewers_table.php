<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 5 (revisores asignados y reparto), RF9: misma tabla que
 * deliverable_reviewers, pero como propuesta guardada en una plantilla —
 * se copia al pool del entregable nuevo al elegir la plantilla (nunca al
 * reparto por destinatario: los destinatarios reales no existen todavía
 * en ese punto del asistente). Sin assigned_by_user_id: una plantilla no
 * tiene el candado de RF6, solo el entregable que nace de ella.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliverable_template_reviewers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deliverable_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['deliverable_template_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverable_template_reviewers');
    }
};
