<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\RoleName;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\Auditable;
use App\Notifications\ResetPasswordNotification;
use App\Services\Mail\QueueFlusher;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'document_number',
        'document_type',
        'program_unit_id',
        'employment_type',
        'employment_starts_at',
        'employment_ends_at',
        'email',
        'password',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'employment_starts_at' => 'date',
            'employment_ends_at' => 'date',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function programUnit(): BelongsTo
    {
        return $this->belongsTo(ProgramUnit::class);
    }

    public function teacherAssignments(): HasMany
    {
        return $this->hasMany(TeacherAssignment::class);
    }

    public function leaderships(): HasMany
    {
        return $this->hasMany(Leadership::class);
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(Evidence::class);
    }

    /**
     * Whether this user currently leads the scope (program unit + activity)
     * that the given teacher assignment belongs to — i.e. the "ámbito" a
     * líder is authorized to see, per a leadership with no end date or one
     * that covers today, either for the whole program unit or narrowed to
     * this specific activity.
     */
    public function canLeadAssignment(TeacherAssignment $assignment): bool
    {
        return $this->leaderships()
            ->where('academic_period_id', $assignment->academic_period_id)
            ->where('program_unit_id', $assignment->program_unit_id)
            ->where(fn ($query) => $query
                ->whereNull('activity_id')
                ->orWhere('activity_id', $assignment->activity_id)
            )
            ->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->exists();
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase B): si este docente
     * puede recibir un entregable con estas características. Dos reglas,
     * solo para tipos de 4 meses (los 11M, Planta incluida, siempre son
     * elegibles):
     * - Nunca elegible para un entregable "del intersemestral" ($isIntersemester) —
     *   solo los 11M trabajan en el intersemestral.
     * - Elegible solo si su vinculación (employment_starts_at..employment_ends_at)
     *   se cruza con el rango $opensAt..$dueAt del entregable.
     * SUPUESTO confirmado: sin fechas de vinculación definidas (típico justo
     * después de esta migración, antes de que alguien las llene), se
     * considera elegible — mismo criterio que "vinculación sin definir" en
     * la fase A (avisar en la pantalla, nunca excluir en silencio por falta
     * de dato).
     */
    public function isEligibleRecipientOf(bool $isIntersemester, Carbon|string|null $opensAt, Carbon|string|null $dueAt): bool
    {
        if (! $this->employment_type) {
            return true;
        }

        $employmentType = EmploymentType::from($this->employment_type);

        if (! $employmentType->isFourMonth()) {
            return true;
        }

        if ($isIntersemester) {
            return false;
        }

        if (! $this->employment_starts_at || ! $this->employment_ends_at || ! $opensAt || ! $dueAt) {
            return true;
        }

        $opensAt = $opensAt instanceof Carbon ? $opensAt : Carbon::parse($opensAt);
        $dueAt = $dueAt instanceof Carbon ? $dueAt : Carbon::parse($dueAt);

        return $this->employment_starts_at->lte($dueAt) && $this->employment_ends_at->gte($opensAt);
    }

    public function hasRole(RoleName|string $role): bool
    {
        $name = $role instanceof RoleName ? $role->value : $role;

        return $this->roles->contains('name', $name);
    }

    public function hasAnyRole(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ajustes 15-dic, prompt 1: Coordinación solo puede crear/editar
     * liderazgos, asignaciones, usuarios (docente/líder) y filas
     * importadas dentro de SU PROPIO programa (program_unit_id) —
     * Administrador nunca se restringe, incluso si también tiene el rol
     * Coordinación (un actor con ambos roles sigue viendo todo). El valor
     * de program_unit_id puede ser null aunque este método devuelva true
     * (Coordinación sin programa de adscripción asignado) — cada llamador
     * decide qué hacer en ese caso (bloquear con un aviso claro), nunca
     * interpretarlo como "sin restricción".
     */
    public function isRestrictedToOwnProgramUnit(): bool
    {
        return $this->hasRole(RoleName::Coordination) && ! $this->hasRole(RoleName::Administrator);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
        QueueFlusher::deferFlush();
    }
}
