<?php

namespace App\Livewire\Deliverables;

use App\Enums\DeliverableStatus;
use App\Enums\RoleName;
use App\Livewire\Concerns\HasStandardPagination;
use App\Models\AcademicPeriod;
use App\Models\Deliverable;
use App\Services\Catalog\CatalogDeletionChecker;
use App\Services\Catalog\CatalogDeletionService;
use App\Services\LeadershipScope;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Entregables')]
class DeliverableIndex extends Component
{
    use HasStandardPagination, WithPagination;

    #[Url]
    public ?int $periodFilter = null;

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 4):
     * filtro propio del líder — "ver todo su ámbito" sigue siendo el
     * comportamiento normal (sin marcar), esto solo acota a los que él
     * mismo creó. Nunca se muestra ni aplica para otros roles.
     */
    #[Url]
    public bool $onlyMine = false;

    public ?Deliverable $deleting = null;

    /**
     * @var list<string>
     */
    public array $deletionBlockers = [];

    public string $deletionError = '';

    /**
     * Prompt 5 (revisores asignados y reparto), RF8: "en uno o varios
     * entregables a la vez" — casillas de esta tabla, reenviadas como
     * query string a DeliverableReviewersBulk (nunca se guarda nada
     * desde aquí mismo). Se vacía solo, no persiste entre páginas de la
     * paginación — no hace falta más: es una selección de un solo uso.
     *
     * @var array<int>
     */
    public array $selectedIds = [];

    /**
     * Mismo bug/fix que ReviewInbox (commit 285f3a3): mount() pisaba
     * siempre $periodFilter con el periodo activo, sin importar lo que
     * viniera en la URL — "Todos los periodos" nunca sobrevivía a un
     * "Volver" ni a una recarga. Solo se aplica el valor por defecto
     * cuando el query string ni siquiera trae la clave.
     */
    public function mount(): void
    {
        if (! request()->has('periodFilter')) {
            $this->periodFilter = AcademicPeriod::where('status', 'active')->value('id');
        }
    }

    public function updatingPeriodFilter(): void
    {
        $this->resetPage();
    }

    public function bulkAssignReviewersUrl(): string
    {
        return route('deliverables.reviewers.bulk', ['ids' => $this->selectedIds]);
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): un líder sin
     * rol de administrador/coordinación solo ve su propio ámbito — nunca
     * se cachea entre peticiones (se recalcula en cada render()), para que
     * perder el liderazgo vigente quite el acceso de inmediato. Un usuario
     * con Coordinación/Administrador (incluso si también es Líder) nunca
     * se restringe, igual que hoy.
     */
    private function isLeaderOnly(): bool
    {
        $user = auth()->user();

        return $user->hasRole(RoleName::Leader) && ! $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 2):
     * nueva acción, antes inexistente para Entregables (ver
     * docs/manual-usuario.md, versión anterior: "ni en entregables, que
     * no lo tienen para ningún rol") — Administrador siempre, un Líder
     * solo sobre los suyos propios y mientras sigan sin evidencia (ver
     * CatalogDeletionChecker::blockersForDeliverable()).
     */
    public function openDeleteConfirmation(Deliverable $deliverable): void
    {
        Gate::authorize('delete', $deliverable);

        $this->deleting = $deliverable;
        $this->deletionBlockers = CatalogDeletionChecker::blockersForDeliverable($deliverable);
        $this->deletionError = '';
    }

    public function closeDeleteConfirmation(): void
    {
        $this->reset(['deleting', 'deletionBlockers', 'deletionError']);
    }

    public function deleteDeliverable(): void
    {
        Gate::authorize('delete', $this->deleting);

        $result = CatalogDeletionService::deleteDeliverable($this->deleting);

        if (! $result->deleted) {
            $this->deletionError = $result->message;

            return;
        }

        $this->closeDeleteConfirmation();
        session()->flash('status', 'Entregable eliminado correctamente.');
    }

    public function render()
    {
        $isLeaderOnly = $this->isLeaderOnly();
        $user = auth()->user();

        // Los borradores van primero (son los que de verdad necesitan
        // atención — decidir si se publican o se descartan); los
        // publicados van después. Dentro de cada grupo, más reciente
        // primero por fecha de creación del registro — mismo criterio
        // para los dos grupos, así que un solo orderByDesc('created_at')
        // basta como desempate una vez resuelto el orden entre grupos.
        //
        // Lote de ajustes "más reciente primero": esta tabla YA ordenaba
        // por created_at desc dentro de cada grupo (nunca por fecha de
        // vencimiento) — se agrega id desc solo como desempate estable
        // para dos registros creados en el mismo segundo. El agrupamiento
        // borrador-primero se conserva: es una prioridad de negocio
        // (qué necesita atención) distinta de "más reciente primero", no
        // algo que este lote haya pedido quitar.
        $deliverables = Deliverable::query()
            ->with(['academicPeriod', 'activity.component', 'crossCuttingCommitment', 'creator', 'recipients', 'reviewers'])
            ->when($this->periodFilter, fn ($query) => $query->where('academic_period_id', $this->periodFilter))
            ->when($isLeaderOnly, fn ($query) => $query->ledBy($user))
            ->when($isLeaderOnly && $this->onlyMine, fn ($query) => $query->where('created_by', $user->id))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [DeliverableStatus::Draft->value])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('livewire.deliverables.deliverable-index', [
            'deliverables' => $deliverables,
            'isLeaderOnly' => $isLeaderOnly,
            'periods' => AcademicPeriod::query()
                ->when($isLeaderOnly, fn ($query) => $query->whereIn('id', LeadershipScope::ledPeriodIds($user)))
                ->orderByDesc('start_date')
                ->get(),
            'noVigenteLeadership' => $isLeaderOnly && ! LeadershipScope::hasAnyVigenteLeadership($user),
        ]);
    }
}
