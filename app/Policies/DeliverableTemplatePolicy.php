<?php

namespace App\Policies;

use App\Enums\RoleName;
use App\Models\DeliverableTemplate;
use App\Models\User;
use App\Services\LeadershipScope;

class DeliverableTemplatePolicy
{
    public function create(User $user): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        if ($user->hasRole(RoleName::Leader)) {
            return LeadershipScope::hasAnyVigenteLeadership($user);
        }

        return false;
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): una plantilla
     * no está ligada a programa/actividad (es contenido genérico
     * reutilizable), así que el líder puede VER todas — solo EDITAR las que
     * él mismo creó (created_by), y únicamente mientras conserve algún
     * liderazgo vigente (si lo pierde, pierde el acceso de inmediato aunque
     * siga siendo el autor).
     */
    public function update(User $user, DeliverableTemplate $template): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])) {
            return true;
        }

        if ($user->hasRole(RoleName::Leader)) {
            return $template->created_by === $user->id && LeadershipScope::hasAnyVigenteLeadership($user);
        }

        return false;
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas, punto 2):
     * Coordinación sigue sin poder eliminar (mismo comportamiento que
     * hoy), el líder solo sobre las suyas propias, con el mismo
     * criterio de autoría+ámbito vigente que update().
     */
    public function delete(User $user, DeliverableTemplate $template): bool
    {
        if ($user->hasRole(RoleName::Administrator)) {
            return true;
        }

        // Coordinación nunca pudo eliminar (sin cambios) — se comprueba
        // antes que el rol Líder para que un usuario con los 2 roles a
        // la vez nunca pueda eliminar por esta vía.
        if ($user->hasRole(RoleName::Coordination)) {
            return false;
        }

        if ($user->hasRole(RoleName::Leader)) {
            return $template->created_by === $user->id && LeadershipScope::hasAnyVigenteLeadership($user);
        }

        return false;
    }
}
