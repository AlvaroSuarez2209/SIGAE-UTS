<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\RoleName;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\Auditable;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\Reviews\ReviewerDeactivatedNotification;
use App\Services\Mail\QueueFlusher;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
     * Whether this user currently leads the scope (program unit + uno de
     * los 4 niveles de App\Services\Reviews\ReviewerResolver: actividad,
     * subcomponente, componente o todo el programa) that the given
     * teacher assignment belongs to — i.e. the "ámbito" a líder is
     * authorized to SEE, per a leadership with no end date or one that
     * covers today. A propósito no distingue cuál de los 4 niveles — para
     * ver la evidencia basta liderar cualquiera de ellos; la prioridad
     * entre niveles (RF8) solo importa para decidir quién la REVISA, ver
     * ReviewerResolver::reviewersFor().
     */
    public function canLeadAssignment(TeacherAssignment $assignment): bool
    {
        $activity = $assignment->activity;

        return $this->leaderships()
            ->where('academic_period_id', $assignment->academic_period_id)
            ->where('program_unit_id', $assignment->program_unit_id)
            ->where(function ($query) use ($assignment, $activity) {
                $query->where('activity_id', $assignment->activity_id);

                if ($activity?->subcomponent_id) {
                    $query->orWhere(fn ($q) => $q->whereNull('activity_id')->where('subcomponent_id', $activity->subcomponent_id));
                }

                if ($activity?->component_id) {
                    $query->orWhere(fn ($q) => $q->whereNull('activity_id')->whereNull('subcomponent_id')->where('component_id', $activity->component_id));
                }

                $query->orWhere(fn ($q) => $q->whereNull('activity_id')->whereNull('subcomponent_id')->whereNull('component_id'));
            })
            ->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->exists();
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase B): si este docente
     * puede recibir un entregable con estas características. Dos reglas,
     * solo para tipos "con fechas" (EmploymentType::isDateBound(): 4 meses
     * y, desde el prompt 4, también Cátedra — los 11M, Planta incluida,
     * siempre son elegibles):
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

        if (! $employmentType->isDateBound()) {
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
     * Prompt 5 (revisores asignados y reparto), RF2/RF17: ser revisor
     * asignado no depende de ningún rol — es la única razón por la que un
     * Docente sin rol Líder vería "Revisión" en el menú (ver $isReviewer
     * en layouts/app.blade.php). Compartido: está en el pool de algún
     * entregable. Repartido: es el reviewer_id puntual de algún
     * destinatario. No filtra por decidida/pendiente a propósito — aunque
     * todo esté ya decidido, sigue siendo "alguien a quien se le asignó
     * revisar", y RF17 no condiciona el acceso a que quede algo pendiente.
     */
    public function isAssignedReviewerOfAnything(): bool
    {
        return $this->reviewingAsPool()->exists()
            || DB::table('deliverable_recipients')->where('reviewer_id', $this->id)->exists();
    }

    public function reviewingAsPool(): BelongsToMany
    {
        return $this->belongsToMany(Deliverable::class, 'deliverable_reviewers')->withPivot('assigned_by_user_id');
    }

    /**
     * RF15: al desactivar a un revisor, avisa a quien lo puso en el pool
     * de cada entregable donde sigue estando — sus pendientes de todas
     * formas se resuelven solas (ReviewerResolver ya descarta a un
     * revisor inactivo, tanto en Compartido como en Repartido), así que
     * esto es puro aviso, nunca bloquea nada. Llamado solo al desactivar
     * (nunca al reactivar), desde UserIndex::toggleActive() y
     * UserForm::save().
     */
    public function notifyAssignersOfReviewerDeactivation(): void
    {
        $this->reviewingAsPool()->with('academicPeriod', 'activity', 'crossCuttingCommitment')->get()
            ->each(function (Deliverable $deliverable) {
                $assignerId = $deliverable->pivot->assigned_by_user_id;
                $assigner = $assignerId ? User::where('is_active', true)->find($assignerId) : null;

                $assigner?->notify(new ReviewerDeactivatedNotification($deliverable, $this));
            });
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
