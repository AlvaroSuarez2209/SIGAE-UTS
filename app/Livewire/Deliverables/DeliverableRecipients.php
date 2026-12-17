<?php

namespace App\Livewire\Deliverables;

use App\Enums\EmploymentType;
use App\Models\AuditLog;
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

    /**
     * Prompt 4 (quién entrega), RF4: cambia el obligatorio/opcional de UN
     * destinatario puntual sin tocar la matriz de vinculación del
     * entregable (esa solo se usa al resolver — una vez el destinatario ya
     * existe, su fila es la fuente real, ver Deliverable::recipientIsMandatory()).
     * Exige 'update' (no solo 'view', que es lo único que exige mount())
     * — ver su misma Gate en DeliverablePolicy.
     */
    public function updateRecipientMandatory(int $userId, bool $isMandatory): void
    {
        Gate::authorize('update', $this->deliverable);

        $recipient = $this->deliverable->recipients()->whereKey($userId)->first();

        if ($recipient === null) {
            return;
        }

        $previous = (bool) $recipient->pivot->is_mandatory;

        $this->deliverable->recipients()->updateExistingPivot($userId, ['is_mandatory' => $isMandatory]);

        AuditLog::record('deliverable_recipient_mandatory_changed', $this->deliverable, [
            'user_id' => $userId,
            'previous_is_mandatory' => $previous,
            'is_mandatory' => $isMandatory,
        ]);

        session()->flash('status', 'Obligatoriedad del destinatario actualizada correctamente.');
    }

    public function render()
    {
        $this->deliverable->load([
            'activity.component',
            'crossCuttingCommitment',
            'evidences.user',
            'recipients',
            'reviewers',
        ]);

        // setRelation('deliverable', ...): evidences() es un hasMany, así
        // que $evidence->deliverable por sí solo NO reutiliza esta misma
        // instancia (ya con 'recipients'/'reviewers' cargados) — sin esto,
        // ReviewerResolver::reviewersFor() dispararía una consulta nueva
        // por fila para volver a traer el mismo entregable.
        $rows = $this->deliverable->evidences
            ->each(fn ($evidence) => $evidence->setRelation('deliverable', $this->deliverable))
            ->sortByAccentInsensitive(fn ($evidence) => $evidence->user->name)
            ->values();

        return view('livewire.deliverables.deliverable-recipients', [
            'rows' => $rows,
            'employmentTypeLabels' => collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $c) => [$c->value => $c->label()]),
            'canEdit' => Gate::allows('update', $this->deliverable),
        ])->title('Destinatarios: '.$this->deliverable->name);
    }
}
