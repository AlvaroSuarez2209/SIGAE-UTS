<?php

namespace App\Livewire\Reviews;

use App\Enums\ExemptionRequestStatus;
use App\Enums\RoleName;
use App\Models\ExemptionRequest;
use App\Services\Exemptions\ExemptionDeciderResolver;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * RF15: pestaña "Solicitudes de exención" — bandeja de ACCIÓN (a
 * diferencia de ExemptEvidenceIndex, de solo consulta): aquí se
 * aprueba/rechaza. Filtrado en PHP por
 * ExemptionDeciderResolver::canDecide() (mismo criterio que
 * LeadershipIndex::activitiesWithoutLeader(), prompt 2): sin JOIN ni
 * paginación propia — el volumen real de solicitudes pendientes a la vez
 * es bajo (RF5 ya limita a una por evidencia), así que no se justifica la
 * complejidad de una consulta masiva equivalente a
 * Evidence::scopeReviewableBy().
 */
#[Layout('layouts.app')]
#[Title('Solicitudes de exención')]
class ExemptionRequestIndex extends Component
{
    public ?int $rejectingRequestId = null;

    public string $rejectObservation = '';

    /**
     * Prompt 5 (revisores asignados y reparto), RF2/RF18/RF23: mismo
     * criterio que ReviewInbox/ExemptEvidenceIndex — el middleware admite
     * "teacher" solo porque ser revisor asignado nunca depende del rol.
     */
    public function mount(): void
    {
        $user = auth()->user();

        if (! $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination, RoleName::Leader])
            && ! $user->isAssignedReviewerOfAnything()) {
            abort(403);
        }
    }

    public function approve(ExemptionRequest $exemptionRequest): void
    {
        Gate::authorize('decide', $exemptionRequest);

        if (! $exemptionRequest->approve(auth()->user())) {
            session()->flash('error', 'Esta solicitud ya fue resuelta por otra persona.');

            return;
        }

        session()->flash('status', 'Solicitud aprobada: la evidencia queda exenta.');
    }

    public function startReject(int $exemptionRequestId): void
    {
        // RF21: autorizar también aquí, no solo en reject() — sin esto,
        // cualquiera con acceso a esta pantalla podía abrir el formulario
        // de rechazo de una solicitud ajena llamando al método por su
        // cuenta (Livewire expone cualquier método público al cliente),
        // aunque la fila no estuviera en su propio listado.
        Gate::authorize('decide', ExemptionRequest::findOrFail($exemptionRequestId));

        $this->rejectingRequestId = $exemptionRequestId;
        $this->rejectObservation = '';
        $this->resetErrorBag();
    }

    public function cancelReject(): void
    {
        $this->rejectingRequestId = null;
        $this->rejectObservation = '';
        $this->resetErrorBag();
    }

    /**
     * RF16/CA4: la observación es obligatoria al rechazar.
     */
    public function reject(): void
    {
        $exemptionRequest = ExemptionRequest::findOrFail($this->rejectingRequestId);

        Gate::authorize('decide', $exemptionRequest);

        $this->validate([
            'rejectObservation' => ['required', 'string', 'max:5000'],
        ], [
            'rejectObservation.required' => 'La observación es obligatoria al rechazar una solicitud.',
        ]);

        if (! $exemptionRequest->reject(auth()->user(), $this->rejectObservation)) {
            session()->flash('error', 'Esta solicitud ya fue resuelta por otra persona.');
            $this->cancelReject();

            return;
        }

        $this->cancelReject();
        session()->flash('status', 'Solicitud rechazada.');
    }

    public function render()
    {
        $user = auth()->user();

        $requests = ExemptionRequest::query()
            ->where('status', ExemptionRequestStatus::Pending)
            ->with(['evidence.deliverable.activity.component', 'evidence.deliverable.crossCuttingCommitment', 'evidence.user'])
            ->get()
            ->filter(fn (ExemptionRequest $request) => ExemptionDeciderResolver::canDecide($user, $request->evidence))
            ->sortBy('created_at')
            ->values();

        return view('livewire.reviews.exemption-request-index', [
            'requests' => $requests,
        ]);
    }
}
