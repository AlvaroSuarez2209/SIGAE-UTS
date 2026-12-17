<?php

namespace App\Console\Commands;

use App\Enums\AcademicPeriodStatus;
use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\DeliverableStatus;
use App\Enums\EmploymentType;
use App\Models\Deliverable;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Punto 11 de la revisión de la directora: los entregables publicados
 * ANTES de que existiera recipient_mode no tienen su ámbito guardado
 * (todos nacieron en 'specific' por el default de la migración), así que
 * TeacherAssignmentObserver nunca actúa sobre ellos. Este comando compara,
 * para cada entregable publicado de un periodo abierto y ligado a una
 * actividad (los compromisos transversales no se comparan contra
 * asignaciones — no tienen activity_id), sus destinatarios actuales
 * contra los docentes HOY asignados a esa actividad+periodo.
 *
 * Por defecto es de solo lectura (--dry-run implícito); --apply agrega
 * los destinatarios faltantes (nunca quita ninguno — la desactivación o
 * el borrado de asignaciones queda fuera de este lote) y marca
 * recipient_mode='activity_hours' únicamente cuando el entregable no tiene ningún
 * destinatario "sobrante" (alguien que ya no está asignado) — si lo
 * tiene, no hay forma confiable de saber si nació en modo "todos" o
 * "específico" a partir solo del estado actual, así que se deja como
 * está en vez de adivinar.
 *
 * Segunda revisión de la directora, punto 5 (fase B): "faltante" excluye
 * a quien TeacherAssignmentObserver tampoco habría sumado (docente 4M
 * fuera de fechas, o cualquier 4M en un entregable "del intersemestral"
 * — ver User::isEligibleRecipientOf()), para no proponer re-agregar a
 * alguien que la resolución de destinatarios excluye a propósito.
 */
class SyncDeliverableRecipients extends Command
{
    protected $signature = 'deliverables:sync-recipients {--apply : Aplica los cambios; sin esta opción solo se muestran las diferencias}';

    protected $description = 'Compara los destinatarios de entregables publicados contra las asignaciones docentes actuales y, con --apply, corrige las diferencias';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $deliverables = Deliverable::query()
            ->where('status', DeliverableStatus::Published)
            ->whereNotNull('activity_id')
            ->whereHas('academicPeriod', fn ($query) => $query->whereIn('status', [
                AcademicPeriodStatus::Planning->value,
                AcademicPeriodStatus::Active->value,
            ]))
            ->with(['activity', 'academicPeriod', 'recipients', 'employmentRules'])
            ->get();

        $rows = [];
        $touched = 0;

        foreach ($deliverables as $deliverable) {
            $assignedUsers = TeacherAssignment::query()
                ->where('activity_id', $deliverable->activity_id)
                ->where('academic_period_id', $deliverable->academic_period_id)
                ->with('user')
                ->get()
                ->pluck('user')
                ->unique('id')
                ->filter(fn (User $user) => $user->isEligibleRecipientOf($deliverable->is_intersemester, $deliverable->opens_at, $deliverable->due_at));

            // Prompt 4 (quién entrega), RF3/RF7: mismo criterio que
            // TeacherAssignmentObserver — sin vinculación, o "No aplica"
            // para la suya, nunca se propone como "faltante".
            $eligibleAssignedUsers = $assignedUsers->filter(function (User $user) use ($deliverable) {
                if ($user->employment_type === null) {
                    return false;
                }

                return $deliverable->ruleFor(EmploymentType::from($user->employment_type)) !== DeliverableEmploymentRuleType::NotApplicable;
            });

            $assignedUserIds = $eligibleAssignedUsers->pluck('id');
            $recipientUserIds = $deliverable->recipients->pluck('id');

            $missingUsers = $eligibleAssignedUsers->whereNotIn('id', $recipientUserIds)->values();
            $extra = $recipientUserIds->diff($assignedUserIds)->values();

            $wouldMarkAll = $extra->isEmpty() && $deliverable->recipient_mode !== 'activity_hours';

            if ($missingUsers->isEmpty() && ! $wouldMarkAll) {
                continue;
            }

            $rows[] = [
                $deliverable->id,
                $deliverable->name,
                $deliverable->activity->name,
                $deliverable->academicPeriod->name,
                $missingUsers->count(),
                $extra->count(),
                $wouldMarkAll ? 'sí' : 'no',
            ];

            if ($apply) {
                if ($missingUsers->isNotEmpty()) {
                    $pivotData = $missingUsers->mapWithKeys(fn (User $user) => [
                        $user->id => ['is_mandatory' => $deliverable->ruleFor(EmploymentType::from($user->employment_type)) === DeliverableEmploymentRuleType::Mandatory],
                    ])->all();

                    $deliverable->recipients()->syncWithoutDetaching($pivotData);
                    $deliverable->ensureEvidencesForRecipients(array_keys($pivotData));
                }

                if ($wouldMarkAll) {
                    $deliverable->update(['recipient_mode' => 'activity_hours']);
                }

                $touched++;
            }
        }

        if (empty($rows)) {
            $this->info('No se encontraron diferencias: todos los entregables publicados de periodos abiertos ya coinciden con las asignaciones actuales.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Entregable', 'Actividad', 'Periodo', 'Faltantes', 'Sobrantes', '¿Marcaría "all"?'],
            $rows
        );

        $this->info($apply
            ? "Aplicado: {$touched} entregable(s) actualizado(s)."
            : count($rows).' entregable(s) con diferencias. Ejecuta con --apply para corregirlas (por defecto solo se muestran, sin escribir nada).');

        return self::SUCCESS;
    }
}
