<?php

namespace App\Services\Exemptions;

use App\Enums\RoleName;
use App\Models\Evidence;
use App\Models\User;
use App\Services\Reviews\ReviewerResolver;
use Illuminate\Support\Collection;

/**
 * Prompt 3 (la exención debe ser validada), RF8-RF14: único lugar que
 * decide quién puede aprobar o rechazar una solicitud de exención. No
 * repite la cascada de niveles de App\Services\Reviews\ReviewerResolver
 * (RF8/RF10: "quien revisa" normalmente, con su propio respaldo de
 * Coordinación/Administrador) — la envuelve, y solo se aparta de ella en
 * dos casos explícitos del prompt:
 *   - RF9: el dueño de la evidencia tiene el rol Líder — decide siempre
 *     Coordinación (o Administrador si Coordinación queda vacía tras
 *     excluirlo), sin importar si lidera o no esa actividad en concreto.
 *     Evita que un líder decida la solicitud de otro líder (CA6) o la
 *     suya propia en su propia actividad (CA5).
 *   - RF11: el dueño tiene el rol Coordinación — decide siempre
 *     Administrador, nunca otro coordinador (RF12 exige excluirlo de
 *     cualquier camino, y aquí no cabe "el resto de Coordinación" porque
 *     hoy solo hay una persona con ese rol — RF11 lo deja explícito en
 *     vez de depender de ese dato).
 * Para cualquier otro caso (RF8/RF10), delega entero en
 * ReviewerResolver::reviewersFor(), que ya excluye al autor/dueño y ya
 * cae a Coordinación/Administrador para compromisos transversales y
 * actividades "Sin líder".
 */
class ExemptionDeciderResolver
{
    public static function decidersFor(Evidence $evidence): Collection
    {
        $owner = $evidence->user;

        if ($owner->hasRole(RoleName::Coordination)) {
            return self::excludingOwner($evidence, self::administrators());
        }

        if ($owner->hasRole(RoleName::Leader)) {
            return ReviewerResolver::coordinationOrAdministrator($evidence);
        }

        return ReviewerResolver::reviewersFor($evidence);
    }

    public static function canDecide(User $user, Evidence $evidence): bool
    {
        if ($user->id === $evidence->user_id) {
            return false;
        }

        return self::decidersFor($evidence)->contains(fn (User $candidate) => $candidate->id === $user->id);
    }

    private static function administrators(): Collection
    {
        return User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Administrator->value))
            ->where('is_active', true)
            ->get();
    }

    private static function excludingOwner(Evidence $evidence, Collection $users): Collection
    {
        return $users->reject(fn (User $user) => $user->id === $evidence->user_id)->values();
    }
}
