<?php

namespace App\Livewire\Deliverables;

use App\Models\DeliverableTemplate;
use App\Services\CatalogDependencyChecker;
use App\Services\Catalog\CatalogDeletionService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Plantillas de entregables')]
class TemplateIndex extends Component
{
    #[Url]
    public string $search = '';

    #[Url]
    public string $statusFilter = '';

    public string $deactivationError = '';

    public ?DeliverableTemplate $deleting = null;

    public string $deletionError = '';

    public function toggleActive(DeliverableTemplate $template): void
    {
        Gate::authorize('update', $template);

        $this->deactivationError = '';

        if ($template->is_active && $this->blocksDeactivation($template)) {
            $this->dispatch('confirm-modal', title: 'No se puede desactivar', body: $this->deactivationError, confirmLabel: 'Entendido', variant: 'danger');

            return;
        }

        $template->update(['is_active' => ! $template->is_active]);
    }

    /**
     * Prioridad 4: igual criterio que los demás catálogos — Entregable no
     * tiene su propia columna is_active, "activo" es pertenecer a un
     * periodo académico que no esté Cerrado ni Archivado (ver
     * CatalogDependencyChecker). El vínculo deliverable_template_id es
     * nullOnDelete a propósito (perder la referencia a la plantilla al
     * borrarla no rompe nada), pero eso no significa que desactivarla sin
     * avisar esté bien.
     */
    private function blocksDeactivation(DeliverableTemplate $template): bool
    {
        $deliverableCount = CatalogDependencyChecker::openDeliverableCountForTemplate($template);

        if ($deliverableCount === 0) {
            return false;
        }

        $this->deactivationError = 'No se puede desactivar esta plantilla: tiene '
            .($deliverableCount === 1 ? '1 entregable' : "{$deliverableCount} entregables")
            .' en un periodo académico vigente (en planeación o activo). Resuélvelos primero.';

        return true;
    }

    /**
     * Ajuste al punto 2: sin regla de dependencias, siempre va directo
     * a la variante de confirmación del modal compartido (ver
     * blockersForDeliverableTemplate() en CatalogDeletionChecker).
     */
    public function openDeleteConfirmation(DeliverableTemplate $template): void
    {
        Gate::authorize('delete', $template);

        $this->deleting = $template;
        $this->deletionError = '';
    }

    public function closeDeleteConfirmation(): void
    {
        $this->reset(['deleting', 'deletionError']);
    }

    /**
     * Punto 2: borrado real, exclusivo de Administrador. A diferencia de
     * los demás catálogos, una plantilla no tiene regla de dependencias
     * que la bloquee (los entregables ya creados a partir de ella dejan
     * de depender de ella tras la copia, deliverable_template_id es
     * nullOnDelete) — solo limpia sus archivos de referencia, borrando el
     * archivo físico únicamente si ninguna otra fila comparte su
     * disk_path.
     */
    public function deleteTemplate(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteDeliverableTemplate($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Plantilla eliminada correctamente.');
    }

    public function render()
    {
        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // en ComponentIndex::render().
        return view('livewire.deliverables.template-index', [
            'templates' => DeliverableTemplate::orderByDesc('created_at')
                ->orderByDesc('id')
                ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
                ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
                ->get(),
        ]);
    }
}
