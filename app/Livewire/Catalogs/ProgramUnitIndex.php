<?php

namespace App\Livewire\Catalogs;

use App\Livewire\Catalogs\Concerns\CreatesCatalogRecordsInBulk;
use App\Models\ProgramUnit;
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
#[Title('Programas')]
class ProgramUnitIndex extends Component
{
    use CreatesCatalogRecordsInBulk;

    public bool $showModal = false;

    public ?ProgramUnit $editing = null;

    public string $name = '';

    public bool $is_active = true;

    public string $search = '';

    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?ProgramUnit $deleting = null;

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

    public function openEdit(ProgramUnit $programUnit): void
    {
        $this->resetValidation();
        $this->editing = $programUnit;
        $this->name = $programUnit->name;
        $this->is_active = $programUnit->is_active;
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
                'name' => ['required', 'string', 'max:255', (new CaseAccentInsensitiveUnique('program_units'))->ignore($this->editing)],
                'is_active' => ['boolean'],
            ]);

            $this->editing->update($data);
            session()->flash('status', 'Programa actualizado correctamente.');
            $this->showModal = false;

            return;
        }

        $this->saveBulk();
    }

    protected function bulkTable(): string
    {
        return 'program_units';
    }

    protected function bulkNounPlural(): string
    {
        return 'programas';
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
                ProgramUnit::create(['name' => $validName, 'is_active' => $this->is_active]);
            }
        });

        $count = count($validNames);
        session()->flash('status', $count === 1 ? '1 programa creado.' : "{$count} programas creados.");

        $this->showModal = false;
        $this->resetBulkNameFields();
    }

    public function toggleActive(ProgramUnit $programUnit): void
    {
        $this->deactivationError = '';

        if ($programUnit->is_active && $this->blocksDeactivation($programUnit)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $programUnit->update(['is_active' => ! $programUnit->is_active]);
        $this->closeDeleteConfirmation();

        session()->flash('status', $programUnit->is_active ? 'Programa activado.' : 'Programa desactivado.');
    }

    /**
     * Prioridad 4: Asignación docente (activa = periodo en planeación o
     * activo, ver CatalogDependencyChecker) y Liderazgo (activo = vigente
     * por starts_at/ends_at, mismo criterio que
     * User::canLeadAssignment()).
     */
    private function blocksDeactivation(ProgramUnit $programUnit): bool
    {
        $assignmentCount = CatalogDependencyChecker::openTeacherAssignmentCountForProgramUnit($programUnit);
        $leadershipCount = CatalogDependencyChecker::activeLeadershipCountForProgramUnit($programUnit);

        if ($assignmentCount === 0 && $leadershipCount === 0) {
            return false;
        }

        $parts = [];

        if ($assignmentCount > 0) {
            $parts[] = $assignmentCount === 1 ? '1 asignación docente' : "{$assignmentCount} asignaciones docentes";
        }

        if ($leadershipCount > 0) {
            $parts[] = $leadershipCount === 1 ? '1 liderazgo vigente' : "{$leadershipCount} liderazgos vigentes";
        }

        $this->deactivationError = 'No se puede desactivar este programa: tiene '.implode(' y ', $parts).'. Resuélvelos primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: dependencias calculadas al abrir el modal, no
     * al pintar la lista — ver el docblock equivalente en
     * ComponentIndex::openDeleteConfirmation().
     */
    public function openDeleteConfirmation(ProgramUnit $programUnit): void
    {
        Gate::authorize('delete', $programUnit);

        $this->deleting = $programUnit;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForProgramUnit($programUnit);
        $this->deletionSuggestion = CatalogDeletionChecker::deactivationSuggestionForProgramUnit();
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
    public function deleteProgramUnit(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteProgramUnit($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Programa eliminado correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // en ComponentIndex::render().
        $programUnits = ProgramUnit::orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
            ->get();

        return view('livewire.catalogs.program-unit-index', [
            'programUnits' => $programUnits,
            'namesPreview' => ($this->showModal && ! $this->editing) ? $this->namesPreview() : [],
        ]);
    }
}
