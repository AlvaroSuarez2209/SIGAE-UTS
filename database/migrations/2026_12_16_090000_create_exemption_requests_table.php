<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt 3 (la exención debe ser validada), RF4/RF15/RF22/RF23: una
 * solicitud de exención por evidencia, con su propio ciclo de vida
 * (pendiente/aprobada/rechazada/retirada) separado del estado de la
 * evidencia misma — Evidence::status solo pasa a Exento cuando alguien
 * aprueba (ver App\Models\ExemptionRequest::approve()), nunca al crear
 * la solicitud (CA1).
 *
 * El "soporte adjunto" (RF3) va inline en esta misma tabla, no en una
 * tabla aparte: es un único archivo opcional (obligatorio solo para
 * maestría/doctorado), mismo patrón de columnas que `evidence_files`/
 * `deliverable_reference_files` (stored_name aleatorio, nunca una URL
 * pública).
 *
 * No se guarda "quién solicitó" aparte de `evidence_id`: en este prompt
 * la solicitud siempre es del propio dueño de la evidencia (nunca en
 * nombre de otro), así que `evidences.user_id` ya es esa persona.
 *
 * Índice único parcial sobre evidence_id WHERE status='pending' (RF5:
 * "solo una solicitud pendiente por docente y entregable") — a nivel de
 * base de datos, no solo de aplicación, para que una carrera de dos
 * peticiones no cree dos solicitudes pendientes a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exemption_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evidence_id')->constrained('evidences')->cascadeOnDelete();
            $table->string('reason');
            $table->text('justification');
            $table->string('support_original_name')->nullable();
            $table->string('support_stored_name')->nullable()->unique();
            $table->string('support_disk_path')->nullable();
            $table->string('support_mime_type')->nullable();
            $table->unsignedBigInteger('support_size_bytes')->nullable();
            $table->string('status')->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_observation')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });

        DB::statement("create unique index exemption_requests_one_pending_per_evidence on exemption_requests (evidence_id) where status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('exemption_requests');
    }
};
