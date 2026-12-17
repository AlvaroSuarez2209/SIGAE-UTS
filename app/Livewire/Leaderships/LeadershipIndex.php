<?php

namespace App\Livewire\Leaderships;

use App\Enums\RoleName;
use App\Livewire\Concerns\HasStandardPagination;
use App\Models\AcademicPeriod;
use App\Models\AuditLog;
use App\Models\Leadership;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Notifications\Leadership\LeadershipAssignedNotification;
use App\Notifications\Leadership\LeadershipReplacedNotification;
use App\Services\Leaderships\LeadershipRoleSync;
use App\Services\Mail\QueueFlusher;
use App\Services\Reviews\ReviewerResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Líderes')]
class LeadershipIndex extends Component
{
    use HasStandardPagination, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $periodFilter = null;

    /**
     * Mismo bug/fix que ReviewInbox/DeliverableIndex: mount() pisaba
     * siempre $periodFilter con el periodo activo — "Todos los
     * periodos" nunca sobrevivía a un "Volver" ni a una recarga.
     */
    public function mount(): void
    {
        if (! request()->has('periodFilter')) {
            $this->periodFilter = AcademicPeriod::where('status', 'active')->value('id');
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingPeriodFilter(): void
    {
        $this->resetPage();
    }

    public function endNow(Leadership $leadership): void
    {
        if (! $leadership->ends_at) {
            $leadership->update(['ends_at' => now()->toDateString()]);
            LeadershipRoleSync::syncFor($leadership->user);
        }
    }

    /**
     * Revisión de la directora, punto 5 (fase D): "Reemplazar/Designar
     * líder" — el liderazgo sobre el que se hace clic solo presta su
     * ámbito (programa/actividad/periodo); confirmReplace() busca de
     * nuevo cuál es el liderazgo abierto (ends_at null) real de ese
     * ámbito, que puede ser este mismo u otro distinto a esta fecha.
     */
    public ?Leadership $replaceTarget = null;

    public ?int $replace_user_id = null;

    public string $replace_effective_date = '';

    public string $replace_reason = '';

    public function openReplace(Leadership $leadership): void
    {
        $this->resetErrorBag();
        $this->replaceTarget = $leadership->load(['programUnit', 'activity', 'academicPeriod']);
        $this->replace_user_id = null;
        $this->replace_effective_date = now()->toDateString();
        $this->replace_reason = '';
    }

    public function closeReplace(): void
    {
        $this->resetErrorBag();
        $this->replaceTarget = null;
    }

    /**
     * El liderazgo ABIERTO (ends_at null) del mismo ámbito que
     * $reference, si existe — mismo criterio de "vigente hoy" que ya
     * usa <x-leadership-index> para ofrecer "Finalizar" (ends_at null,
     * sin mirar starts_at): no es necesariamente $reference mismo (p.
     * ej. si se hizo clic en una fila ya finalizada de ese ámbito para
     * "Designar líder").
     */
    /**
     * Clave de ámbito usada tanto aquí como en la vista para decidir si
     * dos liderazgos (uno de la tabla, otro de $openScopeKeys) son del
     * MISMO ámbito — programa + periodo + el único de los 4 niveles de
     * RF1 que tenga valor (ver Leadership::level()/scopeAtLevel()).
     */
    public static function scopeKey(Leadership $leadership): string
    {
        return "{$leadership->program_unit_id}|{$leadership->academic_period_id}|{$leadership->activity_id}|{$leadership->subcomponent_id}|{$leadership->component_id}";
    }

    /**
     * RF7: actividades sin ningún líder vigente en este momento, para el
     * periodo filtrado — si no hay un periodo concreto seleccionado
     * ("Todos los periodos"), no se calcula (el ámbito sería demasiado
     * amplio para tener sentido en una sola lista). Una actividad puede
     * aparecer varias veces si tiene asignaciones en más de un programa.
     */
    private function activitiesWithoutLeader(): Collection
    {
        if (! $this->periodFilter) {
            return collect();
        }

        return TeacherAssignment::where('academic_period_id', $this->periodFilter)
            ->with(['activity.component', 'programUnit'])
            ->get()
            ->unique(fn (TeacherAssignment $assignment) => "{$assignment->activity_id}|{$assignment->program_unit_id}")
            ->filter(fn (TeacherAssignment $assignment) => $assignment->activity->no_leader
                || ! ReviewerResolver::hasAnyLeaderCovering($assignment, $assignment->activity))
            ->map(fn (TeacherAssignment $assignment) => [
                'activity' => $assignment->activity,
                'programUnit' => $assignment->programUnit,
            ])
            ->values();
    }

    private function openLeadershipForScope(Leadership $reference): ?Leadership
    {
        return Leadership::query()
            ->where('program_unit_id', $reference->program_unit_id)
            ->where('academic_period_id', $reference->academic_period_id)
            ->atLevel($reference->activity_id, $reference->subcomponent_id, $reference->component_id)
            ->whereNull('ends_at')
            ->with('user')
            ->latest('starts_at')
            ->first();
    }

    public function confirmReplace(): void
    {
        if (! $this->replaceTarget) {
            return;
        }

        // Livewire re-hidrata $replaceTarget por id en cada request —
        // nunca conserva las relaciones cargadas en openReplace() de la
        // petición anterior.
        $scope = $this->replaceTarget->loadMissing(['programUnit', 'activity', 'academicPeriod']);

        if (! in_array($scope->academicPeriod->status->value, ['planning', 'active'], true)) {
            $this->addError('replace_effective_date', 'Este periodo está cerrado y no admite modificaciones ordinarias.');

            return;
        }

        $current = $this->openLeadershipForScope($scope);

        $rules = [
            'replace_user_id' => ['required', 'exists:users,id'],
            'replace_effective_date' => ['required', 'date'],
            'replace_reason' => ['nullable', 'string', 'max:1000'],
        ];

        if ($current) {
            $rules['replace_effective_date'][] = 'after_or_equal:'.$current->starts_at->toDateString();
        }

        $data = $this->validate($rules, [
            'replace_effective_date.after_or_equal' => 'La fecha efectiva no puede ser anterior al inicio del liderazgo vigente.',
        ]);

        // Reemplazar por el mismo líder actual no traslapa por fecha (el
        // vigente cierra el día antes de que el nuevo empiece), así que
        // Leadership::overlapping() no lo detectaría — se revisa aparte,
        // directamente contra el usuario del liderazgo vigente.
        if ($current && (int) $data['replace_user_id'] === $current->user_id) {
            $this->addError('replace_user_id', 'El nuevo líder es el mismo que el actual; elige otra persona.');

            return;
        }

        // Rama "Designar" (sin liderazgo vigente que cerrar): mismo
        // chequeo de duplicado que LeadershipForm::save().
        if (! $current && Leadership::overlapping((int) $data['replace_user_id'], $scope->activity_id, $scope->subcomponent_id, $scope->component_id, $scope->program_unit_id, $scope->academic_period_id, $data['replace_effective_date'], null)) {
            $this->addError('replace_user_id', 'Este usuario ya lidera este ámbito en este programa y periodo.');

            return;
        }

        $previousLeaderName = $current?->user?->name;
        $previousLeaderUser = $current?->user;
        $newUser = User::findOrFail($data['replace_user_id']);

        $newLeadership = DB::transaction(function () use ($scope, $current, $data, $newUser) {
            if ($current) {
                $current->update(['ends_at' => Carbon::parse($data['replace_effective_date'])->subDay()->toDateString()]);
            }

            $newLeadership = Leadership::create([
                'user_id' => $newUser->id,
                'activity_id' => $scope->activity_id,
                'subcomponent_id' => $scope->subcomponent_id,
                'component_id' => $scope->component_id,
                'program_unit_id' => $scope->program_unit_id,
                'academic_period_id' => $scope->academic_period_id,
                'starts_at' => $data['replace_effective_date'],
                'ends_at' => null,
            ]);

            LeadershipRoleSync::syncFor($newUser);

            AuditLog::record('leadership_replaced', $newLeadership, array_filter([
                'program_unit' => $scope->programUnit->name,
                'activity' => $scope->activity?->name,
                'academic_period' => $scope->academicPeriod->name,
                'previous_leader' => $current?->user?->name,
                'new_leader' => $newUser->name,
                'effective_date' => $data['replace_effective_date'],
                'reason' => $data['replace_reason'] ?: null,
            ], fn ($value) => $value !== null));

            return $newLeadership;
        });

        // RF4: si el liderazgo que se acaba de cerrar era el último
        // vigente del líder anterior, pierde el rol — nunca el rol
        // Docente, que esto no toca (ver LeadershipRoleSync).
        if ($previousLeaderUser) {
            LeadershipRoleSync::syncFor($previousLeaderUser);
        }

        // Evita volver a consultar lo que ya se tiene en memoria ($scope,
        // $newUser) — y de paso evita disparar una carga perezosa de
        // estas relaciones bajo Model::preventLazyLoading() (activo en
        // local).
        $newLeadership->setRelation('user', $newUser);
        $newLeadership->setRelation('programUnit', $scope->programUnit);
        $newLeadership->setRelation('activity', $scope->activity);
        $newLeadership->setRelation('academicPeriod', $scope->academicPeriod);

        $newUser->notify(new LeadershipAssignedNotification($newLeadership));

        $this->notifyCoordination($newLeadership, $previousLeaderName);

        QueueFlusher::deferFlush();

        session()->flash('status', $previousLeaderName ? 'Líder reemplazado correctamente.' : 'Líder designado correctamente.');

        $this->closeReplace();
    }

    /**
     * Nunca al propio nuevo líder dos veces, aunque también tenga rol
     * Coordinación (ya recibió LeadershipAssignedNotification arriba).
     */
    private function notifyCoordination(Leadership $leadership, ?string $previousLeaderName): void
    {
        /** @var Collection<int, User> $coordinationUsers */
        $coordinationUsers = User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Coordination->value))
            ->where('is_active', true)
            ->where('id', '!=', $leadership->user_id)
            ->get();

        foreach ($coordinationUsers as $coordinationUser) {
            $coordinationUser->notify(new LeadershipReplacedNotification($leadership, $previousLeaderName, $this->replace_reason ?: null));
        }
    }

