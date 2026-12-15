<?php

namespace App\Livewire\Catalogs;

use App\Livewire\Catalogs\Concerns\CreatesCatalogRecordsInBulk;
use App\Models\Component;
use App\Models\Subcomponent;
use App\Rules\CaseAccentInsensitiveUnique;
use App\Services\CatalogDependencyChecker;
use App\Services\Catalog\CatalogDeletionChecker;
use App\Services\Catalog\CatalogDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component as LivewireComponent;

#[Layout('layouts.app')]
#[Title('Subcomponentes')]
class SubcomponentIndex extends LivewireComponent
{
    use CreatesCatalogRecordsInBulk;

    public bool $showModal = false;

    public ?Subcomponent $editing = null;

    public string $name = '';

    public ?int $component_id = null;

    public bool $is_active = true;

    public string $search = '';

    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?Subcomponent $deleting = null;

    /** @var list<string> */
    public array $deletionBlockers = [];

    public ?string $deletionSuggestion = null;

    public string $deletionError = '';

    public function openCreate(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'component_id', 'is_active']);
        $this->resetValidation();
        $this->is_active = true;
        $this->showModal = true;
    }

    public function openEdit(Subcomponent $subcomponent): void
    {
        $this->resetValidation();
        $this->editing = $subcomponent;
        $this->name = $subcomponent->name;
        $this->component_id = $subcomponent->component_id;
        $this->is_active = $subcomponent->is_active;
        $this->showModal = true;
    }

    /**
     * Cancelar, clic fuera de la tarjeta o Escape convergen aquí — nunca
     * deben dejar un error de una validación anterior visible la próxima
     * vez que se abra el modal (ver [[project-livewire4-gotchas]]).
     */
    public function closeModal(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'component_id', 'is_active']);
        $this->resetValidation();
        $this->showModal = false;
    }

    public function save(): void
    {
        if ($this->editing) {
            $data = $this->validate([
                'name' => [
                    'required', 'string', 'max:255',
                    (new CaseAccentInsensitiveUnique('subcomponents'))->where('component_id', $this->component_id)->ignore($this->editing),
                ],
                'component_id' => ['required', 'exists:components,id'],
                'is_active' => ['boolean'],
            ]);

            $this->editing->update($data);
            session()->flash('status', 'Subcomponente actualizado correctamente.');
            $this->showModal = false;

            return;
        }

        $this->saveBulk();
    }

    protected function bulkTable(): string
    {
        return 'subcomponents';
    }

    protected function bulkNounPlural(): string
    {
        return 'subcomponentes';
    }

    /**
     * Mismo criterio que el modo de edición (CaseAccentInsensitiveUnique
     * ->where('component_id', ...)): el mismo nombre SÍ puede repetirse
     * bajo un componente distinto (ver
     * test_subcomponent_name_is_allowed_to_repeat_under_a_different_component),
     * así que la búsqueda de duplicados queda acotada a este componente.
     *
     * @return array<string, mixed>
     */
    protected function bulkScope(): array
    {
        return ['component_id' => $this->component_id];
    }

    private function saveBulk(): void
    {
        $this->resetErrorBag();

        // No se usa $this->validate() (que lanza y corta la ejecución)
        // para poder reportar "Componente" y los problemas de `names` en
        // el mismo intento de Guardar — ver
        // CreatesCatalogRecordsInBulk::validateWithoutThrowing().
        $componentOk = $this->validateWithoutThrowing(['component_id' => ['required', 'exists:components,id']]);
        $validNames = $this->validatedBulkNames();

        if (! $componentOk || $validNames === null) {
            return;
        }

        DB::transaction(function () use ($validNames) {
            foreach ($validNames as $validName) {
                Subcomponent::create([
                    'name' => $validName,
                    'component_id' => $this->component_id,
                    'is_active' => $this->is_active,
                ]);
            }
        });

        $count = count($validNames);
        session()->flash('status', $count === 1 ? '1 subcomponente creado.' : "{$count} subcomponentes creados.");

        $this->showModal = false;
        $this->resetBulkNameFields();
    }

    public function toggleActive(Subcomponent $subcomponent): void
    {
        $this->deactivationError = '';

        if ($subcomponent->is_active && $this->blocksDeactivation($subcomponent)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $subcomponent->update(['is_active' => ! $subcomponent->is_active]);
        $this->closeDeleteConfirmation();

        session()->flash('status', $subcomponent->is_active ? 'Subcomponente activado.' : 'Subcomponente desactivado.');
    }

    /**
     * Prioridad 4: mismo criterio que ComponentIndex — un subcomponente con
     * actividades activas bajo él no se puede desactivar sin dejarlas
     * huérfanas de su agrupación vigente.
     */
    private function blocksDeactivation(Subcomponent $subcomponent): bool
    {
        $activityCount = CatalogDependencyChecker::activeActivityCountForSubcomponent($subcomponent);

        if ($activityCount === 0) {
            return false;
        }

        $this->deactivationError = 'No se puede desactivar este subcomponente: tiene '
            .($activityCount === 1 ? '1 actividad activa' : "{$activityCount} actividades activas")
            .'. Desactívalas primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: dependencias calculadas al abrir el modal, no
     * al pintar la lista — ver el docblock equivalente en
     * ComponentIndex::openDeleteConfirmation().
     */
    public function openDeleteConfirmation(Subcomponent $subcomponent): void
    {
        Gate::authorize('delete', $subcomponent);

        $this->deleting = $subcomponent;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForSubcomponent($subcomponent);
        $this->deletionSuggestion = CatalogDeletionChecker::deactivationSuggestionForSubcomponent();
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
    public function deleteSubcomponent(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteSubcomponent($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Subcomponente eliminado correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // en ComponentIndex::render().
        $subcomponents = Subcomponent::with('component')
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return view('livewire.catalogs.subcomponent-index', [
            'subcomponents' => $subcomponents,
            'namesPreview' => ($this->showModal && ! $this->editing) ? $this->namesPreview() : [],
            // Selector del modal (a qué componente pertenece): solo activos,
            // salvo que sea justo el que ya tiene asignado el que se está
            // editando (un componente inactivo no desaparece de su propio
            // subcomponente ya guardado).
            'components' => Component::where('is_active', true)
                ->orWhere('id', $this->component_id)
                ->orderByAccentInsensitive('name')
                ->get(),
        ]);
    }
}
