<?php

namespace App\Services\Reviews;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Prompt 5 (revisores asignados y reparto), RF11/RF12: función pura —
 * nunca lee ni escribe nada, solo decide "quién le tocaría a quién" dado
 * un conjunto de destinatarios y el pool de revisores. El llamador
 * (App\Models\Deliverable::saveReviewers(), App\Livewire\Deliverables\
 * DeliverableReviewers) decide aparte cuáles destinatarios entran aquí —
 * RF13 exige que nunca sean los que ya tienen una evidencia decidida
 * (Aprobada/Exenta), así que ese filtro vive en el llamador, no aquí.
 */
class ReviewerDistributor
{
    /**
     * Reparto en partes iguales, en orden alfabético insensible a tildes
     * para que el resultado sea predecible y reproducible (mismo pool y
     * mismos destinatarios siempre dan el mismo reparto). RF12: un
     * revisor nunca queda asignado a sí mismo — si el turno de la rotación
     * cae justo en el propio destinatario, se prueba con el siguiente
     * revisor del pool antes de ceder (y solo cede, dejando a ese
     * destinatario sin revisor puntual — cae a la cascada normal, RF16 —
     * si el pool entero es esa sola persona).
     *
     * @param  Collection<int, User>  $recipients
     * @param  Collection<int, User>  $reviewers
     * @return array<int, int> destinatario user_id => revisor user_id
     */
    public static function distributeEvenly(Collection $recipients, Collection $reviewers): array
    {
        if ($reviewers->isEmpty() || $recipients->isEmpty()) {
            return [];
        }

        $sortedReviewers = $reviewers->sortByAccentInsensitive(fn (User $u) => $u->name)->values();
        $sortedRecipients = $recipients->sortByAccentInsensitive(fn (User $u) => $u->name)->values();
        $reviewerCount = $sortedReviewers->count();

        $assignment = [];
        $turn = 0;

        foreach ($sortedRecipients as $recipient) {
            for ($attempt = 0; $attempt < $reviewerCount; $attempt++) {
                $candidate = $sortedReviewers[$turn % $reviewerCount];
                $turn++;

                if ($candidate->id !== $recipient->id) {
                    $assignment[$recipient->id] = $candidate->id;

                    break;
                }
            }
        }

        return $assignment;
    }
}
