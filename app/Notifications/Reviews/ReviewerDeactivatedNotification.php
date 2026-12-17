<?php

namespace App\Notifications\Reviews;

use App\Models\Deliverable;
use App\Models\User;
use App\Services\Reports\ReportTheme;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A quien asignó a este revisor (prompt 5, RF15): se desactivó su
 * cuenta y seguía en el pool de este entregable. Sus pendientes no
 * quedan huérfanas — App\Services\Reviews\ReviewerResolver ya descarta
 * a un revisor inactivo y cae sola a la cascada normal (líder,
 * Coordinación, Administrador) — así que esta notificación es solo
 * aviso, nunca bloquea nada. Una por entregable (no un resumen
 * agrupado), mismo criterio de granularidad que el resto de
 * notificaciones de la app. Disparada desde
 * App\Models\User::notifyAssignersOfReviewerDeactivation().
 */
class ReviewerDeactivatedNotification extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(private readonly Deliverable $deliverable, private readonly User $deactivatedReviewer) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $tone = ReportTheme::statusTone('Revisor desactivado')
            ?? ['bg' => ReportTheme::SURFACE_MUTED, 'text' => ReportTheme::SECONDARY];

        return (new MailMessage)
            ->subject('Revisor desactivado — SIGAE-UTS')
            ->view('mail.status-notification', [
                'recipientName' => $notifiable->name,
                'introText' => "{$this->deactivatedReviewer->name}, a quien asignaste como revisor de este entregable, fue desactivado(a). Sus evidencias pendientes se reasignan automáticamente según el orden normal de revisión.",
                'statusLabel' => 'Revisor desactivado',
                'statusBgColor' => $tone['bg'],
                'statusTextColor' => $tone['text'],
                'primaryLabel' => 'Entregable',
                'primaryValue' => $this->deliverable->name,
                'contextLabel' => $this->deliverable->isCrossCutting() ? 'Compromiso transversal' : 'Actividad',
                'contextValue' => $this->deliverable->isCrossCutting()
                    ? $this->deliverable->crossCuttingCommitment->name
                    : $this->deliverable->activity->name,
                'periodName' => $this->deliverable->academicPeriod->name,
                'actionUrl' => route('deliverables.reviewers', $this->deliverable),
                'actionText' => 'Ver revisores del entregable',
            ]);
    }
}
