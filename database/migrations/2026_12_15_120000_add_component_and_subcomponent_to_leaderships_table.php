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
        Schema::table('leaderships', function (Blueprint $table) {
            // Prompt 2 (líderes por actividad y orden de revisión), RF1: 2
            // niveles de ámbito nuevos, nullable y sin backfill — los 24
            // liderazgos actuales ya tienen activity_id y quedan igual
            // (nivel "actividad"). Exactamente una de activity_id/
            // subcomponent_id/component_id puede estar llena, o las 3
            // vacías = todo el programa (ver Leadership::scopeLevel()).
            $table->foreignId('subcomponent_id')->nullable()->after('activity_id')->constrained('subcomponents')->nullOnDelete();
            $table->foreignId('component_id')->nullable()->after('subcomponent_id')->constrained('components')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leaderships', function (Blueprint $table) {
            $table->dropConstrainedForeignId('component_id');
            $table->dropConstrainedForeignId('subcomponent_id');
        });
    }
};
