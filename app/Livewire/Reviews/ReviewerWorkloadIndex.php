<?php

namespace App\Livewire\Reviews;

use App\Models\User;
use App\Services\Reviews\ReviewerWorkloadReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Prompt 5 (revisores asignados y reparto), RF20: tabla de carga —
 * asignadas, pendientes, decididas y la más antigua pendiente de cada
 * revisor (ver App\Services\Reviews\ReviewerWorkloadReport, que hace el
 * trabajo pesado en SQL agregado, no aquí).
 */
#[Layout('layouts.app')]
#[Title('Carga de revisores')]
class ReviewerWorkloadIndex extends Component
{
    public function render()
    {
        $rows = ReviewerWorkloadReport::build();
        $reviewers = User::whereIn('id', $rows->pluck('reviewer_id'))->get()->keyBy('id');

        $workload = $rows
            ->map(fn (array $row) => array_merge($row, ['reviewer' => $reviewers->get($row['reviewer_id'])]))
            ->filter(fn (array $row) => $row['reviewer'] !== null)
            ->sortByAccentInsensitive(fn (array $row) => $row['reviewer']->name)
            ->values();

        return view('livewire.reviews.reviewer-workload-index', [
            'workload' => $workload,
        ]);
    }
}
