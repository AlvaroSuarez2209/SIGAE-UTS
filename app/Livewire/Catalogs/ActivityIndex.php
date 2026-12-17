<?php

namespace App\Livewire\Catalogs;

use App\Livewire\Catalogs\Concerns\CreatesCatalogRecordsInBulk;
use App\Livewire\Concerns\HasStandardPagination;
use App\Models\Activity;
use App\Models\Component;
use App\Models\Subcomponent;
use App\Rules\CaseAccentInsensitiveUnique;
use App\Services\CatalogDependencyChecker;
use App\Services\Catalog\CatalogDeletionChecker;
use App\Services\Catalog\CatalogDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component as LivewireComponent;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Actividades')]
class ActivityIndex extends LivewireComponent
{
    use HasStandardPagination, WithPagination, CreatesCatalogRecordsInBulk;

    public bool $showModal = false;

    public ?Activity $editing = null;

    public string $name = '';

    public ?int $component_id = null;

    public ?int $subcomponent_id = null;

    public string $description = '';

    public bool $is_mandatory = true;

    public bool $is_active = true;

    /**
     * Prompt 2 (líderes por actividad y orden de revisión), RF10: PAD,
     * Capacitación y Preparación de clase van directo a la coordinación
     * — guardado como una opción de la actividad (no con nombres fijos
     * en el código), para que cualquier otra actividad sin líder (p. ej.
     * hoy Tutorías) pueda marcarse igual sin tocar código.
     */
    public bool $no_leader = false;

    public string $search = '';

    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?Activity $deleting = null;

    /** @var list<string> */
    public array $deletionBlockers = [];

    public ?string $deletionSuggestion = null;

    public string $deletionError = '';

