<?php

namespace App\Policies;

use App\Enums\RoleName;
use App\Models\DeliverableTemplate;
use App\Models\User;
use App\Policies\Concerns\OnlyAdministratorDeletes;
use App\Services\LeadershipScope;

class DeliverableTemplatePolicy
{
    use OnlyAdministratorDeletes;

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
}
