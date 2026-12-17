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
use App\Services\Reviews\ReviewerResolver;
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
     * Prompt 4 (quién entrega), RF9/RF11: si el destinatario de ESTA
     * evidencia la tiene como obligatoria u opcional — delega en
     * Deliverable::recipientIsMandatory() (mismo criterio/caché de
     * relación cargada) para no duplicar la consulta.
     */
    public function isMandatoryForRecipient(): bool
    {
        return $this->deliverable->recipientIsMandatory($this->user_id);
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

        // RF6/CA8: si el docente entrega mientras tiene una solicitud de
        // exención Pendiente, esta se retira sola — ya no tiene sentido
        // seguir pidiendo que lo eximan de algo que acaba de cumplir.
        ExemptionRequest::pendingFor($this)?->withdraw();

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
     * auditoría. RF19: la evidencia vuelve al estado que corresponda según
     * su fecha límite (Pendiente o Vencida, ver dueDateStatus()) — no
     * siempre Pendiente: si la fecha límite ya pasó, el próximo
     * `evidences:mark-overdue` la habría marcado Vencida de todos modos, así
     * que revertir aquí mismo evita una ventana de un día mostrando un
     * estado incorrecto. `exemption_reason` se limpia (ya no aplica a una
     * evidencia que no está exenta), pero se captura antes de limpiarla
     * para dejarla en la propia fila de auditoría y en el aviso a los
     * líderes — "qué fue lo que se revirtió" es información real, no solo
     * "se revirtió algo". `$reason` (RF19, obligatorio para Coordinación)
     * es el motivo de REVERTIR, distinto del `previous_reason` (por qué
     * había quedado exenta) — ambos quedan en la bitácora.
     */
    public function removeExemption(string $reason): void
    {
        $previousReason = $this->exemption_reason;
        $resultingStatus = $this->dueDateStatus();

        $this->update(['status' => $resultingStatus, 'exemption_reason' => null]);

        AuditLog::record('evidence_exemption_removed', $this, array_filter([
            'reason' => $reason,
            'previous_reason' => $previousReason,
        ]));

        $this->notifyLeadersOfExemptionChange(new EvidenceExemptionRemovedForLeaderNotification($this, $previousReason, $resultingStatus));

        QueueFlusher::deferFlush();
    }

    /**
     * RF18/RF19: el estado "real" que le correspondería a esta evidencia
     * ahora mismo, solo por fecha límite — mismo criterio exacto que ya usa
     * a diario el comando `evidences:mark-overdue`
     * (App\Console\Commands\MarkOverdueEvidences), aplicado aquí de forma
     * síncrona en vez de esperar a la próxima corrida.
     */
    private function dueDateStatus(): EvidenceStatus
    {
        return $this->deliverable->due_at->isPast() ? EvidenceStatus::Expired : EvidenceStatus::Pending;
    }

    /**
     * RF18: al rechazar una solicitud de exención, "la evidencia sigue
     * como estaba; si la fecha límite ya pasó, queda Vencido" — nunca se
     * marcó Exenta por una simple solicitud (ver ExemptionDeciderResolver/
     * ExemptionRequest::approve()), así que a diferencia de
     * removeExemption() aquí no hay nada que "deshacer": el estado actual
     * (Pendiente o Borrador) ya es el real, y solo se mueve a Vencida si la
     * fecha límite pasó MIENTRAS la solicitud estuvo pendiente — nunca al
     * revés (nunca de Borrador a Pendiente solo porque no venció). Mismo
     * criterio exacto que MarkOverdueEvidences, incluyendo que Devuelta
     * (NeedsAdjustment) nunca vence automáticamente por ningún camino.
     */
    public function reevaluateAfterExemptionRejected(): void
    {
        if (! in_array($this->status, [EvidenceStatus::Pending, EvidenceStatus::Draft], true)) {
            return;
        }

        if ($this->deliverable->due_at->isPast()) {
            $this->update(['status' => EvidenceStatus::Expired]);
        }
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

            if ($assignment && $user->canLeadAssignment($assignment)) {
                return true;
            }
        }

        // Prompt 5 (revisores asignados y reparto), RF1/RF2/RF17/RF18: un
        // revisor asignado sin ningún otro rol solo puede ver lo que de
        // verdad le toca revisar — isReviewableBy() ya resuelve
        // exactamente eso (incluye al líder/coordinación/administrador
        // también, pero esos ya salieron true arriba si aplica, así que
        // aquí solo aporta algo nuevo para un docente sin ningún rol de
        // los de arriba). CA2: otra evidencia de la misma persona, en otro
        // entregable donde este usuario no es el revisor asignado, sigue
        // devolviendo false.
        return $this->isReviewableBy($user);
    }

    /**
     * Delegado por completo a App\Services\Reviews\ReviewerResolver
     * (prompt 2, RF8) — único lugar donde vive el orden de revisión de 5
     * niveles (actividad > subcomponente > componente > programa >
     * coordinación, con Administrador como último respaldo). Se
     * mantiene aquí solo porque EvidencePolicy::review() necesita un
     * método de instancia para autorizar un Gate.
     */
    public function isReviewableBy(User $user): bool
    {
        return ReviewerResolver::canReview($user, $this);
    }

    /**
     * A quién avisar por correo cuando esta evidencia se envía (o cuando
     * se exime/revierte una exención, ver notifyLeadersOfExemptionChange())
     * — los mismos usuarios que de verdad la revisarían ahora mismo, según
     * App\Services\Reviews\ReviewerResolver::reviewersFor(). Así que si
     * nadie cubre su ámbito, cae a Coordinación (o Administrador, RF14),
     * para que ninguna evidencia enviada se quede sin que nadie se
     * entere.
     */
    public function reviewerRecipients(): Collection
    {
        return ReviewerResolver::reviewersFor($this);
    }

    public static function coordinationUsers(): Collection
    {
        return User::whereHas('roles', fn ($query) => $query->where('name', RoleName::Coordination->value))
            ->where('is_active', true)
            ->get();
    }

    /**
     * Versión "muchas evidencias a la vez" de isReviewableBy()/
     * ReviewerResolver::reviewersFor() — misma regla de negocio
     * (cascada de 4 niveles de liderazgo + respaldo de Coordinación/
     * Administrador, prompt 2 RF8), expresada como JOIN en vez de traer
     * todas las evidencias a PHP y resolverlas una por una (eso dispararía
     * varias consultas nuevas por fila). isReviewableBy() sigue existiendo
     * tal cual para el chequeo de una sola evidencia (EvidencePolicy::
     * review()), donde no tiene sentido montar este JOIN para una fila.
     * Si la regla de ReviewerResolver cambia, hay que actualizar también
     * esta consulta — no hay forma de compartir el mismo código entre una
     * decisión por fila y un JOIN masivo.
     *
     * Por cada uno de los 4 niveles (actividad, subcomponente, componente,
     * programa) se hace un LEFT JOIN "my_*" (liderazgo vigente de $user en
     * ese nivel) y uno "any_*" (liderazgo vigente de cualquiera en ese
     * nivel, para saber si ese nivel está cubierto y así poder descartar
     * los niveles más amplios — RF8 se detiene en el primero no vacío).
     * Los LEFT JOIN (no INNER) son necesarios porque hay varios caminos
     * independientes para que una fila cuente como revisable, y deben
     * poder ser ciertos a la vez para alguien con varios roles.
     *
     * RF10 (Activity::no_leader) y los compromisos transversales saltan
     * directo al respaldo, ignorando a propósito cualquier liderazgo de
     * "todo el programa" que exista (CA4). RF14 (administrador solo si el
     * único coordinador es el autor) se resuelve con los IDs de
     * coordinadores activos, ya conocidos antes de construir la consulta
     * (tabla minúscula, nunca más de un puñado de filas) — evita tener
     * que contar coordinadores por cada fila de evidencia.
     *
     * $onlyViaLeaderRole: true excluye los caminos de respaldo (aunque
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
        $viaCoordination = ! $onlyViaLeaderRole && $user->hasRole(RoleName::Coordination);
        $viaAdministrator = ! $onlyViaLeaderRole && $user->hasRole(RoleName::Administrator);
        // Prompt 5 (revisores asignados y reparto), RF2/RF17: ser revisor
        // asignado no depende de ningún rol — hasta un Administrador que
        // además sea revisor asignado de algo fuera de su respaldo normal
        // debe verlo aquí. $onlyViaLeaderRole (RF2: revisar no da el rol
        // Líder) sigue excluyendo este camino, igual que ya excluye
        // Coordinación/Administrador arriba — es "solo lo que depende del
        // rol Líder de $user", y un revisor asignado no depende de ningún
        // rol.
        $viaAssignedReviewer = ! $onlyViaLeaderRole;

        if (! $viaLeader && ! $viaCoordination && ! $viaAdministrator && ! $viaAssignedReviewer) {
            return $query->whereRaw('1 = 0');
        }

        $coordinatorIds = self::coordinationUsers()->pluck('id')->all();

        $query = $query
            ->leftJoin('deliverables', 'deliverables.id', '=', 'evidences.deliverable_id')
            ->leftJoin('activities', 'activities.id', '=', 'deliverables.activity_id')
            ->leftJoin('teacher_assignments', function ($join) {
                $join->on('teacher_assignments.user_id', '=', 'evidences.user_id')
                    ->on('teacher_assignments.activity_id', '=', 'deliverables.activity_id')
                    ->on('teacher_assignments.academic_period_id', '=', 'deliverables.academic_period_id');
            })
            // Prompt 5: el revisor puntual de ESTE destinatario en modo
            // Repartido — solo existe esta fila si el destinatario ya
            // tiene una evidencia (siempre cierto aquí, "evidences" es la
            // tabla base) y de verdad es destinatario del entregable.
            ->leftJoin('deliverable_recipients as my_recipient_row', function ($join) {
                $join->on('my_recipient_row.deliverable_id', '=', 'deliverables.id')
                    ->on('my_recipient_row.user_id', '=', 'evidences.user_id');
            });

        foreach (['activity', 'subcomponent', 'component', 'program'] as $level) {
            $query = $this->joinLeadershipLevel($query, $level, 'my_'.$level, $user->id);
            $query = $this->joinLeadershipLevel($query, $level, 'any_'.$level, null);
        }

        return $query
            ->where(function ($outer) use ($viaLeader, $viaCoordination, $viaAdministrator, $viaAssignedReviewer, $coordinatorIds, $user) {
                // Prompt 5, RF14/RF16: nivel 0 — si $user es el revisor
                // asignado (todo el pool en Compartido, o el reviewer_id
                // puntual en Repartido), nada más importa. Nunca depende
                // de ser autor/no-autor porque reviewersFor() ya excluye
                // al autor del pool antes de guardarlo (RF12): un revisor
                // nunca puede serlo de sí mismo, así que esta condición no
                // necesita excluirlo aparte (el where('user_id', '!=')
                // final de abajo lo cubre igual que a los demás niveles).
                if ($viaAssignedReviewer) {
                    $outer->orWhere(function ($q) use ($user) {
                        $q->where(function ($shared) use ($user) {
                            $shared->where('deliverables.reviewer_sharing_mode', 'shared')
                                ->whereExists(function ($sub) use ($user) {
                                    $sub->selectRaw('1')
                                        ->from('deliverable_reviewers')
                                        ->whereColumn('deliverable_reviewers.deliverable_id', 'deliverables.id')
                                        ->where('deliverable_reviewers.user_id', $user->id);
                                });
                        })->orWhere(function ($split) use ($user) {
                            $split->where('deliverables.reviewer_sharing_mode', 'split')
                                ->where('my_recipient_row.reviewer_id', $user->id);
                        });
                    });
                }

                if ($viaLeader) {
                    $outer->orWhere(function ($q) {
                        // RF10/CA4: una actividad "Sin líder" nunca llega a
                        // través de ningún liderazgo, ni siquiera uno de
                        // todo el programa.
                        $q->where(fn ($q2) => $q2->whereNull('activities.no_leader')->orWhere('activities.no_leader', false));

                        $q->where(function ($levels) {
                            $levels->whereNotNull('my_activity.id')
                                ->orWhere(fn ($q2) => $q2->whereNull('any_activity.id')->whereNotNull('my_subcomponent.id'))
                                ->orWhere(fn ($q2) => $q2->whereNull('any_activity.id')->whereNull('any_subcomponent.id')->whereNotNull('my_component.id'))
                                ->orWhere(fn ($q2) => $q2->whereNull('any_activity.id')->whereNull('any_subcomponent.id')->whereNull('any_component.id')->whereNotNull('my_program.id'));
                        });

                        // Prompt 5, RF14: un revisor asignado (nivel 0)
                        // eclipsa al líder, exista o no — nunca aparece
                        // esta fila como revisable por él mientras haya
                        // alguien asignado.
                        $q->whereNot(fn ($not) => $this->applyHasAssignedReviewerCondition($not));
                    });
                }

                // Respaldo de Coordinación: siempre que el ámbito caiga
                // en backup (transversal, "Sin líder", o nadie lo cubre).
                if ($viaCoordination) {
                    $outer->orWhere(function ($q) {
                        $this->applyBackupScopeCondition($q);
                        $q->whereNot(fn ($not) => $this->applyHasAssignedReviewerCondition($not));
                    });
                }

                // Respaldo de Administrador (RF14): lo mismo, pero solo
                // para las evidencias cuyo autor es, quitándolo a él, el
                // único coordinador activo que quedaría (o no hay ninguno).
                if ($viaAdministrator && (empty($coordinatorIds) || count($coordinatorIds) === 1)) {
                    $outer->orWhere(function ($q) use ($coordinatorIds) {
                        $this->applyBackupScopeCondition($q);
                        $q->whereNot(fn ($not) => $this->applyHasAssignedReviewerCondition($not));

                        if (! empty($coordinatorIds)) {
                            $q->whereIn('evidences.user_id', $coordinatorIds);
                        }
                    });
                }
            })
            ->where('evidences.user_id', '!=', $user->id)
            ->select('evidences.*')
            ->distinct();
    }

    /**
     * La condición "este ámbito cae en el respaldo de Coordinación/
     * Administrador" (transversal, "Sin líder", o ningún nivel cubierto
     * por nadie más que el propio autor) — compartida por los dos
     * caminos de scopeReviewableBy() para no repetirla dos veces.
     */
    private function applyBackupScopeCondition(Builder $query): Builder
    {
        return $query->whereNull('deliverables.activity_id')
            ->orWhere('activities.no_leader', true)
            ->orWhere(function ($nobody) {
                $nobody->whereNull('any_activity.id')
                    ->whereNull('any_subcomponent.id')
                    ->whereNull('any_component.id')
                    ->whereNull('any_program.id');
            });
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF14/RF16: "¿esta fila
     * tiene AL MENOS UN revisor asignado, sea quien sea?" — versión en
     * SQL de assignedReviewersFor() no vacío, usada para apagar (whereNot)
     * los otros niveles de scopeReviewableBy() cuando el nivel 0 ya
     * resuelve la fila. En Compartido exige que el pool no esté vacío
     * (EXISTS); en Repartido, que el destinatario tenga un reviewer_id
     * puntual (ver el LEFT JOIN "my_recipient_row" en scopeReviewableBy()).
     */
    private function applyHasAssignedReviewerCondition(Builder $query): Builder
    {
        return $query->where(function ($shared) {
            $shared->where('deliverables.reviewer_sharing_mode', 'shared')
                ->whereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('deliverable_reviewers')
                        ->whereColumn('deliverable_reviewers.deliverable_id', 'deliverables.id');
                });
        })->orWhere(function ($split) {
            $split->where('deliverables.reviewer_sharing_mode', 'split')
                ->whereNotNull('my_recipient_row.reviewer_id');
        });
    }

    /**
     * Un LEFT JOIN de "leaderships" para un nivel de RF8 ($level: activity/
     * subcomponent/component/program), bajo el alias $alias — con
     * $userId se acota a los liderazgos de ese usuario (los joins "my_*");
     * con $userId null, a los de cualquiera (los joins "any_*", usados
     * para saber si ese nivel está cubierto por alguien).
     */
    private function joinLeadershipLevel(Builder $query, string $level, string $alias, ?int $userId): Builder
    {
        return $query->leftJoin("leaderships as {$alias}", function ($join) use ($level, $alias, $userId) {
            $join->on("{$alias}.academic_period_id", '=', 'teacher_assignments.academic_period_id')
                ->on("{$alias}.program_unit_id", '=', 'teacher_assignments.program_unit_id');

            match ($level) {
                'activity' => $join->whereColumn("{$alias}.activity_id", 'teacher_assignments.activity_id'),
                'subcomponent' => $join->whereNull("{$alias}.activity_id")
                    ->whereColumn("{$alias}.subcomponent_id", 'activities.subcomponent_id')
                    ->whereNotNull('activities.subcomponent_id'),
                'component' => $join->whereNull("{$alias}.activity_id")
                    ->whereNull("{$alias}.subcomponent_id")
                    ->whereColumn("{$alias}.component_id", 'activities.component_id'),
                'program' => $join->whereNull("{$alias}.activity_id")
                    ->whereNull("{$alias}.subcomponent_id")
                    ->whereNull("{$alias}.component_id"),
            };

            if ($userId !== null) {
                $join->where("{$alias}.user_id", $userId);
            } else {
                // RF9: un liderazgo del propio autor nunca cuenta como
                // "este nivel está cubierto" — si no, un docente que
                // lidera su propia actividad (CA2) bloquearía el paso al
                // siguiente nivel aunque, por ser el autor, él mismo no
                // pueda revisarla.
                $join->whereColumn("{$alias}.user_id", '!=', 'evidences.user_id');
            }

            $join->where("{$alias}.starts_at", '<=', now())
                ->where(fn ($q) => $q->whereNull("{$alias}.ends_at")->orWhere("{$alias}.ends_at", '>=', now()));
        });
    }
}
