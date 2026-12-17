<?php

namespace App\Models;

use App\Enums\ExemptionReason;
use App\Enums\ExemptionRequestStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Prompt 3 (la exención debe ser validada): la solicitud de exención que el
 * propio docente dueño de la evidencia crea (RF1) y que decide quien
 * corresponda según App\Services\Exemptions\ExemptionDeciderResolver
 * (RF8-RF14) — nunca la propia evidencia se marca Exenta de inmediato,
 * solo al aprobar (ver approve() -> Evidence::markExempt()).
 *
 * No existe una columna "requested_by": el solicitante es siempre
 * evidence->user (nunca se solicita en nombre de otro, ver RF1/RF7 y
 * EvidencePolicy::requestExemption()).
 */
class ExemptionRequest extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'evidence_id',
        'reason',
        'justification',
        'support_original_name',
        'support_stored_name',
        'support_disk_path',
        'support_mime_type',
        'support_size_bytes',
        'status',
        'decided_by',
        'decided_at',
        'decision_observation',
        'withdrawn_at',
    ];

    protected function casts(): array
    {
        return [
            'reason' => ExemptionReason::class,
            'status' => ExemptionRequestStatus::class,
            'decided_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(Evidence::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * RF5: a lo sumo una solicitud Pendiente por evidencia — el índice
     * único parcial de la migración lo garantiza a nivel de base de datos;
     * esta consulta es la lectura equivalente, usada por
     * EvidencePolicy::requestExemption() para bloquear una segunda
     * solicitud antes siquiera de intentar el insert.
     */
    public static function pendingFor(Evidence $evidence): ?self
    {
        return self::where('evidence_id', $evidence->id)
            ->where('status', ExemptionRequestStatus::Pending)
            ->first();
    }

    public function hasSupport(): bool
    {
        return filled($this->support_disk_path);
    }

    /**
     * Mismo disco configurable que EvidenceFile::disk()/
     * DeliverableReferenceFile::disk() — nunca "local" fijo.
     */
    public function disk()
    {
        return Storage::disk(config('filesystems.attachments_disk'));
    }

    public function supportExistsOnDisk(): bool
    {
        return $this->hasSupport() && $this->disk()->exists($this->support_disk_path);
    }

    /**
     * RF13: "si dos deciden a la vez, vale la primera decisión" — mismo
     * patrón que Evidence::resolveReviewAtomically(), bloqueando la fila
     * dentro de una transacción y revalidando el estado bajo el bloqueo.
     * Si para cuando se obtiene el bloqueo esta solicitud ya no está
     * Pendiente (otra decisión ya la resolvió), no aplica el callback y
     * devuelve false.
     */
    private function resolveAtomically(callable $apply): bool
    {
        return DB::transaction(function () use ($apply) {
            $locked = self::query()->whereKey($this->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== ExemptionRequestStatus::Pending) {
                return false;
            }

            $apply();

            return true;
        });
    }

    public function approve(User $decider): bool
    {
        if (! $this->resolveAtomically(function () use ($decider) {
            $this->update([
                'status' => ExemptionRequestStatus::Approved,
                'decided_by' => $decider->id,
                'decided_at' => now(),
            ]);

            $this->evidence->markExempt($this->justification);
        })) {
            return false;
        }

        AuditLog::record('exemption_request_approved', $this, [
            'evidence_id' => $this->evidence_id,
            'reason' => $this->reason->value,
        ]);

        return true;
    }

    /**
     * RF18: la evidencia NO se marca Exenta — sigue (o vuelve a) su
     * estado real según la fecha límite, ver
     * Evidence::reevaluateAfterExemptionRejected().
     */
    public function reject(User $decider, string $observation): bool
    {
        if (! $this->resolveAtomically(function () use ($decider, $observation) {
            $this->update([
                'status' => ExemptionRequestStatus::Rejected,
                'decided_by' => $decider->id,
                'decided_at' => now(),
                'decision_observation' => $observation,
            ]);

            $this->evidence->reevaluateAfterExemptionRejected();
        })) {
            return false;
        }

        AuditLog::record('exemption_request_rejected', $this, [
            'evidence_id' => $this->evidence_id,
            'observation' => $observation,
        ]);

        return true;
    }

    /**
     * RF6: el docente puede retirarla en cualquier momento mientras siga
     * Pendiente (incluido el retiro automático al entregar, ver
     * Evidence::submitCurrentVersion()) — no-op silencioso si ya no está
     * Pendiente, para que un doble clic o una llamada tardía nunca
     * sobrescriba una decisión ya tomada.
     */
    public function withdraw(): void
    {
        if ($this->status !== ExemptionRequestStatus::Pending) {
            return;
        }

        $this->update([
            'status' => ExemptionRequestStatus::Withdrawn,
            'withdrawn_at' => now(),
        ]);

        AuditLog::record('exemption_request_withdrawn', $this, [
            'evidence_id' => $this->evidence_id,
        ]);
    }
}
