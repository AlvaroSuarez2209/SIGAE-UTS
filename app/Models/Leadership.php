<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Leadership extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'user_id',
        'activity_id',
        'subcomponent_id',
        'component_id',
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

    public function subcomponent(): BelongsTo
    {
        return $this->belongsTo(Subcomponent::class);
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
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
     * Prompt 2 (líderes por actividad y orden de revisión), RF1: 4 niveles
     * de ámbito posibles — exactamente una de activity_id/subcomponent_id/
     * component_id está llena, o las 3 vacías significa "todo el
     * programa". Puramente descriptivo (etiquetas de pantalla/reportes);
     * la regla real de "a qué nivel pertenece esta fila" vive en
     * scopeAtLevel(), para que ambas no puedan desincronizarse.
     */
    public function level(): string
    {
        return match (true) {
            $this->activity_id !== null => 'actividad',
            $this->subcomponent_id !== null => 'subcomponente',
            $this->component_id !== null => 'componente',
            default => 'programa',
        };
    }

    /**
     * Acota una consulta a liderazgos de EXACTAMENTE uno de los 4 niveles
     * de ámbito (RF1) — compartida por overlapping() (duplicados) y por
     * App\Services\Reviews\ReviewerResolver (orden de revisión RF8), para
     * que la definición de "qué fila pertenece a qué nivel" exista en un
     * solo lugar. Pasar los 3 null selecciona el nivel "todo el programa".
     */
    public static function scopeAtLevel(Builder $query, ?int $activityId, ?int $subcomponentId, ?int $componentId): Builder
    {
        if ($activityId !== null) {
            return $query->where('activity_id', $activityId);
        }

        if ($subcomponentId !== null) {
            return $query->whereNull('activity_id')->where('subcomponent_id', $subcomponentId);
        }

        if ($componentId !== null) {
            return $query->whereNull('activity_id')->whereNull('subcomponent_id')->where('component_id', $componentId);
        }

        return $query->whereNull('activity_id')->whereNull('subcomponent_id')->whereNull('component_id');
    }

    /**
     * "Duplicado" real (ajustes 15-dic, prompt 4; ampliado a los 4 niveles
     * en el prompt 2): mismo usuario sobre el mismo ámbito (uno de los 4
     * niveles de scopeAtLevel() + programa + periodo) con vigencias que se
     * traslapan — no solo la misma fila exacta. Usado por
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
        ?int $subcomponentId,
        ?int $componentId,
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
            ->atLevel($activityId, $subcomponentId, $componentId)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->when($endsAt !== null, fn ($q) => $q->where('starts_at', '<=', $endsAt))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $startsAt))
            ->first();
    }
}
