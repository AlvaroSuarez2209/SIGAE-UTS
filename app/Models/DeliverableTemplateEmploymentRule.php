<?php

namespace App\Models;

use App\Enums\DeliverableEmploymentRuleType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prompt 4 (quién entrega), RF8: mismo patrón que DeliverableEmploymentRule,
 * para la plantilla — se copia al entregable al elegirla (ver
 * DeliverableForm::updatedTemplateId()).
 */
class DeliverableTemplateEmploymentRule extends Model
{
    protected $fillable = [
        'deliverable_template_id',
        'employment_type',
        'rule',
    ];

    protected function casts(): array
    {
        return [
            'rule' => DeliverableEmploymentRuleType::class,
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DeliverableTemplate::class, 'deliverable_template_id');
    }
}
