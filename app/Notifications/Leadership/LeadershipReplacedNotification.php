<?php

namespace App\Notifications\Leadership;

use App\Models\Leadership;
use App\Services\Reports\ReportTheme;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A Coordinación, cuando se reemplaza o se designa un líder desde
 * LeadershipIndex::confirmReplace() — distinta de LeadershipAssignedNotification
 * (que avisa al nuevo líder): esta es para que Coordinación tenga registro
 * de QUIÉN reemplazó a QUIÉN, sin tener que revisar la bitácora.
 */
class LeadershipReplacedNotification extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        private readonly Leadership $leadership,
        private readonly ?string $previousLeaderName,
        private readonly ?string $reason,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $statusLabel = $this->previousLeaderName ? 'Líder reemplazado' : 'Líder designado';
        $tone = ReportTheme::statusTone($statusLabel)
            ?? ['bg' => ReportTheme::SURFACE_MUTED, 'text' => ReportTheme::SECONDARY];

        return (new MailMessage)
            ->subject("{$statusLabel} — SIGAE-UTS")
            ->view('mail.status-notification', [
                'recipientName' => $notifiable->name,
                'introText' => $this->introText(),
                'statusLabel' => $statusLabel,
                'statusBgColor' => $tone['bg'],
                'statusTextColor' => $tone['text'],
                'primaryLabel' => 'Ámbito',
                'primaryValue' => $this->scopeDescription(),
                'contextLabel' => 'Vigente desde',
                'contextValue' => $this->leadership->starts_at->toReadable(),
                'periodName' => $this->leadership->academicPeriod->name,
                'actionUrl' => route('leaderships.index'),
                'actionText' => 'Ver líderes',
            ]);
    }

    private function introText(): string
    {
        $newLeaderName = $this->leadership->user->name;

        $text = $this->previousLeaderName
            ? "{$newLeaderName} reemplazó a {$this->previousLeaderName} como líder de {$this->scopeDescription()}."
            : "{$newLeaderName} fue designado líder de {$this->scopeDescription()}, que no tenía un líder vigente.";

        return $this->reason ? "{$text} Motivo: {$this->reason}" : $text;
    }

    private function scopeDescription(): string
    {
        return $this->leadership->activity_id
            ? "{$this->leadership->programUnit->name} — {$this->leadership->activity->name}"
            : "Todo el programa: {$this->leadership->programUnit->name}";
    }
}
