<?php

namespace App\Console\Commands;

use App\Enums\RoleName;
use App\Models\Leadership;
use App\Models\User;
use App\Services\Leaderships\LeadershipRoleSync;
use Illuminate\Console\Command;

/**
 * Prompt 2, RF4: reconcilia el rol Líder a diario (ver routes/console.php)
 * para el caso en que el `ends_at` de un liderazgo simplemente se cumple
 * sin que nadie haga ninguna acción en pantalla — crear, finalizar o
 * reemplazar un liderazgo ya llama a LeadershipRoleSync::syncFor()
 * directamente, así que en la práctica este comando solo corrige el paso
 * del tiempo, no esas 3 acciones.
 */
class SyncLeadershipRoles extends Command
{
    protected $signature = 'leaderships:sync-roles';

    protected $description = 'Agrega o quita el rol Líder según si cada usuario tiene al menos un liderazgo vigente o aún no terminado';

    public function handle(): int
    {
        $userIds = Leadership::query()->distinct()->pluck('user_id')
            ->merge(User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Leader->value))->pluck('id'))
            ->unique();

        foreach ($userIds as $userId) {
            LeadershipRoleSync::syncFor(User::findOrFail($userId));
        }

        $this->info("Usuarios revisados: {$userIds->count()}");

        return self::SUCCESS;
    }
}
