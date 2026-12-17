<?php

namespace App\Livewire\Admin\Users;

use App\Enums\AcademicPeriodStatus;
use App\Enums\DocumentType;
use App\Enums\EmploymentType;
use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Rules\CoordinatorOwnProgramUnit;
use App\Services\PasswordPolicy;
use App\Services\PendingWorkChecker;
use App\Services\TeacherImport\TeacherImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class UserForm extends Component
{
    public ?User $user = null;

    /**
     * Mismo patrón que las demás pantallas: solo recibe estos filtros
     * por la URL (puestos ahí por los enlaces de UserIndex) y los
     * reenvía en "Cancelar" y en el redirect final de save().
     */
    #[Url]
    public string $search = '';

    #[Url]
    public string $roleFilter = '';

    public function usersIndexUrl(): string
    {
        return route('admin.users.index', ['search' => $this->search, 'roleFilter' => $this->roleFilter]);
    }

    public string $name = '';

    public string $document_number = '';

    public string $email = '';

    public string $password = '';

    public bool $is_active = true;

    public array $selectedRoles = [];

    public string $document_type = '';

    public ?int $program_unit_id = null;

    public string $employment_type = '';

    /**
     * Segunda revisión de la directora, punto 5 (fase B): fechas de
     * vinculación — editables para cualquier tipo (ver showsEmploymentType()),
     * pero solo obligatorias para los tipos de 4 meses (ver
     * employmentTypeRequiresDates() y la validación en save()).
     */
    public string $employment_starts_at = '';

    public string $employment_ends_at = '';

    public function mount(?User $user = null): void
    {
        // Livewire/the container can hand mount() a freshly instantiated,
        // non-persisted User for the nullable type-hint instead of null
        // (e.g. on the create route, which has no {user} segment) — only
        // treat it as "editing" when it's an actual persisted record.
        $this->user = $user?->exists ? $user : null;

        Gate::authorize($this->user ? 'update' : 'create', $this->user ?? User::class);

        if ($this->user) {
            $this->name = $this->user->name;
            $this->document_number = (string) $this->user->document_number;
            $this->email = $this->user->email;
            $this->is_active = $this->user->is_active;
            $this->selectedRoles = $this->user->roles->pluck('name')->all();
            $this->document_type = (string) $this->user->document_type;
            $this->program_unit_id = $this->user->program_unit_id;
            $this->employment_type = (string) $this->user->employment_type;
            $this->employment_starts_at = $this->user->employment_starts_at?->format('Y-m-d') ?? '';
            $this->employment_ends_at = $this->user->employment_ends_at?->format('Y-m-d') ?? '';
        } elseif (auth()->user()->isRestrictedToOwnProgramUnit()) {
            $this->program_unit_id = auth()->user()->program_unit_id;
        }
    }

    public function coordinatorHasNoProgramUnit(): bool
    {
        return auth()->user()->isRestrictedToOwnProgramUnit() && auth()->user()->program_unit_id === null;
    }

    /**
     * Fase B (ampliado en el prompt 4 a Cátedra): solo los tipos "con
     * fechas" (EmploymentType::isDateBound()) exigen fechas de vinculación
     * — para los demás (incluido "Sin definir") son opcionales.
     */
    public function employmentTypeRequiresDates(): bool
    {
        return EmploymentType::tryFrom($this->employment_type)?->isDateBound() ?? false;
    }

    /**
     * Revisión de la directora, puntos 7 y 8: roles que ESTE actor puede
     * marcar/desmarcar — nunca los del "lado" contrario (ver
     * UserPolicy::managedRoleNames()). Un rol que el usuario editado ya
     * tiene pero que no está aquí nunca se muestra como casilla (ver
     * lockedRoleNames()): no se puede agregar, pero tampoco se puede
     * quitar desde este formulario.
     */
    private function assignableRoleNames(): array
    {
        return app(UserPolicy::class)->managedRoleNames(auth()->user());
    }

    /**
     * Roles que el usuario editado ya tiene pero que el actor actual no
     * gestiona — se preservan tal cual al guardar (nunca se agregan ni se
     * quitan desde este formulario), para que "el Administrador sigue
     * pudiendo ver [a Docentes/Líderes/Auditores] sin romperlos" aunque ya
     * no pueda crearlos ni tocar sus roles.
     */
    private function lockedRoleNames(): array
    {
        if (! $this->user) {
            return [];
        }

        return array_values(array_diff($this->user->roles->pluck('name')->all(), $this->assignableRoleNames()));
    }

    public function assignableRoles(): Collection
    {
        return Role::whereIn('name', $this->assignableRoleNames())->orderByAccentInsensitive('label')->get();
    }

    public function lockedRoleLabels(): Collection
    {
        return Role::whereIn('name', $this->lockedRoleNames())->orderByAccentInsensitive('label')->pluck('label');
    }

    /**
     * Mismo criterio que la importación masiva (Docente y/o Líder son los
     * únicos roles para los que "tipo de documento"/"programa de
     * adscripción" tienen sentido real) — Administrador/Coordinación/
     * Auditor sin ninguno de esos dos roles no necesitan llenarlos.
     */
    public function requiresProgramInfo(): bool
    {
        return array_intersect($this->selectedRoles, [RoleName::Teacher->value, RoleName::Leader->value]) !== [];
    }

    /**
     * Tipo de vinculación: misma condición que requiresProgramInfo()
     * (solo Docente/Líder), pero NUNCA obligatorio — a diferencia de
     * document_type/program_unit_id, un valor vacío es un estado válido
     * y persistente ("Sin definir"), no algo que forzar a llenar.
     */
    public function showsEmploymentType(): bool
    {
        return $this->requiresProgramInfo();
    }

    /**
     * Aviso informativo (nunca bloqueante, ver diagnóstico): cambiar
     * `users.program_unit_id` no toca la distribución ni los liderazgos
     * reales de nadie (son tablas independientes), pero un Administrador
     * podría asumir lo contrario si esta persona ya tiene asignaciones o
     * liderazgos vigentes en el periodo activo.
     */
    public function hasVigenteAssignmentsOrLeaderships(): bool
    {
        if (! $this->user) {
            return false;
        }

        $activePeriodId = AcademicPeriod::where('status', AcademicPeriodStatus::Active)->value('id');

        if (! $activePeriodId) {
            return false;
        }

        return $this->user->teacherAssignments()->where('academic_period_id', $activePeriodId)->exists()
            || $this->user->leaderships()->where('academic_period_id', $activePeriodId)->exists();
    }

    public function save(): void
    {
        Gate::authorize($this->user ? 'update' : 'create', $this->user ?? User::class);

        $requiresProgramInfo = $this->requiresProgramInfo();

        if ($requiresProgramInfo && $this->coordinatorHasNoProgramUnit()) {
            $this->addError('program_unit_id', 'Tu usuario no tiene un programa asignado; contacta al administrador.');

            return;
        }

        // Revisión de la directora, puntos 7 y 8: selectedRoles solo puede
        // contener roles que este actor gestiona (los que de verdad puede
        // marcar/desmarcar) o roles que el usuario ya tenía fuera de ese
        // alcance (preservados tal cual, ver lockedRoleNames()) — nunca un
        // rol que el actor no gestiona Y que el usuario no tenía antes.
        // Esto es lo único que de verdad impide crear/escalar un rol fuera
        // de alcance: los checkboxes de la vista son solo presentación.
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'document_number' => ['nullable', 'string', 'max:50', Rule::unique('users', 'document_number')->ignore($this->user)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user)],
            'password' => [$this->user ? 'nullable' : 'required', PasswordPolicy::rules()],
            'is_active' => ['boolean'],
            // Closure sobre el arreglo completo, no 'selectedRoles.*', para
            // que el error quede en la clave 'selectedRoles' que ya
            // escucha @error('selectedRoles') en la vista — un rol inválido
            // con '.*' se habría guardado bajo 'selectedRoles.0' y el
            // mensaje nunca se habría mostrado.
            'selectedRoles' => [
                'required',
                'array',
                'min:1',
                function (string $attribute, array $value, \Closure $fail): void {
                    $allowed = array_merge($this->assignableRoleNames(), $this->lockedRoleNames());

                    if (array_diff($value, $allowed) !== []) {
                        $fail('Uno o más roles seleccionados no están permitidos para tu rol de acceso.');
                    }
                },
            ],
            'selectedRoles.*' => ['exists:roles,name'],
            'document_type' => [$requiresProgramInfo ? 'required' : 'nullable', Rule::in(TeacherImportService::DOCUMENT_TYPES)],
            'program_unit_id' => [$requiresProgramInfo ? 'required' : 'nullable', 'exists:program_units,id', new CoordinatorOwnProgramUnit(auth()->user())],
            // Siempre 'nullable', nunca 'required' aunque sea Docente/Líder:
            // "Sin definir" es un estado válido y persistente (ver
            // showsEmploymentType()), no algo que bloquear hasta llenar.
            'employment_type' => ['nullable', Rule::in(array_column(EmploymentType::cases(), 'value'))],
            // Fase B: solo obligatorias para los tipos de 4 meses (ver
            // employmentTypeRequiresDates()) — para los demás son
            // opcionales (nullable) aunque sí editables.
            'employment_starts_at' => [$this->employmentTypeRequiresDates() ? 'required' : 'nullable', 'date'],
            'employment_ends_at' => [$this->employmentTypeRequiresDates() ? 'required' : 'nullable', 'date', 'after_or_equal:employment_starts_at'],
        ]);

        if ($this->user && $data['is_active'] && $this->blocksRoleRemoval($data['selectedRoles'])) {
            return;
        }

        $userData = [
            'name' => $data['name'],
            'document_number' => $data['document_number'] ?: null,
            'email' => $data['email'],
            'is_active' => $data['is_active'],
            'document_type' => $data['document_type'] ?: null,
            'program_unit_id' => $data['program_unit_id'] ?: null,
            'employment_type' => $data['employment_type'] ?: null,
            'employment_starts_at' => $data['employment_starts_at'] ?: null,
            'employment_ends_at' => $data['employment_ends_at'] ?: null,
        ];

        if (! empty($data['password'])) {
            $userData['password'] = Hash::make($data['password']);
        }

        // RF15: aviso a quien asignó a este revisor, solo si esta edición
        // lo desactiva (nunca al crear ni al dejarlo activo) — mismo
        // criterio que UserIndex::toggleActive().
        $wasActiveReviewer = $this->user && $this->user->is_active && ! $userData['is_active'];

        if ($this->user) {
            $this->user->update($userData);
        } else {
            $this->user = User::create($userData);
        }

        if ($wasActiveReviewer) {
            $this->user->notifyAssignersOfReviewerDeactivation();
        }

        $roleIds = Role::whereIn('name', $data['selectedRoles'])->pluck('id');
        $this->user->roles()->sync($roleIds);

        session()->flash('status', 'Usuario guardado correctamente.');

        $this->redirect($this->usersIndexUrl(), navigate: false);
    }

    /**
     * Quitar Docente o Líder a alguien con trabajo pendiente bajo ese rol
     * dejaría evidencias/revisiones huérfanas sin nadie responsable — se
     * bloquea, no solo se advierte (mismo criterio que
     * UserIndex::toggleActive(), que aplica esta misma regla al
     * desactivar la cuenta por completo — ambas comparten el conteo vía
     * PendingWorkChecker). Solo aplica al quitar un rol existente (nunca
     * al agregar uno) y se omite si este mismo guardado además desactiva
     * la cuenta (no toca roles, así que toggleActive() ya cubre ese caso
     * por su cuenta).
     */
    private function blocksRoleRemoval(array $selectedRoleNames): bool
    {
        $removedRoleNames = array_diff($this->user->roles()->pluck('name')->all(), $selectedRoleNames);

        if (in_array(RoleName::Teacher->value, $removedRoleNames, true)) {
            $pendingCount = PendingWorkChecker::pendingEvidenceCountAsTeacher($this->user);

            if ($pendingCount > 0) {
                $this->addError('selectedRoles', $pendingCount === 1
                    ? 'No se puede quitar el rol Docente: este usuario tiene 1 evidencia pendiente (ni aprobada ni exenta). Reasígnala o resuélvela antes de quitar el rol.'
                    : "No se puede quitar el rol Docente: este usuario tiene {$pendingCount} evidencias pendientes (ni aprobadas ni exentas). Reasígnalas o resuélvelas antes de quitar el rol.");

                return true;
            }
        }

        if (in_array(RoleName::Leader->value, $removedRoleNames, true)) {
            $pendingCount = PendingWorkChecker::pendingReviewCountAsLeader($this->user);

            if ($pendingCount > 0) {
                $this->addError('selectedRoles', $pendingCount === 1
                    ? 'No se puede quitar el rol Líder: este usuario tiene 1 revisión pendiente bajo su liderazgo. Reasígnala o resuélvela antes de quitar el rol.'
                    : "No se puede quitar el rol Líder: este usuario tiene {$pendingCount} revisiones pendientes bajo su liderazgo. Reasígnalas o resuélvelas antes de quitar el rol.");

                return true;
            }
        }

        return false;
    }

    public function render()
    {
        return view('livewire.admin.users.user-form', [
            'roles' => $this->assignableRoles(),
            'programUnits' => auth()->user()->isRestrictedToOwnProgramUnit()
                ? ProgramUnit::where('id', auth()->user()->program_unit_id)->get()
                : ProgramUnit::where('is_active', true)
                    ->orWhere('id', $this->program_unit_id)
                    ->orderByAccentInsensitive('name')
                    ->get(),
            'documentTypeOptions' => collect(TeacherImportService::DOCUMENT_TYPES)
                ->mapWithKeys(fn (string $code) => [$code => DocumentType::from($code)->label()]),
            'employmentTypeOptions' => collect(EmploymentType::cases())
                ->mapWithKeys(fn (EmploymentType $case) => [$case->value => $case->label()]),
        ])->title($this->user ? 'Editar usuario' : 'Nuevo usuario');
    }
}
