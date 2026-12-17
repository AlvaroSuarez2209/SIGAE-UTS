<?php

namespace App\Notifications\Evidence;

use App\Enums\EvidenceStatus;
use App\Models\Evidence;

/**
 * Al líder (o Coordinación, si nadie lidera ese ámbito ahora mismo): una
 * exención se revirtió. Mismo criterio de destinatarios que
 * EvidencePendingReviewNotification (Evidence::reviewerRecipients()).
 * `$previousReason` puede venir vacío si la evidencia quedó exenta antes
 * de que existiera este campo y nunca se recuperó por backfill (ver la
 * migración que agrega `exemption_reason`) — se avisa igual, sin inventar
 * un motivo. `$resultingStatus` (prompt 3, RF19): el estado real al que
 * vuelve puede ser Pendiente o Vencida según la fecha límite — ya no
 * siempre Pendiente (ver Evidence::removeExemption()).
 */
class EvidenceExemptionRemovedForLeaderNotification extends EvidenceStatusNotification
{
    public function __construct(Evidence $evidence, private readonly ?string $previousReason, private readonly EvidenceStatus $resultingStatus = EvidenceStatus::Pending)
    {
        parent::__construct($evidence);
    }

    protected function subject(): string
    {
        return 'Exención retirada — SIGAE-UTS';
    }

    protected function introText(object $notifiable): string
    {
        $reasonSuffix = $this->previousReason ? " (motivo original: {$this->previousReason})" : '';
        $statusVerb = $this->resultingStatus === EvidenceStatus::Expired ? 'queda vencida' : 'vuelve a estar pendiente';

        return "Se retiró la exención de {$this->evidence->user->name} para este entregable: {$statusVerb}{$reasonSuffix}.";
    }

    protected function statusLabel(): string
    {
        return $this->resultingStatus->label();
    }

    protected function actionUrl(object $notifiable): string
    {
        return route('reviews.show', $this->evidence);
    }

    protected function actionText(object $notifiable): string
    {
        return 'Ver evidencia';
    }
}
