<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segunda revisión de la directora, punto 5 (fase B): "Entrega del
 * intersemestral" — un entregable así marcado solo puede tener como
 * destinatario a un docente de 11 meses (ver User::isEligibleRecipientOf()).
 * Se agrega también a deliverable_templates, mismo patrón que is_mandatory
 * (valor por defecto que se copia al entregable al elegir la plantilla, ver
 * DeliverableForm::updatedTemplateId()), nunca leído para nada más.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->boolean('is_intersemester')->default(false)->after('is_mandatory');
        });

        Schema::table('deliverable_templates', function (Blueprint $table) {
            $table->boolean('is_intersemester')->default(false)->after('is_mandatory');
        });
    }

    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->dropColumn('is_intersemester');
        });

        Schema::table('deliverable_templates', function (Blueprint $table) {
            $table->dropColumn('is_intersemester');
        });
    }
};
