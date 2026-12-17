<?php

use App\Enums\EmploymentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prompt 4 (quién entrega) — migración de DATOS, sin cambios de esquema:
 *
 * 1. `deliverables.recipient_mode` pasaba de 2 valores ('all'/'specific') a
 *    3: 'activity_hours' (a, docentes con horas en la actividad — lo que
 *    'all' ya significaba para un entregable de actividad), 'all_active'
 *    (b, todos los docentes activos — lo que 'all' ya significaba para un
 *    compromiso transversal) y 'specific' (c, sin cambios). Se traduce
 *    según si el entregable tiene activity_id — ningún destinatario actual
 *    se recalcula ni se pierde (DATOS EXISTENTES del prompt).
 * 2. `deliverable_employment_rules`/`deliverable_template_employment_rules`
 *    se llenan para cada entregable/plantilla ya existente: 'mandatory'
 *    para las 5 vinculaciones ya existentes si is_mandatory=true hoy,
 *    'optional' si no — Cátedra (recién creada, sin nadie todavía) queda
 *    en 'optional' por no tener aún ningún dato real que decida mejor.
 * 3. `deliverable_recipients.is_mandatory` se backfillea desde el
 *    is_mandatory de su entregable — "cada destinatario hereda el valor
 *    Obligatorio que tiene hoy su entregable" (DATOS EXISTENTES).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('deliverables')->whereNotNull('activity_id')->where('recipient_mode', 'all')
            ->update(['recipient_mode' => 'activity_hours']);

        DB::table('deliverables')->whereNull('activity_id')->where('recipient_mode', 'all')
            ->update(['recipient_mode' => 'all_active']);

        $employmentTypes = array_map(fn (EmploymentType $c) => $c->value, EmploymentType::cases());
        $now = now();

        foreach (DB::table('deliverables')->select('id', 'is_mandatory')->get() as $deliverable) {
            $rule = $deliverable->is_mandatory ? 'mandatory' : 'optional';

            DB::table('deliverable_employment_rules')->insert(array_map(
                fn (string $type) => [
                    'deliverable_id' => $deliverable->id,
                    'employment_type' => $type,
                    'rule' => $rule,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $employmentTypes
            ));
        }

        foreach (DB::table('deliverable_templates')->select('id', 'is_mandatory')->get() as $template) {
            $rule = $template->is_mandatory ? 'mandatory' : 'optional';

            DB::table('deliverable_template_employment_rules')->insert(array_map(
                fn (string $type) => [
                    'deliverable_template_id' => $template->id,
                    'employment_type' => $type,
                    'rule' => $rule,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $employmentTypes
            ));
        }

        $optionalDeliverableIds = DB::table('deliverables')->where('is_mandatory', false)->pluck('id');

        if ($optionalDeliverableIds->isNotEmpty()) {
            DB::table('deliverable_recipients')->whereIn('deliverable_id', $optionalDeliverableIds)
                ->update(['is_mandatory' => false]);
        }
    }

    public function down(): void
    {
        DB::table('deliverable_recipients')->update(['is_mandatory' => true]);

        DB::table('deliverable_template_employment_rules')->delete();
        DB::table('deliverable_employment_rules')->delete();

        DB::table('deliverables')->where('recipient_mode', 'activity_hours')->update(['recipient_mode' => 'all']);
        DB::table('deliverables')->where('recipient_mode', 'all_active')->update(['recipient_mode' => 'all']);
    }
};
