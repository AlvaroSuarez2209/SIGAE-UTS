<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 4 (quién entrega), RF5: la obligatoriedad se guarda por
 * destinatario, no solo en el entregable — permite que el mismo entregable
 * sea obligatorio para unos y opcional para otros (RF3), y que un docente
 * puntual se cambie sin alterar el de su vinculación (RF4, ver
 * App\Livewire\Deliverables\DeliverableRecipients::updateRecipientMandatory()).
 * Default true: una fila existente (anterior a esta migración) se backfillea
 * en la migración de datos siguiente (2026_12_17_000005) desde el
 * is_mandatory que tenía su entregable; el default aquí solo cubre la
 * ventana entre ambas migraciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliverable_recipients', function (Blueprint $table) {
            $table->boolean('is_mandatory')->default(true)->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('deliverable_recipients', function (Blueprint $table) {
            $table->dropColumn('is_mandatory');
        });
    }
};
