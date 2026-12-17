<?php

namespace App\Livewire\Leaderships;

use App\Enums\RoleName;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\Subcomponent;
use App\Models\User;
use App\Notifications\Leadership\LeadershipAssignedNotification;
use App\Rules\CoordinatorOwnProgramUnit;
use App\Services\Leaderships\LeadershipRoleSync;
use App\Services\Mail\QueueFlusher;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component as LivewireComponent;

#[Layout('layouts.app')]
class LeadershipForm extends LivewireComponent
{
    public ?Leadership $leadership = null;

    /**
     * Mismo patrón que ReviewShow/DeliverableForm: esta pantalla nunca
     * decide estos valores, solo los recibe por la URL (puestos ahí por
     * los enlaces de LeadershipIndex) y los reenvía en "Cancelar" y en
     * el redirect de save().
     */
    #[Url]
    public string $search = '';

    #[Url]
    public ?int $periodFilter = null;

    public function leadershipsIndexUrl(): string
    {
        return route('leaderships.index', ['search' => $this->search, 'periodFilter' => $this->periodFilter ?? '']);
    }

    public ?int $user_id = null;

    public ?int $academic_period_id = null;

    public ?int $program_unit_id = null;

    /**
     * Prompt 2 (líderes por actividad y orden de revisión), RF1: cuál de
     * los 4 ámbitos se está asignando — puramente de interfaz (decide qué
     * campos mostrar), nunca se guarda tal cual. Por compatibilidad con
     * el formulario anterior a este prompt, el valor por defecto
     * 'activity' con activity_id/activity_ids vacíos sigue significando
     * "todo el programa", exactamente como antes de que existiera este
     * selector (ver save()).
     */
    public string $scopeType = 'activity';

    public ?int $activity_id = null;

    /**
     * RF2: varias actividades en un mismo formulario — solo al crear
     * (editar sigue siendo una fila a la vez, vía $activity_id). Vacío al
     * crear con scopeType 'activity' también significa "todo el
     * programa" (ver nota de $scopeType).
     */
    public array $activity_ids = [];

    public ?int $scope_component_id = null;

    public ?int $scope_subcomponent_id = null;

    /**
     * Revisión de la directora, punto 13: filtros puramente de interfaz
     * para acotar qué actividad (o, ahora, qué subcomponente) elegir —
     * nunca se guardan tal cual. Component_id también filtra el selector
     * de subcomponente-ámbito cuando scopeType es 'subcomponent'.
     */
    public ?int $component_id = null;

    public ?int $subcomponent_id = null;

    public string $starts_at = '';

    public string $ends_at = '';

    public bool $periodLocked = false;

    public function mount(?Leadership $leadership = null): void
    {
        $this->leadership = $leadership?->exists ? $leadership : null;

        // Ajustes 15-dic, prompt 1, punto 5: Coordinación no debe poder
        // abrir a editar un liderazgo de un programa que no es el suyo —
        // mismo criterio de "otro programa" que UserPolicy::canManage(),
        // pero esto no vive en una policy propia de Leadership, así que
        // se revisa aquí directamente.
        if ($this->leadership && auth()->user()->isRestrictedToOwnProgramUnit()
            && $this->leadership->program_unit_id !== auth()->user()->program_unit_id) {
            abort(403);
        }

        if ($this->leadership) {
            $this->user_id = $this->leadership->user_id;
            $this->academic_period_id = $this->leadership->academic_period_id;
            $this->program_unit_id = $this->leadership->program_unit_id;
            $this->activity_id = $this->leadership->activity_id;
            $this->scope_component_id = $this->leadership->component_id;
            $this->scope_subcomponent_id = $this->leadership->subcomponent_id;
            $this->scopeType = match (true) {
                $this->leadership->component_id !== null => 'component',
                $this->leadership->subcomponent_id !== null => 'subcomponent',
                $this->leadership->activity_id !== null => 'activity',
                default => 'program',
            };

            if ($this->activity_id) {
                $activity = Activity::find($this->activity_id);
                $this->component_id = $activity?->component_id;
                $this->subcomponent_id = $activity?->subcomponent_id;
            } elseif ($this->scope_subcomponent_id) {
                $this->component_id = Subcomponent::find($this->scope_subcomponent_id)?->component_id;
            }

            $this->starts_at = $this->leadership->starts_at->toDateString();
            $this->ends_at = $this->leadership->ends_at?->toDateString() ?? '';
            $this->periodLocked = in_array($this->leadership->academicPeriod->status->value, ['closed', 'archived']);
        } else {
            $this->starts_at = now()->toDateString();

            // Punto 2: al crear, el programa queda preseleccionado con el
            // propio de Coordinación — la vista lo muestra bloqueado (ver
            // render(), que además limita la lista a esa única opción).
            if (auth()->user()->isRestrictedToOwnProgramUnit()) {
                $this->program_unit_id = auth()->user()->program_unit_id;
            }
        }
    }

