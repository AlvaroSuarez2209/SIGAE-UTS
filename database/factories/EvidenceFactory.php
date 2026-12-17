<?php

namespace Database\Factories;

use App\Enums\EvidenceStatus;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * @extends Factory<Evidence>
 */
class EvidenceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'deliverable_id' => Deliverable::factory(),
            'user_id' => User::factory(),
            'status' => EvidenceStatus::Pending,
            'current_version_id' => null,
        ];
    }

    /**
     * Prompt 4 (quién entrega): toda Evidence real implica una fila en
     * deliverable_recipients (ensureEvidencesForRecipients() las crea
     * juntas) — MarkOverdueEvidences/ComplianceCalculator ahora leen esa
     * fila (recipientIsMandatory()), así que una Evidence de fábrica sin
     * su pivot quedaría invisible para ambos. Obligatorio por defecto
     * (igual que el valor por defecto de la columna); no se toca si la
     * fila ya existe (ej. un test que la creó a mano con otro valor).
     * El valor por defecto sigue el is_mandatory del Deliverable (igual
     * que el backfill de la migración real), no un true fijo, para no
     * convertir en obligatorios entregables de fábrica creados como
     * opcionales.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Evidence $evidence) {
            DB::table('deliverable_recipients')->insertOrIgnore([
                'deliverable_id' => $evidence->deliverable_id,
                'user_id' => $evidence->user_id,
                'is_mandatory' => $evidence->deliverable->is_mandatory ?? true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }
}
