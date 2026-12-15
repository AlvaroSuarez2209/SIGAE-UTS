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
use App\Services\Distribution\HourBudget;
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
     * Segunda revisión de la directora, punto 5: la fracción adicional
     * (0/15/30 min) es por docente+periodo, no por esta asignación — se
     * sincroniza con updatedUserId()/updatedAcademicPeriodId() cada vez
     * que cualquiera de los dos cambia, nunca con el guardado normal de
     * save(). '' significa "aún no se puede saber" (falta elegir docente
     * o periodo), nunca se envía así al validar.
     */
    public string $extraMinutes = '';

    /**
     * true si ya existe una fila en teacher_period_extra_minutes para
     * este docente+periodo — la fracción solo se fija una vez, ver
     * saveExtraMinutes().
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

        if (! EmploymentType::from($teacher->employment_type)->isFourMonth()) {
            return null;
        }

        if (! $teacher->employment_starts_at || ! $teacher->employment_ends_at) {
            return 'Este docente tiene vinculación de 4 meses sin fechas definidas: mientras no se definan en su perfil, recibirá los entregables de esta actividad sin restricción por fecha.';
        }

        return "Este docente tiene vinculación de 4 meses ({$teacher->employment_starts_at->toReadable()} a {$teacher->employment_ends_at->toReadable()}). Solo recibirá los entregables de esta actividad cuyo rango de fechas se cruce con esa vinculación.";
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
     * Acción independiente de save(): fija la fracción adicional del
     * docente+periodo UNA sola vez — si ya existe una fila, se rechaza en
     * vez de sobrescribirla (ver docblock de $extraMinutesAlreadySet).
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

        if ($this->extraMinutesAlreadySet) {
            $this->addError('extraMinutes', 'La fracción adicional de este docente en este periodo ya fue fijada y no se puede cambiar.');

            return;
        }

        TeacherPeriodExtraMinutes::create([
            'user_id' => $this->user_id,
            'academic_period_id' => $this->academic_period_id,
            'extra_minutes' => (int) $this->extraMinutes,
        ]);

        $this->extraMinutesAlreadySet = true;

        session()->flash('status', 'Fracción adicional fijada correctamente.');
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

        $data = $this->validate([
            'user_id' => ['required', 'exists:users,id'],
            'academic_period_id' => [
                'required',
                Rule::exists('academic_periods', 'id')->whereIn('status', ['planning', 'active']),
            ],
            'activity_id' => ['required', 'exists:activities,id'],
            'program_unit_id' => ['required', 'exists:program_units,id', new CoordinatorOwnProgramUnit(auth()->user())],
            // Segunda revisión de la directora, punto 5: horas académicas
            // (45 min) ENTERAS — ya no "40.5", la fracción adicional vive
            // aparte, una sola vez por docente+periodo (ver
            // saveExtraMinutes()), nunca por actividad.
            'assigned_hours' => ['required', 'integer', 'min:1', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'academic_period_id.exists' => 'El periodo seleccionado no admite nuevas asignaciones (está cerrado o archivado).',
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

        // Segunda revisión de la directora, punto 5: tope semanal de horas
        // por tipo de vinculación, en MINUTOS — suma todas las asignaciones
        // del docente en el periodo (no solo las de esta actividad,
        // excluyendo la que se está editando) más su fracción adicional
        // fija (ver App\Models\TeacherPeriodExtraMinutes), contra el tope
        // de EmploymentTypeHourLimit convertido a minutos. Llegar justo al
        // tope se acepta; sin vinculación definida, nunca se bloquea (ver
        // selectedTeacherHasNoEmploymentType(), que muestra la advertencia
        // en la vista en vez de un error).
        $teacher = User::find($data['user_id']);

        if ($teacher->employment_type !== null) {
            $limit = EmploymentTypeHourLimit::where('employment_type', $teacher->employment_type)->value('weekly_hour_limit');

            if ($limit !== null) {
                $existingAcademicHours = (int) TeacherAssignment::query()
                    ->where('user_id', $data['user_id'])
                    ->where('academic_period_id', $data['academic_period_id'])
                    ->when($this->assignment, fn ($query) => $query->whereKeyNot($this->assignment->id))
                    ->sum('assigned_hours');

                $extraMinutes = (int) (TeacherPeriodExtraMinutes::where('user_id', $data['user_id'])
                    ->where('academic_period_id', $data['academic_period_id'])
                    ->value('extra_minutes') ?? 0);

                $totalMinutes = HourBudget::academicHoursToMinutes($existingAcademicHours + (int) $data['assigned_hours'], $extraMinutes);
                $limitMinutes = HourBudget::weeklyLimitMinutes($limit);

                if ($totalMinutes > $limitMinutes) {
                    $excess = HourBudget::exceedsBy($totalMinutes, $limitMinutes);
                    $employmentTypeLabel = EmploymentType::from($teacher->employment_type)->label();

                    $this->addError('assigned_hours', "Supera el tope de {$employmentTypeLabel} ({$limitMinutes} min) por {$excess} minuto(s).");

                    return;
                }
            }
        }

        if ($this->assignment) {
            $this->assignment->update($data);
        } else {
            TeacherAssignment::create($data);
        }

        session()->flash('status', 'Asignación guardada correctamente.');

        $this->redirect($this->distributionIndexUrl(), navigate: false);
    }

    /**
     * Acumulado informativo del semestre (17 semanas, ver
     * HourBudget::SEMESTER_WEEKS) — suma TODAS las asignaciones del
     * docente en el periodo seleccionado (sin excluir esta ni incluir la
     * fracción adicional en el total mostrado por separado), para que
     * Coordinación vea de un vistazo a cuánto equivale la semana en el
     * semestre completo. Null si falta elegir docente o periodo.
     */
    public function semesterAccumulatedLabel(): ?string
    {
        if (! $this->user_id || ! $this->academic_period_id) {
            return null;
        }

        $weeklyAcademicHours = (int) TeacherAssignment::query()
            ->where('user_id', $this->user_id)
            ->where('academic_period_id', $this->academic_period_id)
            ->when($this->assignment, fn ($query) => $query->whereKeyNot($this->assignment->id))
            ->sum('assigned_hours');

        $weeklyMinutes = HourBudget::academicHoursToMinutes($weeklyAcademicHours);

        return HourBudget::describeMinutes(HourBudget::semesterMinutes($weeklyMinutes));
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
