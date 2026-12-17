<?php

namespace App\Models;

use App\Enums\DeliverableEmploymentRuleType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prompt 4 (quién entrega), RF3: una fila por vinculación de un entregable
 * — ver docblock de la migración create_deliverable_employment_rules_table
 * y Deliverable::syncEmploymentRules()/ruleFor(). Sin Auditable propio: se
 * reemplaza siempre el juego completo junto con el resto del entregable
 * (DeliverableForm::save()/saveAsDraft()), igual que deliverable_recipients
 * — no tiene sentido auditar cada fila suelta.
 */
class DeliverableEmploymentRule extends Model
{
    protected $fillable = [
        'deliverable_id',
        'employment_type',
        'rule',
    ];

    protected function casts(): array
    {
        return [
            'rule' => DeliverableEmploymentRuleType::class,
        ];
    }

    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(Deliverable::class);
    }
}
