<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Vencimiento automático de evidencias — ver App\Console\Commands\MarkOverdueEvidences
// y la sección "Vencimiento automático" del manual técnico (requiere el cron de
// Laravel configurado en el servidor para que esto realmente se ejecute).
Schedule::command('evidences:mark-overdue')->dailyAt('01:00');

// Rol Líder automático (prompt 2, RF4) — ver App\Console\Commands\SyncLeadershipRoles.
// Crear/finalizar/reemplazar un liderazgo ya sincroniza el rol al momento;
// esto solo cubre que un ends_at se cumpla sin ninguna acción en pantalla.
Schedule::command('leaderships:sync-roles')->dailyAt('01:15');
