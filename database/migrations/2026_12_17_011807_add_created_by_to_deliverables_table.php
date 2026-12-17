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
        Schema::table('deliverables', function (Blueprint $table) {
            // Ajuste de permisos (líder en Entregables/Plantillas, punto 1):
            // nullable y sin backfill, mismo criterio que
            // deliverable_templates.created_by — todo entregable ya
            // existente queda con created_by = NULL, lo que lo deja
            // exclusivo de administrador/coordinación (ver
            // DeliverablePolicy).
            $table->foreignId('created_by')->nullable()->after('weight_percentage')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deliverables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
