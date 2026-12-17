<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 5 (revisores asignados y reparto), RF10/RF16: null (el default)
 * significa "sin revisor asignado" — todo sigue funcionando como en el
 * prompt 2, sin ninguna fila en deliverable_reviewers que mirar. 'shared'
 * o 'split' solo tienen sentido una vez el pool no está vacío (ver
 * Deliverable::assignReviewers()). reviewers_locked_by_coordination es el
 * candado de RF6: true en cuanto Coordinación/Administrador asigna o
 * cambia el pool de este entregable — un Líder ya no puede tocarlo
 * después (DeliverablePolicy::assignReviewers()), pero Coordinación sí
 * puede seguir cambiándolo. No existe en deliverable_templates: una
 * plantilla no tiene ese candado, solo el entregable que nace de ella.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->string('reviewer_sharing_mode')->nullable()->after('recipient_mode');
            $table->boolean('reviewers_locked_by_coordination')->default(false)->after('reviewer_sharing_mode');
        });

        Schema::table('deliverable_templates', function (Blueprint $table) {
            $table->string('reviewer_sharing_mode')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->dropColumn(['reviewer_sharing_mode', 'reviewers_locked_by_coordination']);
        });

        Schema::table('deliverable_templates', function (Blueprint $table) {
            $table->dropColumn('reviewer_sharing_mode');
        });
    }
};
