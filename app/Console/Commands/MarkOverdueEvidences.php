<?php

namespace App\Console\Commands;

use App\Enums\EvidenceStatus;
use App\Models\AuditLog;
use App\Models\Evidence;
use App\Notifications\Evidence\EvidenceOverdueNotification;
use App\Services\Mail\QueueFlusher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Transición automática pendiente/borrador -> vencido. Se ejecuta a diario
 * desde el scheduler (ver routes/console.php); requiere que el servidor
 * tenga el cron de Laravel configurado — ver docs/manual-tecnico.md.
 */
class MarkOverdueEvidences extends Command
{
    protected $signature = 'evidences:mark-overdue';

    protected $description = 'Marca como "Vencido" las evidencias pendientes o en borrador cuya fecha límite ya pasó';

    public function handle(): int
    {
        // now() ya está en America/Bogota (config('app.timezone')) y due_at
        // se guarda como hora de pared en la misma zona (ver "Zona horaria"
        // en el manual técnico) — comparar ambas directamente es correcto,
        // sin conversión adicional.
        // Prompt 4 (quién entrega), RF11: un opcional (destinatario con
        // is_mandatory=false) nunca pasa a Vencido — queda "No entregado
        // (opcional)" (ver Evidence::isMandatoryForRecipient()).
        $overdue = Evidence::query()
            ->whereIn('status', [EvidenceStatus::Pending, EvidenceStatus::Draft])
            ->whereHas('deliverable', fn ($query) => $query->where('due_at', '<', now()))
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('deliverable_recipients')
                ->whereColumn('deliverable_recipients.deliverable_id', 'evidences.deliverable_id')
                ->whereColumn('deliverable_recipients.user_id', 'evidences.user_id')
                ->where('deliverable_recipients.is_mandatory', true))
            ->with(['deliverable', 'user'])
            ->get();

        foreach ($overdue as $evidence) {
            $previousStatus = $evidence->status;

            $evidence->update(['status' => EvidenceStatus::Expired]);

            // Acción del sistema, no de una persona autenticada: en un
            // comando de consola auth()->id() es null, así que
            // AuditLog::record() deja user_id en null — la bitácora
            // muestra claramente que fue el scheduler, no un usuario.
            AuditLog::record('evidence_marked_overdue', $evidence, [
                'previous_status' => $previousStatus->value,
                'due_at' => $evidence->deliverable->due_at->toIso8601String(),
            ]);

            // Docente + Coordinación (seguimiento institucional), sin
            // duplicar si la misma persona calzara en ambos — ver
            // Evidence::coordinationUsers(). La consulta de arriba ya
            // excluye a las evidencias que una corrida anterior dejó en
            // Expired, así que correr el comando dos veces nunca reenvía
            // este aviso para la misma evidencia.
            Notification::send(
                collect([$evidence->user])->merge(Evidence::coordinationUsers())->unique('id'),
                new EvidenceOverdueNotification($evidence)
            );
        }

        $this->info("Evidencias marcadas como vencidas: {$overdue->count()}");

        // Cambio: este comando corre vía /cron/mark-overdue-evidences en
        // producción, que no vacía la cola por su cuenta (solo encola) —
        // se vacía aquí mismo, al terminar su propio trabajo, en vez de
        // esperar a la próxima pasada de /cron/process-queue.
        QueueFlusher::flush();

        return self::SUCCESS;
    }
}
