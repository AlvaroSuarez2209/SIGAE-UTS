<?php

namespace App\Livewire\Deliverables;

use App\Enums\RoleName;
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

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 4):
     * filtro propio del líder — "ver todas" sigue siendo el
     * comportamiento normal (sin marcar), esto solo acota a las que él
     * mismo creó. Nunca se muestra ni aplica para otros roles.
     */
    #[Url]
    public bool $onlyMine = false;

    public string $deactivationError = '';

    public ?DeliverableTemplate $deleting = null;

    public string $deletionError = '';

    /**
     * Mismo criterio que DeliverableIndex::isLeaderOnly().
     */
    public function isLeaderOnly(): bool
    {
        $user = auth()->user();

        return $user->hasRole(RoleName::Leader) && ! $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
    }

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
     * Punto 2: borrado real. Ajuste de permisos (líder en
     * Entregables/Plantillas, punto 2): ya no exclusivo de
     * Administrador — un Líder también puede eliminar las suyas propias
     * (ver DeliverableTemplatePolicy::delete()), Coordinación sigue sin
     * poder. A diferencia de los demás catálogos, una plantilla no tiene
     * regla de dependencias que la bloquee (los entregables ya creados a
     * partir de ella dejan de depender de ella tras la copia,
     * deliverable_template_id es nullOnDelete) — solo limpia sus
     * archivos de referencia, borrando el archivo físico únicamente si
     * ninguna otra fila comparte su disk_path.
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
        $isLeaderOnly = $this->isLeaderOnly();

        // Lote de ajustes "más reciente primero" — ver el mismo comentario
        // en ComponentIndex::render().
        return view('livewire.deliverables.template-index', [
            'isLeaderOnly' => $isLeaderOnly,
            'templates' => DeliverableTemplate::with('creator')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->when($this->search, fn ($query) => $query->whereAccentInsensitive('name', $this->search))
                ->when($this->statusFilter !== '', fn ($query) => $query->where('is_active', $this->statusFilter === 'active'))
                ->when($isLeaderOnly && $this->onlyMine, fn ($query) => $query->where('created_by', auth()->id()))
                ->get(),
        ]);
    }
}
