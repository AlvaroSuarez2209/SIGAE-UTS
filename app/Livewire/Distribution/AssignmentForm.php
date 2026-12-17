<?php

namespace App\Livewire\Distribution;

use App\Enums\EmploymentType;
use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\EmploymentTypeHourLimit;
use App\Models\ProgramUnit;
use App\Models\TeacherAssignment;
use App\Models\TeacherPeriodExtraMinutes;
use App\Models\User;
use App\Rules\CoordinatorOwnProgramUnit;
use App\Services\Distribution\DuplicateAssignmentException;
use App\Services\Distribution\HourBudget;
use App\Services\Distribution\WeeklyHourLimitExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class AssignmentForm extends Component
{
    public ?TeacherAssignment $assignment = null;

    /**
     * Mismo patrón que LeadershipForm: solo recibe estos filtros por la
     * URL (puestos ahí por los enlaces de AssignmentIndex) y los
     * reenvía en "Cancelar" y en el redirect de save().
     */
    #[Url]
    public string $search = '';

    #[Url]
    public ?int $periodFilter = null;

    public function distributionIndexUrl(): string
    {
        return route('distribution.index', ['search' => $this->search, 'periodFilter' => $this->periodFilter ?? '']);
    }

    public ?int $user_id = null;

    public ?int $academic_period_id = null;

    public ?int $activity_id = null;

    public ?int $program_unit_id = null;

    public string $assigned_hours = '';

    public string $notes = '';

    public bool $periodLocked = false;

    /**
     * Prompt 1 (horas con decimales), RF4: la fracción adicional (0/15/30
     * min) es por docente+periodo, no por esta asignación — se sincroniza
     * con updatedUserId()/updatedAcademicPeriodId() cada vez que cualquiera
     * de los dos cambia, nunca con el guardado normal de save(). Ya no se
     * fija una sola vez: se puede editar o dejar en "Sin fracción" (0)
     * mientras el periodo no esté cerrado (ver saveExtraMinutes()). ''
     * significa "aún no se puede saber" (falta elegir docente o periodo),
     * nunca se envía así al validar.
     */
    public string $extraMinutes = '';

    /**
     * true si ya existe una fila en teacher_period_extra_minutes para este
     * docente+periodo — solo cambia el texto del botón ("Fijar"/"Guardar
     * fracción"), ya no bloquea nada (ver docblock de $extraMinutes).
     */
    public bool $extraMinutesAlreadySet = false;

    /**
     * Revisión de la directora: advertencia en vivo (nunca bloqueante,
     * ver save()) — "Docente sin tipo de vinculación" no es un error de
     * este formulario, es un dato que falta en Usuarios.
     */
    public function selectedTeacherHasNoEmploymentType(): bool
    {
        if (! $this->user_id) {
            return false;
        }

        $teacher = User::find($this->user_id);

        return $teacher !== null && $teacher->employment_type === null;
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase B): aviso en vivo
     * (nunca bloqueante, ver REGLAS del prompt B) para un docente de 4
     * meses — los entregables de esta actividad solo le llegarán si su
     * rango opens_at..due_at se cruza con su vinculación (ver
     * User::isEligibleRecipientOf(), que aplica la exclusión real y
     * silenciosa al resolver destinatarios). Null si no aplica (no hay
     * docente elegido, o su vinculación no es de 4 meses).
     */
    public function fourMonthEmploymentWarning(): ?string
    {
        if (! $this->user_id) {
            return null;
        }

        $teacher = User::find($this->user_id);

        if (! $teacher || $teacher->employment_type === null) {
            return null;
        }

        $employmentType = EmploymentType::from($teacher->employment_type);

        if (! $employmentType->isDateBound()) {
            return null;
        }

        $label = $employmentType === EmploymentType::Catedra ? 'de Cátedra' : 'de 4 meses';

        if (! $teacher->employment_starts_at || ! $teacher->employment_ends_at) {
            return "Este docente tiene vinculación {$label} sin fechas definidas: mientras no se definan en su perfil, recibirá los entregables de esta actividad sin restricción por fecha.";
        }

        return "Este docente tiene vinculación {$label} ({$teacher->employment_starts_at->toReadable()} a {$teacher->employment_ends_at->toReadable()}). Solo recibirá los entregables de esta actividad cuyo rango de fechas se cruce con esa vinculación.";
    }

    public function mount(?TeacherAssignment $teacherAssignment = null): void
    {
        $this->assignment = $teacherAssignment?->exists ? $teacherAssignment : null;

        if ($this->assignment) {
            if (auth()->user()->isRestrictedToOwnProgramUnit()
                && $this->assignment->program_unit_id !== auth()->user()->program_unit_id) {
                abort(403);
            }

            $this->user_id = $this->assignment->user_id;
            $this->academic_period_id = $this->assignment->academic_period_id;
            $this->activity_id = $this->assignment->activity_id;
            $this->program_unit_id = $this->assignment->program_unit_id;
            // RF1/RF8: precarga sin ceros sobrantes (5.33, 4, 0.5) — el
            // cast decimal:2 del modelo siempre da 2 decimales exactos.
            $this->assigned_hours = rtrim(rtrim((string) $this->assignment->assigned_hours, '0'), '.');
            $this->notes = (string) $this->assignment->notes;
            $this->periodLocked = in_array($this->assignment->academicPeriod->status->value, ['closed', 'archived']);
        } elseif (auth()->user()->isRestrictedToOwnProgramUnit()) {
            $this->program_unit_id = auth()->user()->program_unit_id;
        }

        $this->syncExtraMinutes();
    }

    public function coordinatorHasNoProgramUnit(): bool
    {
        return auth()->user()->isRestrictedToOwnProgramUnit() && auth()->user()->program_unit_id === null;
    }

    public function updatedUserId(): void
    {
        $this->syncExtraMinutes();
    }

    public function updatedAcademicPeriodId(): void
    {
        $this->syncExtraMinutes();
    }

    private function syncExtraMinutes(): void
    {
        if (! $this->user_id || ! $this->academic_period_id) {
            $this->extraMinutes = '';
            $this->extraMinutesAlreadySet = false;

            return;
        }

        $existing = TeacherPeriodExtraMinutes::where('user_id', $this->user_id)
            ->where('academic_period_id', $this->academic_period_id)
            ->value('extra_minutes');

        $this->extraMinutesAlreadySet = $existing !== null;
        $this->extraMinutes = $existing !== null ? (string) $existing : '0';
    }

    /**
     * Prompt 1, RF1: admite coma o punto al escribir ("5,33" o "5.33") —
     * se normaliza a punto en cuanto el campo cambia, para que save()
     * siempre trabaje sobre el mismo formato. La validación de save() es
     * la que de verdad exige el resto de reglas (hasta 2 decimales, entre
     * 0,01 y 99,99); esto solo normaliza el separador decimal.
     */
    public function updatedAssignedHours(): void
    {
        $this->assigned_hours = str_replace(',', '.', trim($this->assigned_hours));
    }

    /**
     * Prompt 1, RF10: total semanal, tope, horas disponibles y acumulado
     * del semestre del docente en el periodo seleccionado, incluyendo el
     * valor en curso del campo (aunque no se haya guardado) y la fracción
     * adicional ya fijada — los 4 números se calculan juntos para que
     * siempre sean consistentes entre sí. Null si falta elegir
     * docente/periodo, el docente no tiene vinculación, o no hay tope
     * configurado para ella (ver selectedTeacherHasNoEmploymentType(),
     * que muestra su propia advertencia en la vista en esos casos).
     *
     * @return array{totalLabel: string, limitLabel: string, availableLabel: string, semesterLabel: string, percentage: int, overLimit: bool, warningExceeded: bool}|null
     */
    public function weeklySummary(): ?array
    {
        if (! $this->user_id || ! $this->academic_period_id) {
            return null;
        }

        $teacher = User::find($this->user_id);

        if (! $teacher || $teacher->employment_type === null) {
            return null;
        }

        $employmentLimit = EmploymentTypeHourLimit::where('employment_type', $teacher->employment_type)->first();

        if ($employmentLimit === null) {
            return null;
        }

        $employmentType = EmploymentType::from($teacher->employment_type);

        $existingHundredths = $this->existingHundredthsForTeacherInPeriod(
            (int) $this->user_id,
            (int) $this->academic_period_id,
            $this->assignment?->id,
        );

        $previewHundredths = $this->currentFieldHundredthsOrZero();

        $extraMinutes = (int) (TeacherPeriodExtraMinutes::where('user_id', $this->user_id)
            ->where('academic_period_id', $this->academic_period_id)
            ->value('extra_minutes') ?? 0);

        $totalHundredths = $existingHundredths + $previewHundredths + HourBudget::extraMinutesLabelHundredths($extraMinutes);
        $limitHundredths = $this->limitHundredthsFor($employmentType, $employmentLimit->weekly_hour_limit);
        $availableHundredths = max(0, $limitHundredths - $totalHundredths);

        // RF1: solo Cátedra tiene un aviso previo no bloqueante — las demás
        // vinculaciones siempre tienen warning_hour_limit en null.
        $warningHundredths = $employmentLimit->warning_hour_limit !== null
            ? $this->limitHundredthsFor($employmentType, $employmentLimit->warning_hour_limit)
            : null;

        return [
            'totalLabel' => HourBudget::formatHundredthsAsDecimal($totalHundredths),
            'limitLabel' => HourBudget::formatHundredthsAsDecimal($limitHundredths),
            'availableLabel' => HourBudget::formatHundredthsAsDecimal($availableHundredths),
            'semesterLabel' => HourBudget::formatHundredthsAsDecimal(HourBudget::semesterHundredths($totalHundredths)),
            // Entero (sin floats): porcentaje de la barra de progreso, no
            // usado para decidir nada, solo para el ancho visual.
            'percentage' => $limitHundredths > 0 ? min(100, intdiv($totalHundredths * 100, $limitHundredths)) : 0,
            'overLimit' => $totalHundredths > $limitHundredths,
            'warningExceeded' => $warningHundredths !== null && $totalHundredths > $warningHundredths,
        ];
    }

    /**
     * RF1: el tope de EmploymentTypeHourLimit a centihoras de hora
     * académica — para Cátedra (hasAcademicHourLimit()) el valor guardado
     * YA está en horas académicas, así que se multiplica x100 directo;
     * para el resto se convierte desde horas de 60 min, igual que siempre
     * (HourBudget::weeklyLimitHundredths()). $limit puede ser el tope real
     * (weekly_hour_limit) o el de aviso (warning_hour_limit) — misma
     * conversión para ambos.
     */
    private function limitHundredthsFor(EmploymentType $employmentType, int $limit): int
    {
        return $employmentType->hasAcademicHourLimit() ? $limit * 100 : HourBudget::weeklyLimitHundredths($limit);
    }

    /**
     * Mismo criterio que limitHundredthsFor(), pero en centiminutos — la
     * unidad exacta en la que checkWeeklyLimitOrFail() decide bloquear.
     */
    private function limitCentiminutesFor(EmploymentType $employmentType, int $limit): int
    {
        return $employmentType->hasAcademicHourLimit()
            ? HourBudget::catedraLimitCentiminutes($limit)
            : HourBudget::weeklyLimitCentiminutes($limit);
    }

    /**
     * Centihoras del valor actual del campo, o 0 si todavía no es un
     * número válido (formato incompleto, más de 2 decimales, fuera de
     * 0,01-99,99) — para no romper weeklySummary() mientras el usuario
     * sigue escribiendo.
     */
    private function currentFieldHundredthsOrZero(): int
    {
        $normalized = str_replace(',', '.', trim($this->assigned_hours));

        if (! preg_match('/^\d{1,2}(\.\d{1,2})?$/', $normalized)) {
            return 0;
        }

        $value = (float) $normalized;

        if ($value < 0.01 || $value > 99.99) {
            return 0;
        }

        return HourBudget::hundredthsFromDecimalString($normalized);
    }

    /**
     * Suma, en centihoras de hora académica (enteras, sin floats), las
     * asignaciones existentes del docente en el periodo dado — en TODOS
     * los programas (RF5: "todos los programas"), excluyendo
     * $excludeAssignmentId si se está editando esa misma asignación (RF6).
     * Cada valor se lee a través del modelo (cast decimal:2, siempre
     * string) para no depender de cómo el driver de BD devuelva un SUM()
     * agregado.
     */
    private function existingHundredthsForTeacherInPeriod(int $userId, int $academicPeriodId, ?int $excludeAssignmentId): int
    {
        return TeacherAssignment::query()
            ->where('user_id', $userId)
            ->where('academic_period_id', $academicPeriodId)
            ->when($excludeAssignmentId, fn ($query) => $query->whereKeyNot($excludeAssignmentId))
            ->get(['assigned_hours'])
            ->sum(fn (TeacherAssignment $row) => HourBudget::hundredthsFromDecimalString((string) $row->assigned_hours));
    }

    /**
     * Prompt 1, RF5/RF7: valida el tope semanal del docente en el periodo
     * — suma de TODAS sus asignaciones existentes (en todos los programas,
     * excluyendo $excludeAssignmentId si corresponde) más
     * $previewAssignmentHundredths (la asignación que se está guardando;
     * 0 si lo que cambia es solo la fracción) y $extraMinutes (la fracción
     * ya fijada, o la nueva si lo que se guarda es la fracción). La
     * decisión se toma en CENTIMINUTOS exactos (HourBudget::
     * centiminutesFromHundredths()/centiminutesFromExtraMinutes()), nunca
     * redondeando antes de comparar. El mensaje se arma en CENTIHORAS
     * (HourBudget::weeklyLimitHundredths(), con la fracción en su etiqueta
     * aproximada ya usada en pantalla), coherente con RF8.
     *
     * No bloquea si el docente no tiene vinculación o no hay tope
     * configurado — mismo criterio que selectedTeacherHasNoEmploymentType().
     */
    private function checkWeeklyLimitOrFail(
        User $teacher,
        int $academicPeriodId,
        int $previewAssignmentHundredths,
        int $extraMinutes,
        ?int $excludeAssignmentId,
    ): void {
        if ($teacher->employment_type === null) {
            return;
        }

        $limit = EmploymentTypeHourLimit::where('employment_type', $teacher->employment_type)->value('weekly_hour_limit');

        if ($limit === null) {
            return;
        }

        $employmentType = EmploymentType::from($teacher->employment_type);

        $existingHundredths = $this->existingHundredthsForTeacherInPeriod($teacher->id, $academicPeriodId, $excludeAssignmentId);
        $totalHundredths = $existingHundredths + $previewAssignmentHundredths;

        $totalCentiminutes = HourBudget::centiminutesFromHundredths($totalHundredths)
            + HourBudget::centiminutesFromExtraMinutes($extraMinutes);
        $limitCentiminutes = $this->limitCentiminutesFor($employmentType, $limit);

        if ($totalCentiminutes <= $limitCentiminutes) {
            return;
        }

        $displayTotalHundredths = $totalHundredths + HourBudget::extraMinutesLabelHundredths($extraMinutes);
        $limitHundredths = $this->limitHundredthsFor($employmentType, $limit);
        $excessHundredths = max(0, $displayTotalHundredths - $limitHundredths);

        throw new WeeklyHourLimitExceededException(
            'Con esta asignación el docente llega a '.HourBudget::formatHundredthsAsDecimal($displayTotalHundredths).
            ' horas académicas y su tope es '.HourBudget::formatHundredthsAsDecimal($limitHundredths).
            '. Reduce '.HourBudget::formatHundredthsAsDecimal($excessHundredths).'.'
        );
    }

    /**
     * Acción independiente de save(): fija o actualiza la fracción
     * adicional del docente+periodo (RF4 — ya no se fija una sola vez,
     * se puede editar o dejar en "Sin fracción" mientras el periodo esté
     * abierto; la confirmación la pide la vista con <x-confirm-modal>).
     * Misma validación del tope que save() (RF7), con el mismo bloqueo
     * por fila de usuario para evitar una carrera con un guardado
     * simultáneo (ver save()).
     */
    public function saveExtraMinutes(): void
    {
        if ($this->periodLocked) {
            $this->addError('extraMinutes', 'Este periodo está cerrado y no admite modificaciones ordinarias.');

            return;
        }

        $this->validate([
            'user_id' => ['required', 'exists:users,id'],
            'academic_period_id' => [
                'required',
                Rule::exists('academic_periods', 'id')->whereIn('status', ['planning', 'active']),
            ],
            'extraMinutes' => ['required', Rule::in(array_map('strval', HourBudget::VALID_EXTRA_MINUTES))],
        ]);

        try {
            DB::transaction(function (): void {
                $teacher = User::whereKey($this->user_id)->lockForUpdate()->firstOrFail();

                $this->checkWeeklyLimitOrFail(
                    $teacher,
                    (int) $this->academic_period_id,
                    previewAssignmentHundredths: 0,
                    extraMinutes: (int) $this->extraMinutes,
                    excludeAssignmentId: null,
                );

                TeacherPeriodExtraMinutes::updateOrCreate(
                    ['user_id' => $this->user_id, 'academic_period_id' => $this->academic_period_id],
                    ['extra_minutes' => (int) $this->extraMinutes],
                );
            });
        } catch (WeeklyHourLimitExceededException $e) {
            $this->addError('extraMinutes', $e->getMessage());

            return;
        }

        $this->extraMinutesAlreadySet = true;

        session()->flash('status', 'Fracción adicional actualizada correctamente.');
    }

    public function save(): void
    {
        if ($this->periodLocked) {
            $this->addError('academic_period_id', 'Este periodo está cerrado y no admite modificaciones ordinarias.');

            return;
        }

        if ($this->coordinatorHasNoProgramUnit()) {
            $this->addError('program_unit_id', 'Tu usuario no tiene un programa asignado; contacta al administrador.');

            return;
        }

        // RF1: normaliza coma a punto aquí también, sin depender de que
        // updatedAssignedHours() se haya disparado (p. ej. ->call('save')
        // directo en pruebas sin pasar por ->set()).
        $this->assigned_hours = str_replace(',', '.', trim($this->assigned_hours));

        $data = $this->validate([
            'user_id' => ['required', 'exists:users,id'],
            'academic_period_id' => [
                'required',
                Rule::exists('academic_periods', 'id')->whereIn('status', ['planning', 'active']),
            ],
            'activity_id' => ['required', 'exists:activities,id'],
            'program_unit_id' => ['required', 'exists:program_units,id', new CoordinatorOwnProgramUnit(auth()->user())],
            // Prompt 1, RF1: de 0,01 a 99,99, hasta 2 decimales, con coma o
            // punto (ya normalizado arriba) — 'bail' corta en la primera
            // regla que falle para no apilar varios mensajes.
            'assigned_hours' => ['bail', 'required', 'regex:/^\d{1,2}(\.\d{1,2})?$/', 'numeric', 'min:0.01', 'max:99.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'academic_period_id.exists' => 'El periodo seleccionado no admite nuevas asignaciones (está cerrado o archivado).',
            'assigned_hours.regex' => 'Escribe un número mayor que 0, con máximo dos decimales.',
            'assigned_hours.min' => 'Escribe un número mayor que 0, con máximo dos decimales.',
            'assigned_hours.max' => 'Escribe un número mayor que 0, con máximo dos decimales.',
        ]);

        $data['notes'] = $data['notes'] ?: null;

        $duplicateExists = TeacherAssignment::query()
            ->where('user_id', $data['user_id'])
            ->where('academic_period_id', $data['academic_period_id'])
            ->where('activity_id', $data['activity_id'])
            ->where('program_unit_id', $data['program_unit_id'])
            ->when($this->assignment, fn ($query) => $query->whereKeyNot($this->assignment->id))
            ->exists();

        if ($duplicateExists) {
            $this->addError('activity_id', 'Ya existe una asignación idéntica para este docente en este periodo.');

            return;
        }

        $assignmentId = $this->assignment?->id;

        try {
            DB::transaction(function () use ($data, $assignmentId): void {
                $teacher = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();

                // Repite la comprobación de duplicado ya con el candado sobre
                // la fila del docente: la hecha arriba (antes de la
                // transacción) solo evita el caso normal; un doble clic puede
                // hacer que dos guardados simultáneos pasen ambos esa
                // comprobación antes de que ninguno haya guardado todavía.
                $stillDuplicate = TeacherAssignment::query()
                    ->where('user_id', $data['user_id'])
                    ->where('academic_period_id', $data['academic_period_id'])
                    ->where('activity_id', $data['activity_id'])
                    ->where('program_unit_id', $data['program_unit_id'])
                    ->when($assignmentId, fn ($query) => $query->whereKeyNot($assignmentId))
                    ->exists();

                if ($stillDuplicate) {
                    throw new DuplicateAssignmentException();
                }

                $extraMinutes = (int) (TeacherPeriodExtraMinutes::where('user_id', $data['user_id'])
                    ->where('academic_period_id', $data['academic_period_id'])
                    ->value('extra_minutes') ?? 0);

                $this->checkWeeklyLimitOrFail(
                    $teacher,
                    (int) $data['academic_period_id'],
                    previewAssignmentHundredths: HourBudget::hundredthsFromDecimalString($data['assigned_hours']),
                    extraMinutes: $extraMinutes,
                    excludeAssignmentId: $assignmentId,
                );

                if ($this->assignment) {
                    $this->assignment->update($data);
                } else {
                    TeacherAssignment::create($data);
                }
            });
        } catch (WeeklyHourLimitExceededException $e) {
            $this->addError('assigned_hours', $e->getMessage());

            return;
        } catch (DuplicateAssignmentException) {
            $this->addError('activity_id', 'Ya existe una asignación idéntica para este docente en este periodo.');

            return;
        }

        session()->flash('status', 'Asignación guardada correctamente.');

        $this->redirect($this->distributionIndexUrl(), navigate: false);
    }

    public function render()
    {
        return view('livewire.distribution.assignment-form', [
            'teachers' => User::where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->where('name', RoleName::Teacher->value))
                ->orderByAccentInsensitive('name')
                ->get(),
            'periods' => AcademicPeriod::whereIn('status', ['planning', 'active'])
                ->orWhere('id', $this->academic_period_id)
                ->orderByDesc('start_date')
                ->get(),
            'activities' => Activity::with(['component', 'subcomponent'])
                ->where('is_active', true)
                ->orWhere('id', $this->activity_id)
                ->orderedByHierarchy()
                ->get(),
            'programUnits' => auth()->user()->isRestrictedToOwnProgramUnit()
                ? ProgramUnit::where('id', auth()->user()->program_unit_id)->get()
                : ProgramUnit::where('is_active', true)
                    ->orWhere('id', $this->program_unit_id)
                    ->orderByAccentInsensitive('name')
                    ->get(),
        ])->title($this->assignment ? 'Editar asignación' : 'Nueva asignación');
    }
}
