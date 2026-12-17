<?php

namespace App\Livewire\Deliverables;

use App\Enums\RoleName;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\User;
use App\Services\Reviews\ReviewerDistributor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Prompt 5 (revisores asignados y reparto): pantalla hermana de
 * DeliverableRecipients, para el pool de revisores de un entregable y —
 * en modo Repartido — el revisor puntual de cada destinatario pendiente
 * (RF10/RF11). Todo vive en memoria hasta pulsar "Guardar" (RF11: "mostrar
 * cuántos tiene cada revisor antes de guardar") — ninguna acción de este
 * componente escribe en la base de datos salvo save().
 *
 * RF13: una evidencia decidida (Aprobada/Exenta) nunca aparece con
 * controles editables aquí ni participa en el reparto automático — se
 * muestra, pero congelada (ver pendingRecipients()/decidedRecipients()).
 */
#[Layout('layouts.app')]
class DeliverableReviewers extends Component
{
    public Deliverable $deliverable;

    #[Url]
    public ?int $periodFilter = null;

    /** @var array<int> */
    public array $poolUserIds = [];

    public string $sharingMode = 'shared';

    /** @var array<int, int> destinatario user_id => revisor user_id (solo pendientes) */
    public array $recipientReviewerMap = [];

    public string $reviewerSearch = '';

    public ?int $activityFilter = null;

    public function mount(Deliverable $deliverable): void
    {
        Gate::authorize('view', $deliverable);

        $this->deliverable = $deliverable;
        $this->poolUserIds = $deliverable->reviewers()->pluck('users.id')->all();
        $this->sharingMode = $deliverable->reviewer_sharing_mode ?? 'shared';

        $this->recipientReviewerMap = $deliverable->recipients()
            ->wherePivotNotNull('reviewer_id')
            ->get()
            ->mapWithKeys(fn (User $recipient) => [$recipient->id => $recipient->pivot->reviewer_id])
            ->all();
    }

    public function deliverablesIndexUrl(): string
    {
        return route('deliverables.index', ['periodFilter' => $this->periodFilter ?? '']);
    }

    public function addReviewer(int $userId): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        if (! in_array($userId, $this->poolUserIds, true)) {
            $this->poolUserIds[] = $userId;
        }

        $this->redistributePending();
    }

    public function removeReviewer(int $userId): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        $this->poolUserIds = array_values(array_diff($this->poolUserIds, [$userId]));

        foreach ($this->recipientReviewerMap as $recipientId => $reviewerId) {
            if ($reviewerId === $userId) {
                unset($this->recipientReviewerMap[$recipientId]);
            }
        }

        $this->redistributePending();
    }

    public function setSharingMode(string $mode): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        if (! in_array($mode, ['shared', 'split'], true)) {
            return;
        }

        $this->sharingMode = $mode;

        if ($mode === 'split') {
            $this->redistributePending();
        }
    }

    public function distributeEvenly(): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        $this->redistributePending();
    }

    /**
     * RF11 ("se pueden mover docentes a mano"); RF12 (nadie queda
     * revisor de sí mismo — también del lado del servidor, no solo
     * ocultando la opción en el select).
     */
    public function moveRecipient(int $recipientUserId, int $reviewerUserId): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        if ($recipientUserId === $reviewerUserId || $this->isDecided($recipientUserId)) {
            return;
        }

        $this->recipientReviewerMap[$recipientUserId] = $reviewerUserId;
    }

    public function save(): void
    {
        Gate::authorize('assignReviewers', $this->deliverable);

        $pendingIds = $this->pendingRecipients()->pluck('id')->all();

        $this->deliverable->saveReviewers(
            $this->poolUserIds,
            $this->poolUserIds === [] ? null : $this->sharingMode,
            collect($this->recipientReviewerMap)->only($pendingIds)->all(),
            auth()->user()
        );

        session()->flash('status', 'Revisores del entregable actualizados correctamente.');
        $this->redirect($this->deliverablesIndexUrl(), navigate: false);
    }

    public function render()
    {
        $this->deliverable->load(['activity.component', 'crossCuttingCommitment', 'evidences', 'recipients']);

        return view('livewire.deliverables.deliverable-reviewers', [
            'canEdit' => Gate::allows('assignReviewers', $this->deliverable),
            'locked' => $this->deliverable->reviewersLockedFor(auth()->user()),
            'poolUsers' => User::whereIn('id', $this->poolUserIds)->get()->sortByAccentInsensitive('name')->values(),
            'candidateTeachers' => $this->candidateTeachers(),
            'activities' => Activity::where('is_active', true)->orderByAccentInsensitive('name')->get(),
            'pendingRecipients' => $this->pendingRecipients(),
            'decidedRecipients' => $this->decidedRecipients(),
            'reviewerCounts' => $this->reviewerCounts(),
        ])->title('Revisores: '.$this->deliverable->name);
    }

    private function candidateTeachers(): EloquentCollection
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', RoleName::Teacher->value))
            ->whereNotIn('id', $this->poolUserIds)
            ->when($this->reviewerSearch !== '', fn ($q) => $q->whereAccentInsensitive('name', $this->reviewerSearch))
            ->when($this->activityFilter, fn ($q) => $q->whereHas(
                'teacherAssignments',
                fn ($q2) => $q2->where('activity_id', $this->activityFilter)
            ))
            ->orderByAccentInsensitive('name')
            ->limit(25)
            ->get();
    }

    /**
     * RF13: los destinatarios cuya evidencia de ESTE entregable todavía
     * no está decidida — los únicos que el reparto automático o un
     * movimiento manual pueden tocar.
     */
    private function pendingRecipients(): Collection
    {
        $decidedIds = $this->decidedUserIds();

        return $this->deliverable->recipients->reject(fn (User $u) => in_array($u->id, $decidedIds, true))->values();
    }

    private function decidedRecipients(): Collection
    {
        $decidedIds = $this->decidedUserIds();

        return $this->deliverable->recipients->filter(fn (User $u) => in_array($u->id, $decidedIds, true))->values();
    }

    private function isDecided(int $recipientUserId): bool
    {
        return in_array($recipientUserId, $this->decidedUserIds(), true);
    }

    private function decidedUserIds(): array
    {
        return $this->deliverable->evidences
            ->filter(fn ($evidence) => $evidence->status->isDecided())
            ->pluck('user_id')
            ->all();
    }

    private function reviewerCounts(): Collection
    {
        return collect($this->poolUserIds)->mapWithKeys(fn (int $id) => [
            $id => collect($this->recipientReviewerMap)->filter(fn ($reviewerId) => $reviewerId === $id)->count(),
        ]);
    }

    private function redistributePending(): void
    {
        if ($this->sharingMode !== 'split') {
            return;
        }

        $pending = $this->pendingRecipients();
        $pool = User::whereIn('id', $this->poolUserIds)->get();

        $assignment = ReviewerDistributor::distributeEvenly($pending, $pool);

        foreach ($pending as $recipient) {
            if (array_key_exists($recipient->id, $assignment)) {
                $this->recipientReviewerMap[$recipient->id] = $assignment[$recipient->id];
            } else {
                unset($this->recipientReviewerMap[$recipient->id]);
            }
        }
    }
}
