<?php

namespace App\Services\Deliverables;

use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\EmploymentType;
use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Prompt 4 (quién entrega): resolución de destinatarios compartida entre
 * DeliverableForm, TemplateForm (solo la matriz, sin base/candidatos — una
 * plantilla no tiene actividad/periodo), TeacherAssignmentObserver y
 * SyncDeliverableRecipients — para no repetir en 3 sitios distintos "quién
 * entra, quién no por su vinculación, quién avisar por no tener vinculación".
 */
class RecipientResolver
{
    /**
     * RF2(b)/(c): la base de "todos los docentes activos" — mismo criterio
     * que ya usaba candidateTeachers() para un compromiso transversal antes
     * de este prompt (sin filtrar por programa: ver DeliverablePolicy,
     * "Coordinación no tiene, hoy, ninguna limitación por programa para
     * Entregables").
     */
    public static function allActiveTeachers(): Collection
    {
        return User::where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', RoleName::Teacher->value))
            ->orderByAccentInsensitive('name')
            ->get();
    }

    /**
     * Fase B (sin cambios de criterio, solo reutilizado aquí): excluye en
     * silencio a quien no sea elegible por fecha de vinculación o por ser
     * "del intersemestral" — ver User::isEligibleRecipientOf().
     */
    public static function eligibleByDate(
        Collection $teachers,
        bool $isIntersemester,
        Carbon|string|null $opensAt,
        Carbon|string|null $dueAt,
    ): Collection {
        return $teachers->filter(fn (User $teacher) => $teacher->isEligibleRecipientOf($isIntersemester, $opensAt, $dueAt))->values();
    }

    /**
     * RF3/RF4/RF7: sobre un conjunto ya elegible por fecha, aplica la
     * matriz de vinculación. $ruleFor recibe un EmploymentType y devuelve
     * su regla (Obligatorio/Opcional/No aplica) para este entregable.
     *
     * - "No aplica" (RF3): excluido de los destinatarios reales, sin aviso
     *   (es la regla, no una falta de dato) — ver $excludedNotApplicable.
     * - Sin vinculación (RF7): excluido SIEMPRE (no se puede saber su
     *   regla) y SÍ con aviso — ver $excludedNoEmploymentType.
     * - El resto queda incluido con su is_mandatory ya resuelto
     *   (Obligatorio -> true, Opcional -> false), editable después por
     *   fila individual (RF4) sin tocar esta matriz.
     *
     * @param  callable(EmploymentType): DeliverableEmploymentRuleType  $ruleFor
     * @return array{included: Collection<int, array{user: User, is_mandatory: bool}>, excludedNotApplicable: Collection<int, User>, excludedNoEmploymentType: Collection<int, User>}
     */
    public static function applyEmploymentMatrix(Collection $teachers, callable $ruleFor): array
    {
        $included = collect();
        $excludedNotApplicable = collect();
        $excludedNoEmploymentType = collect();

        foreach ($teachers as $teacher) {
            if ($teacher->employment_type === null) {
                $excludedNoEmploymentType->push($teacher);

                continue;
            }

            $rule = $ruleFor(EmploymentType::from($teacher->employment_type));

            if ($rule === DeliverableEmploymentRuleType::NotApplicable) {
                $excludedNotApplicable->push($teacher);

                continue;
            }

            $included->push([
                'user' => $teacher,
                'is_mandatory' => $rule === DeliverableEmploymentRuleType::Mandatory,
            ]);
        }

        return [
            'included' => $included,
            'excludedNotApplicable' => $excludedNotApplicable,
            'excludedNoEmploymentType' => $excludedNoEmploymentType,
        ];
    }
}