    public function render()
    {
        $leaderships = Leadership::query()
            ->select('leaderships.*')
            ->join('users', 'users.id', '=', 'leaderships.user_id')
            ->with(['user', 'activity.component', 'subcomponent.component', 'component', 'programUnit', 'academicPeriod'])
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('users.name', $this->search))
            ->when($this->periodFilter, fn ($query) => $query->where('leaderships.academic_period_id', $this->periodFilter))
            // Lote de ajustes "más reciente primero": created_at del
            // propio liderazgo, no el nombre del líder ni starts_at —
            // pedido explícitamente para esta tabla.
            ->orderByDesc('leaderships.created_at')
            ->orderByDesc('leaderships.id')
            ->paginate(self::PER_PAGE);

        // Fase D: ámbitos (programa+actividad+periodo) que HOY tienen un
        // liderazgo abierto (ends_at null) — una sola consulta para que
        // la vista decida, fila por fila, si el ámbito de esa fila ya
        // tiene a alguien al mando (entonces esa fila concreta solo
        // ofrece "Reemplazar líder" si ELLA es la abierta) o si nadie lo
        // tiene (la fila más relevante de ese ámbito ofrece "Designar
        // líder").
        $openScopeKeys = Leadership::whereNull('ends_at')
            ->get(['program_unit_id', 'activity_id', 'subcomponent_id', 'component_id', 'academic_period_id'])
            ->map(fn ($l) => self::scopeKey($l))
            ->unique();

        return view('livewire.leaderships.leadership-index', [
            'leaderships' => $leaderships,
            'activitiesWithoutLeader' => $this->activitiesWithoutLeader(),
            'periods' => AcademicPeriod::orderByDesc('start_date')->get(),
            'openScopeKeys' => $openScopeKeys,
            'leaders' => User::where('is_active', true)->orderByAccentInsensitive('name')->get(),
        ]);
    }
}
