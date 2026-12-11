<?php

namespace App\Models;

use App\Enums\EvidenceStatus;
use App\Enums\ReviewDecision;
use App\Enums\RoleName;
use App\Models\Concerns\Auditable;
use App\Notifications\Evidence\EvidenceApprovalConfirmedNotification;
use App\Notifications\Evidence\EvidenceApprovedNotification;
use App\Notifications\Evidence\EvidenceExemptedForLeaderNotification;
use App\Notifications\Evidence\EvidenceExemptedNotification;
use App\Notifications\Evidence\EvidenceExemptionConfirmedNotification;
use App\Notifications\Evidence\EvidenceExemptionRemovedForLeaderNotification;
use App\Notifications\Evidence\EvidenceNeedsAdjustmentNotification;
use App\Notifications\Evidence\EvidencePendingReviewNotification;
use App\Notifications\Evidence\EvidenceReturnConfirmedNotification;
use App\Notifications\Evidence\EvidenceStatusNotification;
use App\Notifications\Evidence\EvidenceSubmissionConfirmedNotification;
use App\Services\Mail\QueueFlusher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class Evidence extends Model
{
    use Auditable, HasFactory;

    protected $table = 'evidences';

    protected $fillable = [
        'deliverable_id',
        'user_id',
        'status',
        'current_version_id',
        'exemption_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => EvidenceStatus::class,
        ];
    }

    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(Deliverable::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(EvidenceVersion::class, 'current_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(EvidenceVersion::class)->orderBy('version_number');
    }

    /**
     * Returns the version the docente should keep editing: the existing
     * current version if it hasn't been submitted yet, or a brand new one
     * otherwise. Each adjustment-and-resend cycle produces a new version;
     * the previous one is never modified or lost (see business rules in
     * [[project-sigae-uts-stack]] Módulo 5/6).
     */
    public function startOrGetDraftVersion(User $actor): EvidenceVersion
    {
        if ($draft = $this->draftVersionOrNull()) {
            return $draft;
        }

        $nextVersionNumber = ($this->versions()->max('version_number') ?? 0) + 1;

        $version = $this->versions()->create([
            'version_number' => $nextVersionNumber,
            'created_by' => $actor->id,
        ]);

        // Vencida se queda Vencida mientras se edita, en vez de pasar a
        // Borrador — regla nueva de la directora (due_at no bloquea,
        // closes_at sí): evidences:mark-overdue solo consulta Pendiente/
        // Borrador, así que si el estado se quedara en Borrador aquí, la
        // próxima corrida del comando la volvería a marcar Vencida cada
        // noche mientras el docente sigue editando (y reenviaría el aviso
        // de vencimiento). Al conservar Vencida, el comando nunca vuelve a
        // tocarla — mismo patrón que Devuelta, que tampoco es reprocesada
        // por ningún cron.
        $this->update([
            'current_version_id' => $version->id,
            'status' => $this->status === EvidenceStatus::Expired ? EvidenceStatus::Expired : EvidenceStatus::Draft,
        ]);

        // The initial "if" check above already cached a (null) currentVersion
        // relation lookup on this instance; update() doesn't invalidate it,
        // so without this the caller would see a stale null despite the
        // current_version_id column now pointing at the new version.
        $this->setRelation('currentVersion', $version);

        return $version;
    }

    /**
     * Misma condición que el "if" de arriba, pero de solo lectura — para
     * poder consultar contra qué versión contaría de verdad un archivo
     * nuevo (currentVersion solo si todavía no se envió) SIN crear
     * ninguna versión cuando no hace falta. Ver EvidenceWorkspace::
     * saveDraft(): antes contaba contra currentVersion directamente, que
     * tras una reapertura sigue siendo la versión YA aprobada (con
     * submitted_at ya puesto) hasta la primera edición real — bloqueando
     * cualquier archivo nuevo contra un límite que en realidad aplica a
     * una versión distinta, todavía sin crear.
     */
    public function draftVersionOrNull(): ?EvidenceVersion
    {
        return $this->currentVersion && $this->currentVersion->submitted_at === null
            ? $this->currentVersion
            : null;
    }

    public function submitCurrentVersion(): void
    {
        $version = $this->currentVersion;
        $version->update(['submitted_at' => now()]);
        $this->update(['status' => EvidenceStatus::Submitted]);

        // Punto 9 de la revisión de la directora: la bitácora registra que
        // se incluyó un comentario (sí/no), nunca su texto — EvidenceVersion
        // sigue sin usar el trait Auditable a propósito.
        AuditLog::record('evidence_submitted', $this, [
            'has_comment' => filled($version->submission_comment),
        ]);

        $this->user->notify(new EvidenceSubmissionConfirmedNotification($this));
        Notification::send($this->reviewerRecipients(), new EvidencePendingReviewNotification($this));

        QueueFlusher::deferFlush();
    }

    /**
     * Registra la aprobación de una revisión: crea el Review (con su
     * observación opcional) y mueve el estado, todo en un único punto —
     * antes vivía inline en ReviewShow::approve(), igual que
     * returnCurrentReviewForAdjustment() reemplaza a
     * ReviewShow::returnForAdjustment(). Se centraliza aquí para que las
     * 5 transiciones de estado (enviar, aprobar, devolver, eximir, quitar
     * exención) vivan todas en el modelo, en vez de que dos de ellas
     * queden como excepción sin justificación aparente.
     *
     * Cuadro de seguimiento, punto 17: cuando un ámbito tiene dos líderes
     * vigentes (sustitución/suplencia con vigencias solapadas, permitido
     * a propósito — ver Leadership), ambos pueden abrir la misma
     * evidencia Enviada a la vez. ReviewShow ya revalidaba el estado,
     * pero solo contra la copia en memoria cargada al abrir la página —
     * una condición de carrera real (TOCTOU): los dos podían leer
     * "Enviada" antes de que cualquiera confirmara su escritura y
     * terminar los dos creando una fila en `reviews`. Devuelve false (sin
     * escribir nada) si, bajo un bloqueo de fila dentro de la misma
     * transacción, la evidencia ya no está Enviada.
     */
    public function approveCurrentReview(User $reviewer, ?string $observation = null): bool
    {
        if (! $this->resolveReviewAtomically(fn () => $this->recordReview($reviewer, ReviewDecision::Approved, $observation), EvidenceStatus::Approved)) {
            return false;
        }

        $reviewer->notify(new EvidenceApprovalConfirmedNotification($this));
        $this->user->notify(new EvidenceApprovedNotification($this));

        QueueFlusher::deferFlush();

        return true;
    }

    public function returnCurrentReviewForAdjustment(User $reviewer, string $observation): bool
    {
        if (! $this->resolveReviewAtomically(fn () => $this->recordReview($reviewer, ReviewDecision::Returned, $observation), EvidenceStatus::NeedsAdjustment)) {
            return false;
        }

        $reviewer->notify(new EvidenceReturnConfirmedNotification($this));
        $this->user->notify(new EvidenceNeedsAdjustmentNotification($this));

        QueueFlusher::deferFlush();

        return true;
    }

    /**
     * Vuelve a comprobar el estado DENTRO de la transacción, sobre la
     * fila bloqueada con lockForUpdate() — mismo patrón ya usado en
     * CatalogDeletionService para la misma clase de condición de carrera.
     * Si para cuando se obtiene el bloqueo la evidencia ya no está
     * Enviada (porque la otra persona con acceso ya decidió), no escribe
     * nada y devuelve false.
     */
    private function resolveReviewAtomically(callable $recordReview, EvidenceStatus $newStatus): bool
    {
        return DB::transaction(function () use ($recordReview, $newStatus) {
            $locked = self::query()->whereKey($this->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== EvidenceStatus::Submitted) {
                return false;
            }

            $recordReview();
            $this->update(['status' => $newStatus]);

            return true;
        });
    }

    private function recordReview(User $reviewer, ReviewDecision $decision, ?string $observation): void
    {
        $review = $this->currentVersion->reviews()->create([
            'reviewer_id' => $reviewer->id,
            'decision' => $decision,
            'decided_at' => now(),
        ]);

        if (filled($observation)) {
            $review->observations()->create(['body' => $observation]);
        }
    }

    /**
     * El docente dueño de la evidencia se exime a sí mismo (otra
     * prioridad le impide cumplir esta entrega), o Administración/
     * Coordinación lo hace por él — EvidencePolicy::markExempt() exige
     * además que el estado actual sea Pendiente o Devuelta (nunca
     * Enviada/Aprobada: una revisión en curso o ya resuelta no se puede
     * eximir por detrás). El docente deja de estar obligado a este
     * entregable (no cuenta en su % de avance, ver ComplianceCalculator) y
     * no puede editarla/enviarla mientras la exención esté activa.
     *
     * La razón se guarda en `exemption_reason` (dato de negocio real,
     * visible en la propia evidencia) Y queda registrada en la bitácora
     * de auditoría además del registro automático de "updated" que ya
     * produce Auditable — este segundo registro es intencional: captura
     * el "por qué" con su propia traducción en AuditLogPresenter, que el
     * diff genérico de campos no puede expresar igual de claro.
     */
    public function markExempt(string $reason): void
    {
        $previousStatus = $this->status;

        $this->update(['status' => EvidenceStatus::Exempt, 'exemption_reason' => $reason]);

        AuditLog::record('evidence_marked_exempt', $this, [
            'justification' => $reason,
            'previous_status' => $previousStatus->value,
        ]);

        // auth()->user() ya es la fuente del actor para el registro de
        // auditoría de arriba (vía AuditLog::record() -> auth()->id());
        // se reutiliza aquí por el mismo motivo, en vez de agregar un
        // parámetro $actor que solo serviría para esto.
        if (auth()->check()) {
            auth()->user()->notify(new EvidenceExemptionConfirmedNotification($this));
        }

        // El propio docente ya sabe por qué (la acción pudo haber sido
        // suya) — se le notifica igual, sea quien sea el actor, para que
        // quede un rastro consistente sin importar quién la ejecutó.
        $this->user->notify(new EvidenceExemptedNotification($this));

        $this->notifyLeadersOfExemptionChange(new EvidenceExemptedForLeaderNotification($this, $reason));

        QueueFlusher::deferFlush();
    }

    /**
     * Deshace una exención — nunca se edita el estado directamente, solo a
     * través de esta acción explícita, para que quede su propio rastro de
     * auditoría. La evidencia vuelve a "pendiente": si la fecha límite ya
     * pasó, el próximo `evidences:mark-overdue` la marcará vencida de
     * nuevo, que es el comportamiento correcto. `exemption_reason` se
     * limpia (ya no aplica a una evidencia que no está exenta), pero se
     * captura antes de limpiarla para dejarla en la propia fila de
     * auditoría y en el aviso a los líderes — "qué fue lo que se
     * revirtió" es información real, no solo "se revirtió algo".
     */
    public function removeExemption(): void
    {
        $previousReason = $this->exemption_reason;

        $this->update(['status' => EvidenceStatus::Pending, 'exemption_reason' => null]);

        AuditLog::record('evidence_exemption_removed', $this, array_filter([
            'previous_reason' => $previousReason,
        ]));

        $this->notifyLeadersOfExemptionChange(new EvidenceExemptionRemovedForLeaderNotification($this, $previousReason));

        QueueFlusher::deferFlush();
    }

    /**
     * Mismos destinatarios que una evidencia recién enviada
     * (reviewerRecipients(): líder(es) vigentes del ámbito, o Coordinación
     * si nadie cubre ese ámbito ahora mismo) — eximir o revertir una
     * evidencia cambia lo que ese líder tiene pendiente de revisar, así
     * que le interesa enterarse igual que si hubiera sido enviada. Se
     * excluye al propio actor (Administrador/Coordinación puede coincidir
     * con el destinatario de respaldo) para no auto-notificarlo dos veces:
     * ya recibe su propia confirmación en markExempt().
     */
    private function notifyLeadersOfExemptionChange(EvidenceStatusNotification $notification): void
    {
        $recipients = $this->reviewerRecipients()
            ->when(auth()->check(), fn ($users) => $users->reject(fn (User $u) => $u->id === auth()->id()));

        Notification::send($recipients, $notification);
    }

    public function reviews(): HasManyThrough
    {
        return $this->hasManyThrough(Review::class, EvidenceVersion::class, 'evidence_id', 'evidence_version_id')
            ->latest('decided_at');
    }

    /**
     * The teacher_assignment row that ties this evidence's docente to the
     * activity/period/program_unit scope a líder's leadership is checked
     * against (see User::canLeadAssignment()). Cross-cutting evidence has
     * no activity, so it has no such scope — only Admin/Coordinación
     * review it.
     */
    public function matchingTeacherAssignment(): ?TeacherAssignment
    {
        if ($this->deliverable->isCrossCutting()) {
            return null;
        }

        return TeacherAssignment::where('user_id', $this->user_id)
            ->where('activity_id', $this->deliverable->activity_id)
            ->where('academic_period_id', $this->deliverable->academic_period_id)
            ->first();
    }

    public function isViewableBy(User $user): bool
    {
        if ($user->id === $this->user_id) {
            return true;
        }

        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination, RoleName::Auditor])) {
            return true;
        }

        if ($user->hasRole(RoleName::Leader)) {
            $assignment = $this->matchingTeacherAssignment();

            return $assignment && $user->canLeadAssignment($assignment);
        }

        return false;
    }

    /**
     * El líder vigente de la actividad es siempre el revisor primario
     * (RS-005, RF-027, RF-056 a RF-059 del documento de alcance). Dos
     * excepciones, ambas de respaldo — compartidas por Administrador y
     * Coordinación desde el punto 1 de la revisión de perfil Coordinación
     * (antes solo Administrador; ver manual-tecnico.md para la
     * reinterpretación de esos tres requisitos):
     *
     * - Compromisos transversales: no tienen actividad, así que
     *   estructuralmente nunca pueden tener un líder que los cubra
     *   (matchingTeacherAssignment() siempre null para ellos).
     * - Actividad sin ningún líder vigente en este momento (nadie fue
     *   asignado, o su liderazgo ya terminó): sin este respaldo, esas
     *   evidencias quedarían permanentemente sin nadie que las apruebe o
     *   devuelva.
     *
     * En ambos casos, si en algún momento un líder vigente llega a cubrir
     * ese ámbito, vuelve a ser el único revisor — este respaldo nunca
     * compite con un líder vigente, solo cubre su ausencia (mientras
     * exista uno, Coordinación/Administrador reciben 403 igual que hoy).
     */
    public function isReviewableBy(User $user): bool
    {
        // Nadie revisa su propia evidencia, incluso si también tiene rol de
        // líder, Administrador o Coordinación (conflicto de interés).
        if ($user->id === $this->user_id) {
            return false;
        }

        if ($this->deliverable->isCrossCutting()) {
            return $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
        }

        $assignment = $this->matchingTeacherAssignment();

        if ($user->hasRole(RoleName::Leader) && $assignment && $user->canLeadAssignment($assignment)) {
            return true;
        }

        return $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination])
            && ! self::hasAnyLeaderCoveringAssignment($assignment);
    }

    /**
     * Mismo criterio de vigencia que User::canLeadAssignment(), pero sin
     * acotar a un usuario: ¿existe AL MENOS UN líder vigente para este
     * ámbito, sea quien sea? Si no hay ninguna asignación que mirar
     * (actividad fuera de cualquier distribución docente — no debería
     * pasar en la práctica, pero no hay líder posible sin ella), se trata
     * igual que "sin líder vigente".
     */
    private static function hasAnyLeaderCoveringAssignment(?TeacherAssignment $assignment): bool
    {
        if (! $assignment) {
            return false;
        }

        return Leadership::where('academic_period_id', $assignment->academic_period_id)
            ->where('program_unit_id', $assignment->program_unit_id)
            ->where(fn ($q) => $q->whereNull('activity_id')->orWhere('activity_id', $assignment->activity_id))
            ->where('starts_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->exists();
    }

    /**
     * A quién avisar por correo cuando esta evidencia se envía: los
     * líderes vigentes del ámbito (actividad + programa + periodo) de
     * esta evidencia, igual criterio de vigencia que
     * User::canLeadAssignment(). Si el entregable es transversal (no
     * tiene actividad, luego nunca tiene líder por diseño) o si nadie
     * cubre ese ámbito en este momento, cae a Coordinación — para que
     * ninguna evidencia enviada se quede sin que nadie se entere.
     */
    public function reviewerRecipients(): Collection
    {
        $assignment = $this->matchingTeacherAssignment();

        $leaders = $assignment
            ? User::whereHas('leaderships', fn ($query) => $query
                ->where('academic_period_id', $assignment->academic_period_id)
                ->where('program_unit_id', $assignment->program_unit_id)
                ->where(fn ($q) => $q->whereNull('activity_id')->orWhere('activity_id', $assignment->activity_id))
                ->where('starts_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now())))
                ->get()
            : collect();

        $recipients = $leaders->isEmpty() ? self::coordinationUsers() : $leaders;

        // Defensivo: si la misma persona es a la vez el docente dueño de
        // la evidencia y líder/coordinación de su propio ámbito, no debe
        // notificarse a sí misma como revisora (mismo principio de
        // isReviewableBy(): nadie revisa su propia evidencia).
        return $recipients->reject(fn (User $user) => $user->id === $this->user_id)->values();
    }

    public static function coordinationUsers(): Collection
    {
        return User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Coordination->value))
            ->where('is_active', true)
            ->get();
    }

    /**
     * Versión "muchas evidencias a la vez" de isReviewableBy() — misma
     * regla de negocio, expresada como JOIN en vez de traer todas las
     * evidencias a PHP y llamar isReviewableBy() evidencia por evidencia
     * (eso disparaba matchingTeacherAssignment() + canLeadAssignment(),
     * 2 consultas nuevas por fila). isReviewableBy() sigue existiendo tal
     * cual para el chequeo de una sola evidencia (EvidencePolicy::review()),
     * donde no tiene sentido montar un JOIN para una fila.
     *
     * Los LEFT JOIN (no INNER) son necesarios porque hay tres caminos
     * independientes para que una fila cuente como revisable — liderazgo
     * vigente de $user (empareja por user_id + activity_id +
     * academic_period_id vía teacher_assignments, luego liderazgo vigente
     * en leaderships: mismo período + programa, actividad-o-null, dentro
     * de starts_at/ends_at), ser Administrador o Coordinación sobre un
     * compromiso transversal, o ser Administrador o Coordinación sobre
     * una actividad sin NINGÚN líder vigente (el segundo join a
     * "leaderships", sin acotar a $user->id, detecta si existe al menos
     * uno) — y los tres deben poder ser ciertos a la vez para alguien con
     * varios roles (si fueran INNER JOIN, una fila que no matchea el
     * primer camino se descartaría antes de llegar al WHERE, sin darle
     * chance a los otros). Si esta regla cambia, hay que actualizar
     * también isReviewableBy().
     *
     * $onlyViaLeaderRole: true excluye los dos caminos de respaldo (aunque
     * $user sea Administrador o Coordinación) — para cuando interesa
     * específicamente lo que depende del rol Líder de $user, no todo lo
     * que podría revisar por cualquier otro motivo. Dashboard::leaderPanel()
     * lo usa para su contador "en tu ámbito" (no debe mezclar compromisos
     * transversales ni actividades sin líder ahí aunque el líder también
     * tenga otro rol), y UserForm::pendingReviewCountForLeader() lo usa
     * para no bloquear quitar el rol Líder por evidencias que en realidad
     * dependen de otro rol de esa misma persona.
     */
    public function scopeReviewableBy(Builder $query, User $user, bool $onlyViaLeaderRole = false): Builder
    {
        $viaLeader = $user->hasRole(RoleName::Leader);
        $viaBackup = ! $onlyViaLeaderRole && $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);

        if (! $viaLeader && ! $viaBackup) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->leftJoin('deliverables', 'deliverables.id', '=', 'evidences.deliverable_id')
            ->leftJoin('teacher_assignments', function ($join) {
                $join->on('teacher_assignments.user_id', '=', 'evidences.user_id')
                    ->on('teacher_assignments.activity_id', '=', 'deliverables.activity_id')
                    ->on('teacher_assignments.academic_period_id', '=', 'deliverables.academic_period_id');
            })
            ->leftJoin('leaderships', function ($join) use ($user) {
                $join->on('leaderships.academic_period_id', '=', 'teacher_assignments.academic_period_id')
                    ->on('leaderships.program_unit_id', '=', 'teacher_assignments.program_unit_id')
                    ->where(function ($q) {
                        $q->whereNull('leaderships.activity_id')
                            ->orWhereColumn('leaderships.activity_id', 'teacher_assignments.activity_id');
                    })
                    ->where('leaderships.user_id', $user->id)
                    ->where('leaderships.starts_at', '<=', now())
                    ->where(function ($q) {
                        $q->whereNull('leaderships.ends_at')->orWhere('leaderships.ends_at', '>=', now());
                    });
            })
            ->leftJoin('leaderships as any_leaderships', function ($join) {
                $join->on('any_leaderships.academic_period_id', '=', 'teacher_assignments.academic_period_id')
                    ->on('any_leaderships.program_unit_id', '=', 'teacher_assignments.program_unit_id')
                    ->where(function ($q) {
                        $q->whereNull('any_leaderships.activity_id')
                            ->orWhereColumn('any_leaderships.activity_id', 'teacher_assignments.activity_id');
                    })
                    ->where('any_leaderships.starts_at', '<=', now())
                    ->where(function ($q) {
                        $q->whereNull('any_leaderships.ends_at')->orWhere('any_leaderships.ends_at', '>=', now());
                    });
            })
            ->where(function ($query) use ($viaLeader, $viaBackup) {
                if ($viaLeader) {
                    $query->orWhereNotNull('leaderships.id');
                }

                if ($viaBackup) {
                    $query->orWhereNull('deliverables.activity_id');

                    $query->orWhere(function ($q) {
                        $q->whereNotNull('deliverables.activity_id')
                            ->whereNull('any_leaderships.id');
                    });
                }
            })
            ->where('evidences.user_id', '!=', $user->id)
            ->select('evidences.*')
            ->distinct();
    }
}
