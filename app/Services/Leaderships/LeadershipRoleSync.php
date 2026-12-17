<?php

namespace App\Services\Leaderships;

use App\Enums\RoleName;
use App\Models\Leadership;
use App\Models\Role;
use App\Models\User;

/**
 * Prompt 2 (líderes por actividad y orden de revisión), RF4: al nombrar a
 * alguien líder se le agrega el rol Líder; cuando termina su último
 * liderazgo vigente se le quita — nunca el rol Docente, que esta clase no
 * toca en absoluto. "Vigente" aquí es más amplio que `isActiveOn(now())`:
 * también cuenta un liderazgo que todavía no empieza (ver prompt, CA8 —
 * los liderazgos de producción empiezan el 25 ene 2027, antes de esa
 * fecha sus líderes ya deben tener el rol) — solo se considera "terminado"
 * un liderazgo cuyo `ends_at` ya pasó.
 *
 * syncFor() es idempotente y se llama después de cualquier cambio que
 * pueda afectar el resultado (crear, finalizar o reemplazar un
 * liderazgo) y, además, una vez al día desde
 * App\Console\Commands\SyncLeadershipRoles para el caso en que un
 * `ends_at` simplemente se cumple sin que nadie haga ninguna acción en
 * pantalla.
 */
class LeadershipRoleSync
{
    public static function syncFor(User $user): void
    {
        $role = Role::where('name', RoleName::Leader->value)->first();

        if (! $role) {
            return;
        }

        $hasAnyUnfinishedLeadership = Leadership::where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()->toDateString()))
            ->exists();

        if ($hasAnyUnfinishedLeadership) {
            $user->roles()->syncWithoutDetaching([$role->id]);
        } else {
            $user->roles()->detach($role->id);
        }
    }
}
