<?php

namespace App\Enums;

/**
 * Prompt 4 (quién entrega), RF3: para cada vinculación, si un entregable es
 * Obligatorio, Opcional o No aplica — reemplaza el único
 * `Deliverable::is_mandatory` (igual para todos los destinatarios) como
 * fuente real de la obligatoriedad. Ver App\Models\DeliverableEmploymentRule
 * y App\Services\Deliverables\RecipientResolver.
 */
enum DeliverableEmploymentRuleType: string
{
    case Mandatory = 'mandatory';
    case Optional = 'optional';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::Mandatory => 'Obligatorio',
            self::Optional => 'Opcional',
            self::NotApplicable => 'No aplica',
        };
    }
}
