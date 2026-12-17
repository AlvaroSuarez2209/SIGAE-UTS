<?php

namespace App\Livewire\Deliverables;

use App\Enums\RoleName;
use App\Models\Activity;
use App\Models\Deliverable;
use App\Models\User;
use App\Services\Reviews\ReviewerDistributor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Prompt 5 (revisores asignados y reparto), RF8: "en uno o varios
 * entregables a la vez" — aplica el mismo pool y modo a cada entregable
 * seleccionado (cada uno distribuye por su cuenta en modo Repartido, ya
 * que cada uno tiene su propio conjunto de destinatarios). A propósito
 * sin el ajuste manual por destinatario de DeliverableReviewers — eso
 * sigue disponible después, entregable por entregable, desde la misma
 * pantalla de siempre.
 */
#[Layout('layouts.app')]
class DeliverableReviewersBulk extends Component
{
    /** @var array<int> */
    public array $deliverableIds = [];

    /** @var array<int> */
    public array $poolUserIds = [];

    public string $sharingMode = 'shared';

    public string $reviewerSearch = '';

    public ?int $activityFilter = null;

    public function mount(): void
    {
        $ids = array_map('intval', (array) request()->query('ids', []));

        $this->deliverableIds = Deliverable::whereIn('id', $ids)
            ->get()
            ->filter(fn (Deliverable $deliverable) => Gate::allows('assignReviewers', $deliverable))
            ->pluck('id')
            ->all();

        if ($this->deliverableIds === []) {
            abort(403);
        }
    }

    public function addReviewer(int $userId): void
    {
        if (! in_array($userId, $this->poolUserIds, true)) {
            $this->poolUserIds[] = $userId;
        }
    }

    public function removeReviewer(int $userId): void
    {
        $this->poolUserIds = array_values(array_diff($this->poolUserIds, [$userId]));
    }

    public function setSharingMode(string $mode): void
    {
        if (in_array($mode, ['shared', 'split'], true)) {
            $this->sharingMode = $mode;
        }
    }

    public function save(): void
    {
        $actor = auth()->user();
        $deliverables = Deliverable::with(['recipients', 'evidences'])->whereIn('id', $this->deliverableIds)->get();
        $sharingMode = $this->poolUserIds === [] ? null : $this->sharingMode;
        $poolUsers = User::whereIn('id', $this->poolUserIds)->get();

        foreach ($deliverables as $deliverable) {
            Gate::authorize('assignReviewers', $deliverable);

            $recipientReviewerMap = [];

            if ($sharingMode === 'split') {
                $decidedIds = $deliverable->evidences
                    ->filter(fn ($evidence) => $evidence->status->isDecided())
                    ->pluck('user_id')
                    ->all();

                $pending = $deliverable->recipients->reject(fn (User $u) => in_array($u->id, $decidedIds, true));

                $recipientReviewerMap = ReviewerDistributor::distributeEvenly($pending, $poolUsers);
            }

            $deliverable->saveReviewers($this->poolUserIds, $sharingMode, $recipientReviewerMap, $actor);
        }

        session()->flash('status', count($deliverables).' entregable(s) actualizado(s) con los mismos revisores.');
        $this->redirect(route('deliverables.index'), navigate: false);
    }

    public function render()
    {
        return view('livewire.deliverables.deliverable-reviewers-bulk', [
            'deliverables' => Deliverable::whereIn('id', $this->deliverableIds)->get(),
            'poolUsers' => User::whereIn('id', $this->poolUserIds)->get()->sortByAccentInsensitive('name')->values(),
            'candidateTeachers' => $this->candidateTeachers(),
            'activities' => Activity::where('is_active', true)->orderByAccentInsensitive('name')->get(),
        ])->title('Asignar revisores a varios entregables');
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
}
