<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La fracción adicional (0, 15 o 30 minutos) que Coordinación fija una
 * sola vez sobre el total semanal de horas de un docente en un periodo —
 * ver App\Services\Distribution\HourBudget y
 * App\Livewire\Distribution\AssignmentForm::saveExtraMinutes().
 */
class TeacherPeriodExtraMinutes extends Model
{
    use Auditable, HasFactory;

    protected $table = 'teacher_period_extra_minutes';

    protected $fillable = [
        'user_id',
        'academic_period_id',
        'extra_minutes',
    ];

    protected function casts(): array
    {
        return [
            'extra_minutes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function academicPeriod(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class);
    }
}
