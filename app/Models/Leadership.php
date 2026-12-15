<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Leadership extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'user_id',
        'activity_id',
        'program_unit_id',
        'academic_period_id',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function programUnit(): BelongsTo
    {
        return $this->belongsTo(ProgramUnit::class);
    }

    public function academicPeriod(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class);
    }

    public function isActiveOn(\DateTimeInterface $date): bool
    {
        return ! $this->starts_at->gt($date) && (! $this->ends_at || ! $this->ends_at->lt($date));
    }

    /**
     * "Duplicado" real (ajustes 15-dic, prompt 4): mismo usuario sobre el
     * mismo ámbito (actividad-o-todo-el-programa + programa + periodo) con
     * vigencias que se traslapan — no solo la misma fila exacta. Usado por
     * LeadershipForm::save() (crear/editar, $excludeId ignora el propio
     * registro) y LeadershipIndex::confirmReplace() (rama "Designar", sin
     * liderazgo vigente que cerrar). La rama "Reemplazar" no lo necesita:
     * ahí el liderazgo vigente cierra el día antes de que el nuevo
     * empiece, así que nunca se traslapan por fecha aunque sea la misma
     * persona — ese caso se revisa aparte, comparando directamente contra
     * el usuario actual.
     *
     * $endsAt null (indefinido) se traslapa con cualquier vigencia
     * existente que empiece en o antes de cualquier fecha futura — por
     * eso el filtro por starts_at del lado existente solo se aplica
     * cuando $endsAt no es null.
     */
    public static function overlapping(
        int $userId,
        ?int $activityId,
        int $programUnitId,
        int $academicPeriodId,
        string $startsAt,
        ?string $endsAt,
        ?int $excludeId = null,
    ): ?self {
        return self::query()
            ->where('user_id', $userId)
            ->where('program_unit_id', $programUnitId)
            ->where('academic_period_id', $academicPeriodId)
            ->where(fn ($q) => $activityId === null ? $q->whereNull('activity_id') : $q->where('activity_id', $activityId))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->when($endsAt !== null, fn ($q) => $q->where('starts_at', '<=', $endsAt))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $startsAt))
            ->first();
    }
}
