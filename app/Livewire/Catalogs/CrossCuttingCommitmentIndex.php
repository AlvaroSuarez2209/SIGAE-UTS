<?php

namespace App\Livewire\Catalogs;

use App\Livewire\Catalogs\Concerns\CreatesCatalogRecordsInBulk;
use App\Models\CrossCuttingCommitment;
use App\Rules\CaseAccentInsensitiveUnique;
use App\Services\CatalogDependencyChecker;
use App\Services\Catalog\CatalogDeletionChecker;
use App\Services\Catalog\CatalogDeletionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Compromisos transversales')]
class CrossCuttingCommitmentIndex extends Component
{
    use CreatesCatalogRecordsInBulk;

    public bool $showModal = false;

    public ?CrossCuttingCommitment $editing = null;

    public string $name = '';

    public bool $is_active = true;

    public string $search = '';

    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?CrossCuttingCommitment $deleting = null;

    /** @var list<string> */
    public array $deletionBlockers = [];

    public ?string $deletionSuggestion = null;

    public string $deletionError = '';

    public function openCreate(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'is_active']);
        $this->resetValidation();
        $this->is_active = true;
        $this->showModal = true;
    }

    public function openEdit(CrossCuttingCommitment $commitment): void
    {
        $this->resetValidation();
        $this->editing = $commitment;
        $this->name = $commitment->name;
        $this->is_active = $commitment->is_active;
        $this->showModal = true;
    }

    /**
     * Cancelar, clic fuera de la tarjeta o Escape convergen aquí — nunca
     * deben dejar un error de una validación anterior visible la próxima
     * vez que se abra el modal (ver [[project-livewire4-gotchas]]).
     */
    public function closeModal(): void
    {
        $this->reset(['editing', 'name', 'names', 'pendingName', 'is_active']);
        $this->resetValidation();
        $this->showModal = false;
    }

    public function save(): void
    {
        if ($this->editing) {
            $data = $this->validate([
                'name' => ['required', 'string', 'max:255', (new CaseAccentInsensitiveUnique('cross_cutting_commitments'))->ignore($this->editing)],
                'is_active' => ['boolean'],
            ]);

            $this->editing->update($data);
            session()->flash('status', 'Compromiso transversal actualizado correctamente.');
            $this->showModal = false;

            return;
        }

        $this->saveBulk();
    }

    protected function bulkTable(): string
    {
        return 'cross_cutting_commitments';
    }

    protected function bulkNounPlural(): string
    {
        return 'compromisos transversales';
    }

    private function saveBulk(): void
    {
        $this->resetErrorBag();

        $validNames = $this->validatedBulkNames();

        if ($validNames === null) {
            return;
        }

        DB::transaction(function () use ($validNames) {
            foreach ($validNames as $validName) {
                CrossCuttingCommitment::create(['name' => $validName, 'is_active' => $this->is_active]);
            }
        });

        $count = count($validNames);
        session()->flash('status', $count === 1 ? '1 compromiso transversal creado.' : "{$count} compromisos transversales creados.");

        $this->showModal = false;
        $this->resetBulkNameFields();
    }

    public function toggleActive(CrossCuttingCommitment $commitment): void
    {
        $this->deactivationError = '';

        if ($commitment->is_active && $this->blocksDeactivation($commitment)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $commitment->update(['is_active' => ! $commitment->is_active]);
        $this->closeDeleteConfirmation();

        session()->flash('status', $commitment->is_active ? 'Compromiso transversal activado.' : 'Compromiso transversal desactivado.');
    }

    /**
     * Prioridad 4: Entregable no tiene su propia columna is_active —
     * "activo" es pertenecer a un periodo académico que no esté Cerrado ni
     * Archivado (ver CatalogDependencyChecker).
     */
    private function blocksDeactivation(CrossCuttingCommitment $commitment): bool
    {
        $deliverableCount = CatalogDependencyChecker::openDeliverableCountForCommitment($commitment);

        if ($deliverableCount === 0) {
            return false;
        }

        $this->deactivationError = 'No se puede desactivar este compromiso: tiene '
            .($deliverableCount === 1 ? '1 entregable' : "{$deliverableCount} entregables")
            .' en un periodo académico vigente (en planeación o activo). Resuélvelos primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: dependencias calculadas al abrir el modal, no
     * al pintar la lista — ver el docblock equivalente en
     * ComponentIndex::openDeleteConfirmation().
     */
    public function openDeleteConfirmation(CrossCuttingCommitment $commitment): void
    {
        Gate::authorize('delete', $commitment);

        $this->deleting = $commitment;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForCrossCuttingCommitment($commitment);
        $this->deletionSuggestion = CatalogDeletionChecker::deactivationSuggestionForCrossCuttingCommitment();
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
    public function deleteCommitment(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteCrossCuttingCommitment($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Compromiso transversal eliminado correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // en ComponentIndex::render().
        $commitments = CrossCuttingCommitment::orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->get();

        return view('livewire.catalogs.cross-cutting-commitment-index', [
            'commitments' => $commitments,
            'namesPreview' => ($this->showModal && ! $this->editing) ? $this->namesPreview() : [],
        ]);
    }
}
