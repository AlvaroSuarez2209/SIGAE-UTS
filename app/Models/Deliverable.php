<?php

namespace App\Models;

use App\Enums\AcademicPeriodStatus;
use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\DeliverableStatus;
use App\Enums\EmploymentType;
use App\Enums\EvidenceStatus;
use App\Enums\EvidenceType;
use App\Enums\PeriodicityType;
use App\Enums\RoleName;
use App\Models\Concerns\Auditable;
use App\Notifications\Evidence\EvidenceAssignedNotification;
use App\Services\Mail\QueueFlusher;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class Deliverable extends Model
{
    use Auditable, HasFactory;

    /**
     * Whitelist aplicada cuando este entregable admite evidencia tipo
     * "Archivo"/"Múltiples archivos" pero Administración/Coordinación
     * dejó `allowed_file_types` sin configurar (campo opcional, ver
     * DeliverableForm) — nunca se debe interpretar "sin configurar" como
     * "cualquier extensión es válida". Ver effectiveAllowedFileTypes() y
     * la sección de subida de archivos en docs/manual-tecnico.md.
     */
    public const DEFAULT_ALLOWED_FILE_TYPES = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

    protected $fillable = [
        'deliverable_template_id',
        'status',
        'academic_period_id',
        'activity_id',
        'cross_cutting_commitment_id',
        'name',
        'description',
        'instructions',
        'completion_criteria',
        'reference_url',
        'is_mandatory',
        'is_intersemester',
        'periodicity_type',
        'opens_at',
        'due_at',
        'closes_at',
        'allowed_evidence_types',
        'allowed_file_types',
        'max_files',
        'max_file_size_mb',
        'weight_percentage',
        'recipient_mode',
        'reviewer_sharing_mode',
        'reviewers_locked_by_coordination',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_mandatory' => 'boolean',
            'is_intersemester' => 'boolean',
            'reviewers_locked_by_coordination' => 'boolean',
            'status' => DeliverableStatus::class,
            'periodicity_type' => PeriodicityType::class,
            'opens_at' => 'datetime',
            'due_at' => 'datetime',
            'closes_at' => 'datetime',
            'allowed_evidence_types' => AsEnumCollection::of(EvidenceType::class),
            'allowed_file_types' => 'array',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DeliverableTemplate::class, 'deliverable_template_id');
    }

    public function academicPeriod(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function crossCuttingCommitment(): BelongsTo
    {
        return $this->belongsTo(CrossCuttingCommitment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Prompt 4 (quién entrega), RF5: `is_mandatory` viaja en el pivot — "el
     * valor obligatorio/opcional de ESTE destinatario", nunca el único
     * `is_mandatory` del entregable (ver recipientIsMandatory()).
     */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'deliverable_recipients')->withPivot('is_mandatory', 'reviewer_id');
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF4-RF10: el "pool" de
     * revisores de este entregable — en modo Compartido (reviewer_sharing_
     * mode) es directamente el nivel 0 de App\Services\Reviews\
     * ReviewerResolver; en modo Repartido es solo el conjunto de
     * candidatos válidos para recipients()->pivot->reviewer_id (ver
     * saveReviewers()). null = sin revisor asignado (RF16): todo sigue
     * funcionando como en el prompt 2.
     */
    public function reviewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'deliverable_reviewers')->withPivot('assigned_by_user_id')->withTimestamps();
    }

    /**
     * RF6: una vez Coordinación/Administrador asigna o cambia el pool de
     * este entregable, un Líder ya no puede volver a tocarlo — pero
     * Coordinación/Administrador sí puede seguir cambiándolo (el candado
     * nunca se vuelve a abrir para el líder, ni siquiera si Coordinación
     * no ha vuelto a guardar nada desde entonces).
     */
    public function reviewersLockedFor(User $user): bool
    {
        return $this->reviewers_locked_by_coordination && ! $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
    }

    /**
     * Reemplaza siempre el pool completo (nunca un merge parcial, mismo
     * criterio que syncEmploymentRules()/recipients()->sync()) y, en modo
     * Repartido, el revisor puntual de cada destinatario incluido en
     * $recipientReviewerMap — RF13: el llamador (DeliverableReviewers)
     * nunca incluye ahí a un destinatario cuya evidencia ya esté decidida
     * (Aprobada/Exenta), así que esas filas simplemente no se tocan aquí.
     * El candado de RF6 solo se cierra (nunca se vuelve a abrir) cuando
     * quien guarda es Coordinación/Administrador.
     *
     * $sharingMode null (pool vacío, RF16: "sin revisor asignado") vuelve
     * a dejar el entregable exactamente como si este prompt no existiera
     * — todo funciona de nuevo según el prompt 2.
     *
     * @param  array<int>  $reviewerUserIds
     * @param  array<int, int>  $recipientReviewerMap  destinatario user_id => revisor user_id
     */
    public function saveReviewers(array $reviewerUserIds, ?string $sharingMode, array $recipientReviewerMap, User $actor): void
    {
        $previousReviewerIds = $this->reviewers()->pluck('users.id')->sort()->values()->all();
        $previousMode = $this->reviewer_sharing_mode;

        DB::transaction(function () use ($reviewerUserIds, $sharingMode, $recipientReviewerMap, $actor) {
            $this->reviewers()->sync(collect($reviewerUserIds)->mapWithKeys(
                fn (int $id) => [$id => ['assigned_by_user_id' => $actor->id]]
            )->all());

            $this->forceFill([
                'reviewer_sharing_mode' => $sharingMode,
                'reviewers_locked_by_coordination' => $this->reviewers_locked_by_coordination
                    || $actor->hasAnyRole([RoleName::Administrator, RoleName::Coordination]),
            ])->save();

            if ($sharingMode === 'split') {
                foreach ($recipientReviewerMap as $recipientUserId => $reviewerUserId) {
                    $this->recipients()->updateExistingPivot($recipientUserId, ['reviewer_id' => $reviewerUserId]);
                }
            } else {
                // 'shared': el revisor puntual no significa nada en este
                // modo (ReviewerResolver nunca lo lee aquí) — se limpia
                // para que no reaparezca un valor fantasma si más tarde
                // se vuelve a Repartido sin pasar por "Distribuir
                // equitativamente". No es perder "quién decidió" (RF13):
                // eso vive aparte, en cada Review ya registrada, nunca en
                // esta columna de enrutamiento.
                DB::table('deliverable_recipients')
                    ->where('deliverable_id', $this->id)
                    ->update(['reviewer_id' => null]);
            }
        });

        AuditLog::record('deliverable_reviewers_changed', $this, [
            'previous_reviewer_ids' => $previousReviewerIds,
            'reviewer_ids' => collect($reviewerUserIds)->sort()->values()->all(),
            'previous_sharing_mode' => $previousMode,
            'sharing_mode' => $sharingMode,
            'recipient_reviewer_map' => $recipientReviewerMap ?: null,
        ]);
    }

    public function employmentRules(): HasMany
    {
        return $this->hasMany(DeliverableEmploymentRule::class);
    }

    /**
     * Prompt 4, RF3: la regla (Obligatorio/Opcional/No aplica) de esta
     * vinculación para este entregable — Mandatory si no hay fila (no
     * debería pasar normalmente: syncEmploymentRules() siempre escribe las
     * 6, pero un entregable creado antes de este prompt y todavía no
     * re-guardado podría no tenerlas todas si se le agrega una vinculación
     * nueva después; Mandatory es el valor histórico por defecto, igual
     * que is_mandatory lo era antes).
     */
    public function ruleFor(EmploymentType $employmentType): DeliverableEmploymentRuleType
    {
        $rule = $this->relationLoaded('employmentRules')
            ? $this->employmentRules->firstWhere('employment_type', $employmentType->value)
            : $this->employmentRules()->where('employment_type', $employmentType->value)->first();

        return $rule?->rule ?? DeliverableEmploymentRuleType::Mandatory;
    }

    /**
     * Reemplaza el juego completo de reglas (nunca un merge parcial) —
     * mismo criterio que recipients()->sync(). $rules: employment_type
     * (string) => DeliverableEmploymentRuleType.
     *
     * @param  array<string, DeliverableEmploymentRuleType>  $rules
     */
    public function syncEmploymentRules(array $rules): void
    {
        $this->employmentRules()->delete();

        $now = now();

        $this->employmentRules()->insert(array_map(
            fn (string $type, DeliverableEmploymentRuleType $rule) => [
                'deliverable_id' => $this->id,
                'employment_type' => $type,
                'rule' => $rule->value,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            array_keys($rules),
            array_values($rules),
        ));
    }

    /**
     * Prompt 4, RF5/RF9: si ESTE destinatario tiene el entregable como
     * obligatorio — fuente real para ComplianceCalculator/ReportBuilder,
     * nunca Deliverable::is_mandatory (que ya no se lee para esto). Lee del
     * pivot ya cargado si `recipients` viene con eager load (evita una
     * consulta nueva por cada docente en un listado); si no, consulta
     * directo — default true como red de seguridad (no debería faltar la
     * fila: se crea siempre junto con el destinatario).
     */
    public function recipientIsMandatory(int $userId): bool
    {
        if ($this->relationLoaded('recipients')) {
            $recipient = $this->recipients->firstWhere('id', $userId);

            return $recipient === null ? true : (bool) $recipient->pivot->is_mandatory;
        }

        $value = DB::table('deliverable_recipients')
            ->where('deliverable_id', $this->id)
            ->where('user_id', $userId)
            ->value('is_mandatory');

        return $value === null ? true : (bool) $value;
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(Evidence::class);
    }

    public function referenceFiles(): HasMany
    {
        return $this->hasMany(DeliverableReferenceFile::class);
    }

    /**
     * Lo que de verdad se muestra/descarga — nunca los desactivados (ver
     * removeReferenceFile(): "quitar" nunca borra la fila ni el archivo
     * físico, solo is_active = false).
     */
    public function activeReferenceFiles(): HasMany
    {
        return $this->referenceFiles()->where('is_active', true);
    }

    public function isCrossCutting(): bool
    {
        return $this->activity_id === null;
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): acota el
     * listado a los entregables que caen bajo algún liderazgo vigente del
     * usuario — mismo criterio que LeadershipScope::canLeadActivityInPeriod(),
     * pero como query scope (para no traer a PHP, filtrar y romper la
     * paginación) y nunca cacheado entre peticiones. Un entregable
     * transversal (activity_id null) nunca combina con
     * "leaderships.activity_id" (NULL = NULL no es cierto en SQL), así que
     * queda excluido del ámbito del líder sin necesidad de una condición
     * aparte.
     */
    public function scopeLedBy($query, User $user)
    {
        return $query->whereExists(function ($sub) use ($user) {
            $sub->selectRaw('1')
                ->from('leaderships')
                ->where('leaderships.user_id', $user->id)
                ->whereColumn('leaderships.academic_period_id', 'deliverables.academic_period_id')
                ->where('leaderships.starts_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('leaderships.ends_at')->orWhere('leaderships.ends_at', '>=', now()))
                ->where(function ($q) {
                    $q->whereColumn('leaderships.activity_id', 'deliverables.activity_id')
                        ->orWhere(function ($q2) {
                            $q2->whereNull('leaderships.activity_id')
                                ->whereExists(function ($sub2) {
                                    $sub2->selectRaw('1')
                                        ->from('teacher_assignments')
                                        ->whereColumn('teacher_assignments.program_unit_id', 'leaderships.program_unit_id')
                                        ->whereColumn('teacher_assignments.academic_period_id', 'deliverables.academic_period_id')
                                        ->whereColumn('teacher_assignments.activity_id', 'deliverables.activity_id');
                                });
                        });
                });
        });
    }

    /**
     * Un docente solo puede guardar borrador, adjuntar archivos, agregar
     * enlaces o enviar una evidencia mientras el periodo académico del
     * entregable está Activo — RF-009 nombra 4 estados (planeación,
     * activo, cerrado, archivado) sin detallar el comportamiento de cada
     * uno salvo "cerrado"; se resolvió que "planeación" (el periodo aún
     * se está configurando: distribución, actividades, líderes) y
     * "archivado" tampoco deben permitir cargar evidencias, igual que
     * "cerrado". Esto es solo sobre acciones de escritura — ver
     * evidencias asignadas sigue funcionando en cualquier estado (RF-045).
     */
    public function acceptsEvidenceSubmissions(): bool
    {
        return $this->academicPeriod->status === AcademicPeriodStatus::Active;
    }

    /**
     * "Cierre" (closes_at) es opcional y, a diferencia de due_at (que solo
     * dispara el estado "Vencido" vía evidences:mark-overdue, sin bloquear
     * nada), es el único corte real de envío — por eso existe como campo
     * aparte. Antes de este método no se leía en ningún punto del flujo de
     * envío: un entregable con fecha de cierre mostrada en pantalla
     * igual aceptaba envíos días después, sin aviso. Ver
     * EvidenceWorkspace::submit(), que además permite reenviar tras una
     * devolución aunque ya haya pasado el cierre — una corrección pedida
     * por el propio líder no debería quedar varada por el plazo que
     * motivó la devolución.
     */
    public function isPastClosingDate(): bool
    {
        return $this->closes_at !== null && now()->gt($this->closes_at);
    }

    /**
     * Días completos entre due_at y el envío — null si no se envió tarde.
     * Puramente informativo (no bloquea nada, a diferencia de
     * isPastClosingDate(), que compara contra closes_at, no due_at).
     */
    public function lateSubmissionDays(?\Illuminate\Support\Carbon $submittedAt): ?int
    {
        if ($submittedAt === null || $submittedAt->lte($this->due_at)) {
            return null;
        }

        return $this->due_at->diffInDays($submittedAt);
    }

    /**
     * Extensiones realmente aceptadas al validar un archivo subido: las
     * configuradas explícitamente, o DEFAULT_ALLOWED_FILE_TYPES si el
     * campo quedó vacío. Nunca hay que leer `allowed_file_types` a secas
     * para decidir la regla `mimes:` — ver EvidenceWorkspace::fileValidationRules().
     */
    public function effectiveAllowedFileTypes(): array
    {
        return ! empty($this->allowed_file_types) ? $this->allowed_file_types : self::DEFAULT_ALLOWED_FILE_TYPES;
    }

    /**
     * "(máx. 1, 10MB c/u, formatos: .pdf)" — único punto de formato para
     * el resumen de restricciones de archivo, para no repetir a mano la
     * concatenación (y su espaciado) en cada vista que lo muestre.
     */
    protected function fileConstraintsLabel(): Attribute
    {
        return Attribute::get(function () {
            $parts = [
                "máx. {$this->max_files}",
                "{$this->max_file_size_mb}MB c/u",
            ];

            if (! empty($this->allowed_file_types)) {
                $extensions = collect($this->allowed_file_types)->map(fn ($extension) => ".{$extension}")->join(', ');
                $parts[] = "formatos: {$extensions}";
            }

            return '('.implode(', ', $parts).')';
        });
    }

    /**
     * Creates a pending Evidence record for every recipient that doesn't
     * already have one. Never removes evidence for a recipient that was
     * later dropped from the list — evidence history is never deleted.
     *
     * Notifica al docente solo cuando la Evidence es realmente nueva
     * (`wasRecentlyCreated`) — un re-guardado del mismo entregable para
     * alguien que ya era destinatario (ej. Coordinación solo cambió la
     * fecha límite) nunca debe volver a avisarle como si fuera nuevo.
     */
    public function ensureEvidencesForRecipients(array $userIds): void
    {
        foreach ($userIds as $userId) {
            $evidence = Evidence::firstOrCreate(
                ['deliverable_id' => $this->id, 'user_id' => $userId],
                ['status' => EvidenceStatus::Pending]
            );

            if ($evidence->wasRecentlyCreated) {
                $evidence->user->notify(new EvidenceAssignedNotification($evidence));
                QueueFlusher::deferFlush();
            }
        }
    }

    /**
     * RF-038: quién puede descargar un archivo de referencia de este
     * entregable. Administrador/Coordinación/Auditor siempre; el docente
     * si es destinatario Y el entregable ya está Publicado — desde el
     * punto 3 de la revisión de perfil Coordinación, un Borrador también
     * guarda sus destinatarios resueltos (para que la selección no se
     * pierda al reabrirlo antes de publicar), así que sin este chequeo de
     * estado un docente ya marcado como destinatario podría descargar el
     * archivo de referencia de un entregable que todavía no es visible
     * para él en ninguna pantalla; el líder si puede revisar al menos una
     * evidencia de este entregable dentro de su ámbito vigente —
     * reutiliza Evidence::isReviewableBy() en vez de inventar un segundo
     * criterio de "ámbito": es el mismo que ya usa el resto del sistema
     * (Evidence::matchingTeacherAssignment() + User::canLeadAssignment()).
     */
    public function isReferenceFileViewableBy(User $user): bool
    {
        if ($user->hasAnyRole([RoleName::Administrator, RoleName::Coordination, RoleName::Auditor])) {
            return true;
        }

        if ($this->status === DeliverableStatus::Published && $this->recipients->contains('id', $user->id)) {
            return true;
        }

        if ($user->hasRole(RoleName::Leader)) {
            return $this->evidences->contains(fn (Evidence $evidence) => $evidence->isReviewableBy($user));
        }

        return false;
    }

    /**
     * Guarda el archivo real en el disco 'local' (privado, el mismo que
     * EvidenceFile — ver config/filesystems.php) con nombre aleatorio
     * (UploadedFile::store()), crea la fila y deja el registro de
     * auditoría — "adjuntar" y "reemplazar" (quitar uno + adjuntar otro)
     * usan este mismo método.
     */
    public function attachReferenceFile(UploadedFile $file, User $actor): DeliverableReferenceFile
    {
        $storedPath = $file->store('deliverables/'.$this->id, config('filesystems.attachments_disk'));

        $referenceFile = $this->referenceFiles()->create([
            'original_name' => $file->getClientOriginalName(),
            'stored_name' => basename($storedPath),
            'disk_path' => $storedPath,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => $actor->id,
        ]);

        AuditLog::record('deliverable_reference_file_attached', $this, [
            'file_name' => $referenceFile->original_name,
            'file_id' => $referenceFile->id,
        ]);

        return $referenceFile;
    }

    /**
     * "Quitar" nunca borra la fila ni el archivo físico — solo
     * is_active = false, mismo principio que el resto del proyecto
     * (catálogos, cuentas de usuario). El archivo real queda en disco por
     * si hiciera falta recuperarlo a mano; deja de listarse y de poder
     * descargarse (DeliverableReferenceFilePolicy exige is_active).
     */
    public function removeReferenceFile(DeliverableReferenceFile $referenceFile, User $actor): void
    {
        $referenceFile->update(['is_active' => false]);

        AuditLog::record('deliverable_reference_file_removed', $this, [
            'file_name' => $referenceFile->original_name,
            'file_id' => $referenceFile->id,
        ]);
    }
}
