<?php

namespace App\Livewire\Deliverables;

use App\Models\Deliverable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Punto de entrada para Administración/Coordinación/Líder desde
 * "Entregables" hacia la evidencia de cada destinatario — entre otras
 * cosas, hacia la acción "Marcar como exento" (ver EvidencePolicy::markExempt),
 * que de otro modo no tendría ninguna pantalla desde la que llegar para
 * evidencias que nunca pasan por la bandeja de revisión (pendiente,
 * borrador, vencida). Ajuste de permisos (líder en Entregables/Plantillas):
 * desde que la ruta también admite `role:...,leader`, el middleware de rol
 * ya NO basta por sí solo para acotar el acceso al ámbito del líder — de
 * ahí el Gate::authorize('view', ...) explícito en mount() (ver
 * DeliverablePolicy::view()).
 */
#[Layout('layouts.app')]
class DeliverableRecipients extends Component
{
    public Deliverable $deliverable;

    /**
     * Mismo patrón que ReviewShow/DeliverableForm: solo recibe el
     * filtro de periodo por la URL y lo reenvía en "Volver a
     * Entregables", para que sobreviva el viaje de ida y vuelta desde
     * DeliverableIndex.
     */
    #[Url]
    public ?int $periodFilter = null;

    public function mount(Deliverable $deliverable): void
    {
        Gate::authorize('view', $deliverable);

        $this->deliverable = $deliverable;
    }

    public function deliverablesIndexUrl(): string
    {
        return route('deliverables.index', ['periodFilter' => $this->periodFilter ?? '']);
    }

    public function render()
    {
        $this->deliverable->load([
            'activity.component',
            'crossCuttingCommitment',
            'evidences.user',
        ]);

        $rows = $this->deliverable->evidences
            ->sortByAccentInsensitive(fn ($evidence) => $evidence->user->name)
            ->values();

        return view('livewire.deliverables.deliverable-recipients', [
            'rows' => $rows,
        ])->title('Destinatarios: '.$this->deliverable->name);
    }
}
