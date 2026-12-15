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
        Schema::table('deliverable_templates', function (Blueprint $table) {
            // Ajuste de permisos (líder en Entregables/Plantillas): nullable
            // y sin backfill — las plantillas ya existentes quedan con
            // created_by = NULL, lo que las deja exclusivas de
            // administrador/coordinación (ver DeliverableTemplatePolicy::update()).
            $table->foreignId('created_by')->nullable()->after('is_active')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliverable_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