    /**
     * Punto 4: Coordinación sin programa de adscripción asignado no
     * puede crear/editar nada aquí — la vista reemplaza el formulario
     * completo por un aviso (ver leadership-form.blade.php).
     */
    public function coordinatorHasNoProgramUnit(): bool
    {
        return auth()->user()->isRestrictedToOwnProgramUnit() && auth()->user()->program_unit_id === null;
    }

    public function updatedScopeType(): void
    {
        $this->component_id = null;
        $this->subcomponent_id = null;
        $this->activity_id = null;
        $this->activity_ids = [];
        $this->scope_component_id = null;
        $this->scope_subcomponent_id = null;
    }

    public function updatedComponentId(): void
    {
        $this->subcomponent_id = null;
        $this->activity_id = null;
        $this->activity_ids = [];
        $this->scope_subcomponent_id = null;
    }

    public function updatedSubcomponentId(): void
    {
        $this->activity_id = null;
        $this->activity_ids = [];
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

        $rules = [
            'user_id' => ['required', 'exists:users,id'],
            'academic_period_id' => [
                'required',
                Rule::exists('academic_periods', 'id')->whereIn('status', ['planning', 'active']),
            ],
            'program_unit_id' => ['required', 'exists:program_units,id', new CoordinatorOwnProgramUnit(auth()->user())],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ];

        if ($this->scopeType === 'component') {
            $rules['scope_component_id'] = ['required', 'exists:components,id'];
        } elseif ($this->scopeType === 'subcomponent') {
            $rules['scope_subcomponent_id'] = ['required', 'exists:subcomponents,id'];
        } elseif ($this->scopeType === 'activity') {
            if ($this->leadership) {
                $rules['activity_id'] = ['nullable', 'exists:activities,id'];
            } else {
                $rules['activity_ids'] = ['array'];
                $rules['activity_ids.*'] = ['exists:activities,id'];
            }
        }

        $data = $this->validate($rules, [
            'academic_period_id.exists' => 'El periodo seleccionado no admite nuevos liderazgos (está cerrado o archivado).',
        ]);

        $data['ends_at'] = $data['ends_at'] ?: null;

        $scopeRows = match ($this->scopeType) {
            'component' => [['activity_id' => null, 'subcomponent_id' => null, 'component_id' => (int) $data['scope_component_id']]],
            'subcomponent' => [['activity_id' => null, 'subcomponent_id' => (int) $data['scope_subcomponent_id'], 'component_id' => null]],
            'activity' => $this->leadership
                ? [['activity_id' => $data['activity_id'] ?: null, 'subcomponent_id' => null, 'component_id' => null]]
                // Crear sin elegir ninguna actividad también significa
                // "todo el programa" (compatibilidad con el formulario
                // anterior a este prompt — ver docblock de $scopeType).
                : (empty($data['activity_ids'])
                    ? [['activity_id' => null, 'subcomponent_id' => null, 'component_id' => null]]
                    : collect($data['activity_ids'])->map(fn ($id) => ['activity_id' => (int) $id, 'subcomponent_id' => null, 'component_id' => null])->all()),
            default => [['activity_id' => null, 'subcomponent_id' => null, 'component_id' => null]],
        };

        foreach ($scopeRows as $scope) {
            $overlap = Leadership::overlapping(
                $data['user_id'],
                $scope['activity_id'],
                $scope['subcomponent_id'],
                $scope['component_id'],
                $data['program_unit_id'],
                $data['academic_period_id'],
                $data['starts_at'],
                $data['ends_at'],
                $this->leadership?->id,
            );

            if ($overlap) {
                $this->addError('user_id', 'Este usuario ya lidera este ámbito en este programa y periodo.');

                return;
            }
        }

        $commonData = [
            'user_id' => $data['user_id'],
            'academic_period_id' => $data['academic_period_id'],
            'program_unit_id' => $data['program_unit_id'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
        ];

        if ($this->leadership) {
            $this->leadership->update($commonData + $scopeRows[0]);
            LeadershipRoleSync::syncFor($this->leadership->user);
        } else {
            DB::transaction(function () use ($commonData, $scopeRows) {
                foreach ($scopeRows as $scope) {
                    $created = Leadership::create($commonData + $scope);
                    $this->leadership ??= $created;
                    $created->user->notify(new LeadershipAssignedNotification($created));
                }
            });

            LeadershipRoleSync::syncFor(User::findOrFail($data['user_id']));
            QueueFlusher::deferFlush();
        }

        session()->flash('status', 'Liderazgo guardado correctamente.');

        $this->redirect($this->leadershipsIndexUrl(), navigate: false);
    }

    public function render()
    {
        return view('livewire.leaderships.leadership-form', [
            'leaders' => User::where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->where('name', RoleName::Teacher->value))
                ->orderByAccentInsensitive('name')
                ->get(),
            'periods' => AcademicPeriod::whereIn('status', ['planning', 'active'])
                ->orWhere('id', $this->academic_period_id)
                ->orderByDesc('start_date')
                ->get(),
            // Punto 2: Coordinación solo ve su propio programa en el
            // selector (vacío si no tiene uno asignado — ver
            // coordinatorHasNoProgramUnit()).
            'programUnits' => auth()->user()->isRestrictedToOwnProgramUnit()
                ? ProgramUnit::where('id', auth()->user()->program_unit_id)->get()
                : ProgramUnit::where('is_active', true)
                    ->orWhere('id', $this->program_unit_id)
                    ->orderByAccentInsensitive('name')
                    ->get(),
            'components' => Component::where('is_active', true)
                ->orWhere('id', $this->component_id)
                ->orderByAccentInsensitive('name')
                ->get(),
            // RF1: subcomponentes de todo el componente elegido, usado
            // tanto para filtrar actividades (scopeType 'activity') como
            // para elegir el ámbito mismo (scopeType 'subcomponent').
            'availableSubcomponents' => $this->component_id
                ? Subcomponent::where('component_id', $this->component_id)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->subcomponent_id)->orWhere('id', $this->scope_subcomponent_id))
                    ->orderByAccentInsensitive('name')
                    ->get()
                : collect(),
            'activities' => $this->component_id
                ? Activity::where('component_id', $this->component_id)
                    ->when($this->subcomponent_id, fn ($query) => $query->where('subcomponent_id', $this->subcomponent_id))
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->activity_id))
                    // Ajuste mínimo (campo Actividades): la lista con
                    // casillas ahora muestra "Componente › Subcomponente ›
                    // Actividad" por opción, para distinguir actividades
                    // con el mismo nombre.
                    ->with(['component', 'subcomponent'])
                    ->orderByAccentInsensitive('name')
                    ->get()
                : collect(),
        ])->title($this->leadership ? 'Editar liderazgo' : 'Nuevo liderazgo');
    }
}
