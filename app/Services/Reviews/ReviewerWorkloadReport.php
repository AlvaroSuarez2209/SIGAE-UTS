<?php

namespace App\Services\Reviews;

use App\Enums\EvidenceStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prompt 5 (revisores asignados y reparto), RF20: tabla de carga de
 * Coordinación — asignadas, pendientes, decididas y la más antigua
 * pendiente de cada revisor. CA10 (2.000 evidencias en menos de 2
 * segundos) descarta resolver esto evidencia por evidencia en PHP (sería
 * una consulta por fila vía ReviewerResolver) — en vez de eso, dos
 * consultas agregadas (Compartido y Repartido, unidas) que nunca crecen
 * más allá del número real de entregables con revisor asignado.
 *
 * "Pendiente" = Enviada (es lo único que de verdad espera una decisión
 * del revisor; Pendiente/Borrador/Vencida esperan al docente). "Decidida"
 * = Aprobada o Exenta, mismo par que EvidenceStatus::isDecided().
 */
class ReviewerWorkloadReport
{
    /**
     * @return Collection<int, array{reviewer_id: int, assigned: int, pending: int, decided: int, oldest_pending_submitted_at: ?string}>
     */
    public static function build(): Collection
    {
        return self::sharedRows()->merge(self::splitRows())
            ->groupBy('reviewer_id')
            ->map(function (Collection $rows, int $reviewerId) {
                $pending = $rows->where('status', EvidenceStatus::Submitted->value);
                $decided = $rows->whereIn('status', [EvidenceStatus::Approved->value, EvidenceStatus::Exempt->value]);

                return [
                    'reviewer_id' => $reviewerId,
                    'assigned' => $rows->count(),
                    'pending' => $pending->count(),
                    'decided' => $decided->count(),
                    'oldest_pending_submitted_at' => $pending->pluck('submitted_at')->filter()->sort()->first(),
                ];
            })
            ->values();
    }

    private static function sharedRows(): Collection
    {
        return DB::table('deliverable_reviewers')
            ->join('deliverables', 'deliverables.id', '=', 'deliverable_reviewers.deliverable_id')
            ->join('evidences', 'evidences.deliverable_id', '=', 'deliverables.id')
            ->leftJoin('evidence_versions', 'evidence_versions.id', '=', 'evidences.current_version_id')
            ->where('deliverables.reviewer_sharing_mode', 'shared')
            ->select('deliverable_reviewers.user_id as reviewer_id', 'evidences.status', 'evidence_versions.submitted_at')
            ->get();
    }

    private static function splitRows(): Collection
    {
        return DB::table('deliverable_recipients')
            ->join('deliverables', 'deliverables.id', '=', 'deliverable_recipients.deliverable_id')
            ->join('evidences', function ($join) {
                $join->on('evidences.deliverable_id', '=', 'deliverable_recipients.deliverable_id')
                    ->on('evidences.user_id', '=', 'deliverable_recipients.user_id');
            })
            ->leftJoin('evidence_versions', 'evidence_versions.id', '=', 'evidences.current_version_id')
            ->where('deliverables.reviewer_sharing_mode', 'split')
            ->whereNotNull('deliverable_recipients.reviewer_id')
            ->select('deliverable_recipients.reviewer_id as reviewer_id', 'evidences.status', 'evidence_versions.submitted_at')
            ->get();
    }
}
