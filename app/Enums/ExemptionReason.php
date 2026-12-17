<?php

namespace App\Enums;

enum ExemptionReason: string
{
    case AcademicLoad = 'academic_load';
    case Incident = 'incident';
    case MastersStudent = 'masters_student';
    case DoctoralStudent = 'doctoral_student';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AcademicLoad => 'Carga académica',
            self::Incident => 'Percance',
            self::MastersStudent => 'Estudiante de maestría',
            self::DoctoralStudent => 'Estudiante de doctorado',
            self::Other => 'Otro',
        };
    }

    /**
     * RF3: el soporte adjunto es obligatorio solo para maestría y
     * doctorado (certificado de estudio) — para los demás motivos es
     * opcional.
     */
    public function requiresSupport(): bool
    {
        return in_array($this, [self::MastersStudent, self::DoctoralStudent], true);
    }
}