    public function updatedComponentId(): void
    {
        if (! $this->editing || $this->editing->component_id !== $this->component_id) {
            $this->subcomponent_id = null;
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'component_id', 'subcomponent_id', 'description', 'is_mandatory', 'is_active', 'no_leader']);
        $this->resetValidation();
        $this->is_mandatory = true;
        $this->is_active = true;
        $this->showModal = true;
    }

    public function openEdit(Activity $activity): void
    {
        $this->resetValidation();
        $this->editing = $activity;
        $this->name = $activity->name;
        $this->component_id = $activity->component_id;
        $this->subcomponent_id = $activity->subcomponent_id;
        $this->description = (string) $activity->description;
        $this->is_mandatory = $activity->is_mandatory;
        $this->is_active = $activity->is_active;
        $this->no_leader = $activity->no_leader;
        $this->showModal = true;
    }

    /**
     * Cancelar, clic fuera de la tarjeta o Escape convergen aquí — nunca
     * deben dejar un error de una validación anterior visible la próxima
     * vez que se abra el modal (ver [[project-livewire4-gotchas]]).
     */
    public function closeModal(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'component_id', 'subcomponent_id', 'description', 'is_mandatory', 'is_active', 'no_leader']);
        $this->resetValidation();
        $this->showModal = false;
    }

    public function save(): void
    {
        if ($this->editing) {
            $data = $this->validate([
                'name' => [
                    'required', 'string', 'max:255',
                    (new CaseAccentInsensitiveUnique('activities'))
                        ->where('component_id', $this->component_id)
                        ->where('subcomponent_id', $this->subcomponent_id)
                        ->ignore($this->editing),
                ],
                'component_id' => ['required', 'exists:components,id'],
                'subcomponent_id' => ['nullable', Rule::exists('subcomponents', 'id')->where('component_id', $this->component_id)],
                'description' => ['nullable', 'string', 'max:2000'],
                'is_mandatory' => ['boolean'],
                'is_active' => ['boolean'],
                'no_leader' => ['boolean'],
            ]);

            $data['description'] = $data['description'] ?: null;

            $this->editing->update($data);
            session()->flash('status', 'Actividad actualizada correctamente.');
            $this->showModal = false;

            return;
        }

        $this->saveBulk();
    }

    protected function bulkTable(): string
    {
        return 'activities';
    }

    protected function bulkNounPlural(): string
    {
        return 'actividades';
    }

    /**
     * Mismo criterio que el modo de edición
     * (CaseAccentInsensitiveUnique->where('component_id', ...)
     * ->where('subcomponent_id', ...)): el mismo nombre SÍ puede
     * repetirse bajo otro componente o subcomponente (ver
     * test_activity_name_is_allowed_to_repeat_under_a_different_subcomponent),
     * y subcomponent_id nulo (actividad sin subcomponente) también acota
     * la búsqueda — no "cualquier subcomponente".
     *
     * @return array<string, mixed>
     */
    protected function bulkScope(): array
    {
        return ['component_id' => $this->component_id, 'subcomponent_id' => $this->subcomponent_id];
    }

    private function saveBulk(): void
    {
        $this->resetErrorBag();

        // No se usa $this->validate() (que lanza y corta la ejecución)
        // para poder reportar "Componente"/"Subcomponente" y los
        // problemas de `names` en el mismo intento de Guardar — ver
        // CreatesCatalogRecordsInBulk::validateWithoutThrowing().
        $scopeOk = $this->validateWithoutThrowing([
            'component_id' => ['required', 'exists:components,id'],
            'subcomponent_id' => ['nullable', Rule::exists('subcomponents', 'id')->where('component_id', $this->component_id)],
        ]);
        $validNames = $this->validatedBulkNames();

        if (! $scopeOk || $validNames === null) {
            return;
        }

        DB::transaction(function () use ($validNames) {
            foreach ($validNames as $validName) {
                // La descripción no se pide en modo de creación en lote —
                // se añade después, editando cada actividad si hace falta.
                Activity::create([
                    'name' => $validName,
                    'component_id' => $this->component_id,
                    'subcomponent_id' => $this->subcomponent_id,
                    'description' => null,
                    'is_mandatory' => $this->is_mandatory,
                    'is_active' => $this->is_active,
                    'no_leader' => $this->no_leader,
                ]);
            }
        });

        $count = count($validNames);
        session()->flash('status', $count === 1 ? '1 actividad creada.' : "{$count} actividades creadas.");

        $this->showModal = false;
        $this->resetBulkNameFields();
        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // que antes tenía esta línea en el flujo de creación de uno solo.
        $this->resetPage();
    }

    public function toggleActive(Activity $activity): void
    {
        $this->deactivationError = '';

        if ($activity->is_active && $this->blocksDeactivation($activity)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $activity->update(['is_active' => ! $activity->is_active]);
        $this->closeDeleteConfirmation();

        session()->flash('status', $activity->is_active ? 'Actividad activada.' : 'Actividad desactivada.');
    }

    /**
     * Prioridad 4: Entregable y Asignación docente no tienen su propia
     * columna is_active — "activo" para ellos es pertenecer a un periodo
     * académico que no esté Cerrado ni Archivado (ver
     * CatalogDependencyChecker). Un entregable o asignación de un periodo
     * ya cerrado no bloquea nada.
     */
    private function blocksDeactivation(Activity $activity): bool
    {
        $deliverableCount = CatalogDependencyChecker::openDeliverableCountForActivity($activity);
        $assignmentCount = CatalogDependencyChecker::openTeacherAssignmentCountForActivity($activity);

        if ($deliverableCount === 0 && $assignmentCount === 0) {
            return false;
        }

        $parts = [];

        if ($deliverableCount > 0) {
            $parts[] = $deliverableCount === 1 ? '1 entregable' : "{$deliverableCount} entregables";
        }

        if ($assignmentCount > 0) {
            $parts[] = $assignmentCount === 1 ? '1 asignación docente' : "{$assignmentCount} asignaciones docentes";
        }

        $this->deactivationError = 'No se puede desactivar esta actividad: tiene '.implode(' y ', $parts)
            .' en un periodo académico vigente (en planeación o activo). Resuélvelos primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: dependencias calculadas al abrir el modal, no
     * al pintar la lista — ver el docblock equivalente en
     * ComponentIndex::openDeleteConfirmation().
     */
    public function openDeleteConfirmation(Activity $activity): void
    {
        Gate::authorize('delete', $activity);

        $this->deleting = $activity;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForActivity($activity);
        $this->deletionSuggestion = CatalogDeletionChecker::deactivationSuggestionForActivity();
        $this->deletionError = '';
    }

    public function closeDeleteConfirmation(): void
    {
        $this->reset(['deleting', 'deletionBlockers', 'deletionSuggestion', 'deletionError']);
    }

    /**
     * Punto 2: borrado real, exclusivo de Administrador. Ver el
     * docblock equivalente en ComponentIndex::deleteComponent().
     */
    public function deleteActivity(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteActivity($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Actividad eliminada correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero": la tabla deja de usar
        // orderedByHierarchy() (componente > subcomponente > actividad,
        // alfabético) — ese scope sigue intacto y es el que usan todos
        // los selectores de actividad de la aplicación (DeliverableForm,
        // AssignmentForm, Dashboard, los informes, <x-activity-select-options>),
        // ninguno de los cuales se toca aquí. Solo la consulta de ESTA
        // tabla cambia a created_at desc, con id desc como desempate.
        $activities = Activity::with(['component', 'subcomponent'])
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('livewire.catalogs.activity-index', [
            'activities' => $activities,
            'namesPreview' => ($this->showModal && ! $this->editing) ? $this->namesPreview() : [],
            // Selectores del modal: solo activos, salvo que sea justo el
            // componente/subcomponente que ya tiene asignado el que se
            // está editando (uno inactivo no desaparece de su propia
            // actividad ya guardada).
            'components' => Component::where('is_active', true)
                ->orWhere('id', $this->component_id)
                ->orderByAccentInsensitive('name')
                ->get(),
            'availableSubcomponents' => $this->component_id
                ? Subcomponent::where('component_id', $this->component_id)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->subcomponent_id))
                    ->orderByAccentInsensitive('name')
                    ->get()
                : collect(),
        ]);
    }
}
