<?php

namespace App\Livewire\Evidence;

use App\Enums\EvidenceStatus;
use App\Enums\EvidenceType;
use App\Enums\ExemptionReason;
use App\Enums\ExemptionRequestStatus;
use App\Enums\ReviewDecision;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\DeliverableReferenceFile;
use App\Models\Evidence;
use App\Models\EvidenceFile;
use App\Models\ExemptionRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
class EvidenceWorkspace extends Component
{
    use WithFileUploads;

    public Evidence $evidence;

    /**
     * Mismo patrón que las demás pantallas de detalle: solo recibe
     * estos filtros por la URL (puestos ahí por el enlace "Ver" de
     * MyDeliverables) y los reenvía en "Volver".
     */
    #[Url]
    public ?int $periodFilter = null;

    #[Url(as: 'status')]
    public string $statusFilter = '';

    public function myDeliverablesIndexUrl(): string
    {
        return route('my-deliverables.index', ['periodFilter' => $this->periodFilter ?? '', 'status' => $this->statusFilter]);
    }

    public string $description = '';

    public string $submissionComment = '';

    public array $newFiles = [];

    public string $newLinkUrl = '';

    public string $newLinkLabel = '';

    public string $submissionError = '';

    public string $exemptionJustification = '';

    /**
     * RF19: motivo obligatorio para que Administración/Coordinación
     * reviertan una exención ya aprobada — distinto de
     * $exemptionJustification (el motivo de marcarla, no el de quitarla).
     */
    public string $removeExemptionReason = '';

    /**
     * RF1-RF3: formulario de SOLICITUD del propio docente dueño — nunca
     * marca la evidencia como exenta de inmediato (ver requestExemption()
     * más abajo, que solo crea un ExemptionRequest Pendiente).
     */
    public ?string $requestReason = null;

    public string $requestJustification = '';

    public $requestSupportFile = null;

    public function mount(Evidence $evidence): void
    {
        Gate::authorize('view', $evidence);

        $this->evidence = $evidence;

        $draft = $evidence->currentVersion && $evidence->currentVersion->submitted_at === null
            ? $evidence->currentVersion
            : null;

        $this->description = $draft?->description ?? '';
        $this->submissionComment = $draft?->submission_comment ?? '';
    }

    /**
     * Livewire sube cada archivo a almacenamiento temporal y llena
     * $newFiles apenas el usuario lo selecciona, mucho antes de
     * saveDraft() — sin este hook, un archivo fuera de whitelist queda
     * adjunto en silencio (sin error, sin éxito) hasta que se intenta
     * guardar. Valida de inmediato y descarta el archivo que no pase,
     * para que $newFiles nunca contenga uno inválido "fantasma".
     */
    public function updatedNewFiles(): void
    {
        // 'newFiles' (sin comodín) NO limpia 'newFiles.0' — WithFileUploads
        // ::_uploadErrored() deja el error de una subida fallida (ej. el
        // archivo excede el límite del propio Livewire, antes de que este
        // hook siquiera se dispare) bajo una key indexada, y
        // resetErrorBag() de Livewire hace match por Str::is($patrón,
        // $key): sin '*' en el patrón, exige coincidencia exacta.
        $this->resetErrorBag(['newFiles', 'newFiles.*']);

        if (! $this->evidence->deliverable->acceptsEvidenceSubmissions()) {
            $this->addError('newFiles', $this->periodBlockedMessage());
            $this->newFiles = [];

            return;
        }

        if ($this->blockedByClosingDate()) {
            $this->addError('newFiles', $this->closingDateBlockedMessage());
            $this->newFiles = [];

            return;
        }

        $rules = $this->fileValidationRules();
        $validFiles = [];

        foreach ($this->newFiles as $file) {
            // 'newFiles' => [$file] con la regla 'newFiles.*' (no 'file')
            // para que :attribute en el mensaje resuelva a la traducción
            // que ya existe en lang/es/validation.php, la misma que usa
            // saveDraft() para esta misma validación.
            $validator = Validator::make(['newFiles' => [$file]], ['newFiles.*' => $rules]);

            if ($validator->fails()) {
                $this->addError('newFiles', $validator->errors()->first('newFiles.*'));

                continue;
            }

            $validFiles[] = $file;
        }

        $this->newFiles = $validFiles;
    }

    /**
     * "No es posible cargar evidencias mientras el periodo académico esté
     * en planeación." — con el estado real en vez de un texto genérico,
     * para que también sirva sin cambios cuando el bloqueo es por
     * "cerrado" o "archivado" (ver Deliverable::acceptsEvidenceSubmissions()).
     */
    private function periodBlockedMessage(): string
    {
        $status = $this->evidence->deliverable->academicPeriod->status->label();

        return "No es posible cargar evidencias mientras el periodo académico esté en estado \"{$status}\". Solo se permite mientras el periodo está Activo.";
    }

    /**
     * Ajustes al rediseño visual, punto 9: closes_at es, según su propio
     * docblock en Deliverable::isPastClosingDate(), "el único corte real
     * de envío" — pero antes de este método solo submit() lo comprobaba.
     * updatedNewFiles(), saveDraft() y addLink() dejaban guardar
     * borradores y adjuntar archivos/enlaces indefinidamente pasada la
     * fecha de cierre, para terminar bloqueados solo en el último paso
     * (Enviar evidencia) — mientras tanto, "Tu entrega" se veía como un
     * formulario completamente activo. Ahora los tres escriben la misma
     * regla que ya aplicaba submit(), así que el formulario deja de
     * aceptar contenido nuevo (y la vista deja de mostrarlo como
     * editable) en el mismo momento en que deja de ser posible enviarlo
     * — salvo la excepción ya existente: una corrección pedida por el
     * líder (reenvío tras devolución) sigue permitida pasado el cierre.
     */
    public function blockedByClosingDate(): bool
    {
        $deliverable = $this->evidence->deliverable;

        if (! $deliverable->isPastClosingDate()) {
            return false;
        }

        $isResubmissionAfterReturn = $this->evidence->reviews()->where('decision', ReviewDecision::Returned)->exists();

        return ! $isResubmissionAfterReturn;
    }

    private function closingDateBlockedMessage(): string
    {
        return "El plazo de envío de este entregable cerró el {$this->evidence->deliverable->closes_at->toReadable()}.";
    }

    private function allowedTypes(): array
    {
        return $this->evidence->deliverable->allowed_evidence_types->map->value->all();
    }

    private function fileValidationRules(): array
    {
        $deliverable = $this->evidence->deliverable;

        // Siempre hay una whitelist de extensiones — nunca "cualquier
        // archivo" solo porque Administración/Coordinación dejó el campo
        // sin configurar. Ver Deliverable::effectiveAllowedFileTypes().
        return [
            'file',
            'max:'.($deliverable->max_file_size_mb * 1024),
            'mimes:'.implode(',', $deliverable->effectiveAllowedFileTypes()),
        ];
    }

    public function saveDraft(): bool
    {
        Gate::authorize('update', $this->evidence);

        $this->submissionError = '';

        if (! $this->evidence->status->isEditable()) {
            $this->submissionError = 'Esta evidencia ya fue enviada y no admite ediciones directas.';

            return false;
        }

        if (! $this->evidence->deliverable->acceptsEvidenceSubmissions()) {
            $this->submissionError = $this->periodBlockedMessage();

            return false;
        }

        if ($this->blockedByClosingDate()) {
            $this->submissionError = $this->closingDateBlockedMessage();

            return false;
        }

        $deliverable = $this->evidence->deliverable;
        $allowed = $this->allowedTypes();

        $rules = [];

        if (in_array(EvidenceType::Text->value, $allowed, true)) {
            $rules['description'] = ['nullable', 'string', 'max:10000'];
        }

        // Punto 9 de la revisión de la directora: comentario opcional del
        // docente al enviar, independiente del tipo de evidencia permitido
        // (a diferencia de 'description', que solo aplica si el entregable
        // admite evidencia tipo Texto) — siempre validado y guardado.
        $rules['submissionComment'] = ['nullable', 'string', 'max:2000'];

        if (! empty($this->newFiles)) {
            // draftVersionOrNull(), no currentVersion directamente: tras
            // una reapertura, currentVersion sigue siendo la versión YA
            // aprobada hasta la primera edición real — contar contra ella
            // bloqueaba cualquier archivo nuevo por un límite que en
            // realidad aplica a la versión en edición que startOrGetDraftVersion()
            // crearía más abajo (ver diagnóstico de la revisión de perfil
            // Administrador, punto 4).
            $existingCount = $this->evidence->draftVersionOrNull()?->files()->count() ?? 0;
            if ($existingCount + count($this->newFiles) > $deliverable->max_files) {
                $this->addError('newFiles', "Este entregable admite máximo {$deliverable->max_files} archivo(s).");

                return false;
            }

            $rules['newFiles.*'] = $this->fileValidationRules();
        }

        if (! empty($rules)) {
            $this->validate($rules);
        }

        $version = $this->evidence->startOrGetDraftVersion(auth()->user());

        if (array_key_exists('description', $rules)) {
            $version->update(['description' => $this->description ?: null]);
        }

        $version->update(['submission_comment' => $this->submissionComment ?: null]);

        foreach ($this->newFiles as $file) {
            $storedPath = $file->store('evidence/'.$version->id, config('filesystems.attachments_disk'));

            EvidenceFile::create([
                'evidence_version_id' => $version->id,
                'original_name' => $file->getClientOriginalName(),
                'stored_name' => basename($storedPath),
                'disk_path' => $storedPath,
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
            ]);
        }

        $this->newFiles = [];
        $this->evidence->refresh();

        session()->flash('status', 'Borrador guardado.');

        return true;
    }

    public function addLink(): void
    {
        Gate::authorize('update', $this->evidence);

        if (! $this->evidence->status->isEditable()) {
            return;
        }

        if (! $this->evidence->deliverable->acceptsEvidenceSubmissions()) {
            $this->addError('newLinkUrl', $this->periodBlockedMessage());

            return;
        }

        if ($this->blockedByClosingDate()) {
            $this->addError('newLinkUrl', $this->closingDateBlockedMessage());

            return;
        }

        $this->validate([
            'newLinkUrl' => ['required', 'url', 'max:2048'],
            'newLinkLabel' => ['nullable', 'string', 'max:255'],
        ]);

        $version = $this->evidence->startOrGetDraftVersion(auth()->user());

        $version->links()->create([
            'url' => $this->newLinkUrl,
            'label' => $this->newLinkLabel ?: null,
        ]);

        $this->newLinkUrl = '';
        $this->newLinkLabel = '';
        $this->evidence->refresh();
    }

    /**
     * Punto 4 del cuadro de seguimiento: nunca toca un archivo que no
     * sea del borrador EN EDICIÓN — comprobado contra
     * draftVersionOrNull(), no contra current_version_id a secas. Tras
     * una devolución/reapertura, current_version_id sigue apuntando a
     * la versión YA enviada y revisada hasta la primera edición real
     * (ver Evidence::draftVersionOrNull()); sin este chequeo extra,
     * "Quitar" podía borrar una fila (y, si nadie más comparte su
     * disk_path, el archivo físico) de una versión histórica ya
     * aprobada/devuelta, rompiendo "Historial de versiones" — el bug
     * real detrás de este punto, no el límite de archivos por versión
     * (ese ya contaba correctamente contra el borrador desde antes).
     */
    public function removeFile(EvidenceFile $file): void
    {
        Gate::authorize('update', $this->evidence);

        $draft = $this->evidence->draftVersionOrNull();

        if (! $this->evidence->status->isEditable() || ! $draft || $file->evidence_version_id !== $draft->id) {
            return;
        }

        // Cuadro de seguimiento, punto 18: mismo chequeo que ya exige
        // saveDraft()/addLink() para escribir — quitar un archivo del
        // borrador es una escritura igual, así que un periodo Cerrado o
        // Archivado debe bloquearla también, aunque la evidencia siga
        // "editable" por estado. Antes faltaba aquí, permitiendo borrar
        // la fila (y, si corresponde, el archivo físico) de un periodo
        // ya cerrado.
        if (! $this->evidence->deliverable->acceptsEvidenceSubmissions()) {
            return;
        }

        // Si el archivo ya no está en disco, no hay nada que borrar ahí
        // (ver evidence-workspace.blade.php, caso "Archivo no disponible").
        // Si está, pero otra fila todavía depende de la misma ruta (ver
        // EvidenceFile::isDiskPathReferencedElsewhere()), se borra solo
        // esta fila y se deja el archivo físico intacto.
        if ($file->existsOnDisk() && ! $file->isDiskPathReferencedElsewhere()) {
            $file->disk()->delete($file->disk_path);
        }

        $fileName = $file->original_name;
        $versionId = $file->evidence_version_id;

        $file->delete();

        AuditLog::record('evidence_file_removed', $this->evidence, [
            'version_id' => $versionId,
            'file_name' => $fileName,
        ]);

        $this->evidence->refresh();
    }

    public function removeNewFile(int $index): void
    {
        Gate::authorize('update', $this->evidence);

        if (! $this->evidence->status->isEditable()) {
            return;
        }

        unset($this->newFiles[$index]);
        $this->newFiles = array_values($this->newFiles);
    }

    public function formatFileSize(int $bytes): string
    {
        return EvidenceFile::formatReadableSize($bytes);
    }

    /**
     * Mismo bug que removeFile() (punto 4): buscaba el enlace en
     * currentVersion directamente, que tras una devolución/reapertura
     * sigue siendo la versión YA enviada y revisada hasta la primera
     * edición real. Sin este chequeo contra draftVersionOrNull(), se
     * podía borrar un enlace de una versión histórica ya aprobada o
     * devuelta, rompiendo "Historial de versiones".
     */
    public function removeLink(int $linkId): void
    {
        Gate::authorize('update', $this->evidence);

        $draft = $this->evidence->draftVersionOrNull();
        $link = $draft?->links()->find($linkId);

        if (! $link || ! $this->evidence->status->isEditable()) {
            return;
        }

        // Cuadro de seguimiento, punto 18: mismo chequeo que removeFile()
        // — quitar un enlace es una escritura igual que quitar un
        // archivo, así que un periodo Cerrado o Archivado debe
        // bloquearla también.
        if (! $this->evidence->deliverable->acceptsEvidenceSubmissions()) {
            return;
        }

        $link->delete();
        $this->evidence->refresh();
    }

    public function submit(): void
    {
        $this->submissionError = '';

        // saveDraft() ya revalida el cierre (blockedByClosingDate()) antes
        // de tocar nada — repetir aquí la misma condición sería código
        // muerto, nunca alcanzable: si saveDraft() no bloqueó, la
        // condición ya es falsa.
        if (! $this->saveDraft()) {
            return;
        }

        $version = $this->evidence->currentVersion;
        $allowed = $this->allowedTypes();

        $hasFile = $version->files()->exists();
        $hasText = filled($version->description);
        $hasLink = $version->links()->exists();

        $satisfiesFile = in_array(EvidenceType::File->value, $allowed, true);
        $satisfiesText = in_array(EvidenceType::Text->value, $allowed, true);
        $satisfiesLink = in_array(EvidenceType::Link->value, $allowed, true);

        $meetsMinimum = ($satisfiesFile && $hasFile) || ($satisfiesText && $hasText) || ($satisfiesLink && $hasLink);

        if (! $meetsMinimum) {
            $this->submissionError = 'Debes adjuntar al menos una evidencia (archivo, texto o enlace, según lo permitido) antes de enviar.';

            return;
        }

        $this->evidence->submitCurrentVersion();
        $this->evidence->refresh();

        session()->flash('status', 'Evidencia enviada correctamente.');
    }

    /**
     * Prompt 3 (la exención debe ser validada), RF20: exclusivo de
     * Administración/Coordinación marcando la evidencia de OTRO docente —
     * EvidencePolicy::markExempt() ya no permite que el propio dueño se
     * marque exento de un clic (ver requestExemption() más abajo, su
     * reemplazo).
     */
    public function markExempt(): void
    {
        Gate::authorize('markExempt', $this->evidence);

        $this->validate([
            'exemptionJustification' => ['required', 'string', 'max:2000'],
        ], [
            'exemptionJustification.required' => 'Explica por qué el docente no puede realizar esta entrega.',
        ]);

        // Una decisión directa de Administración/Coordinación resuelve
        // cualquier solicitud que hubiera quedado pendiente sobre esta
        // misma evidencia — si no, quedaría "Pendiente" para siempre, sin
        // que nadie vuelva a decidirla (ver ExemptionRequestIndex).
        ExemptionRequest::pendingFor($this->evidence)?->withdraw();

        $this->evidence->markExempt($this->exemptionJustification);
        $this->exemptionJustification = '';
        $this->evidence->refresh();

        session()->flash('status', 'Evidencia marcada como exenta.');
    }

    /**
     * RF19: exclusivo de Administración/Coordinación; motivo obligatorio.
     */
    public function removeExemption(): void
    {
        Gate::authorize('removeExemption', $this->evidence);

        $this->validate([
            'removeExemptionReason' => ['required', 'string', 'max:2000'],
        ], [
            'removeExemptionReason.required' => 'Explica por qué se revierte esta exención.',
        ]);

        $this->evidence->removeExemption($this->removeExemptionReason);
        $this->removeExemptionReason = '';
        $this->evidence->refresh();

        session()->flash('status', 'Exención retirada.');
    }

    /**
     * RF1-RF3: el docente dueño pide la exención — nunca queda Exenta de
     * inmediato, solo crea una solicitud Pendiente que decide quien
     * corresponda (ver App\Services\Exemptions\ExemptionDeciderResolver y
     * Livewire\Reviews\ExemptionRequestIndex). El soporte es obligatorio
     * solo para maestría/doctorado (RF3, ver
     * ExemptionReason::requiresSupport()).
     */
    public function requestExemption(): void
    {
        Gate::authorize('requestExemption', $this->evidence);

        $reason = ExemptionReason::tryFrom($this->requestReason ?? '');

        $this->validate([
            'requestReason' => ['required', Rule::enum(ExemptionReason::class)],
            'requestJustification' => ['required', 'string', 'max:2000'],
            'requestSupportFile' => [
                $reason?->requiresSupport() ? 'required' : 'nullable',
                'file',
                'max:'.(DeliverableReferenceFile::MAX_FILE_SIZE_MB * 1024),
                'mimes:'.implode(',', DeliverableReferenceFile::ALLOWED_TYPES),
            ],
        ], [
            'requestReason.required' => 'Selecciona un motivo.',
            'requestJustification.required' => 'Explica por qué no puedes realizar esta entrega.',
            'requestSupportFile.required' => 'El soporte es obligatorio para este motivo.',
        ]);

        $attributes = [
            'evidence_id' => $this->evidence->id,
            'reason' => $reason,
            'justification' => $this->requestJustification,
            'status' => ExemptionRequestStatus::Pending,
        ];

        if ($this->requestSupportFile) {
            $storedPath = $this->requestSupportFile->store('exemption-requests/'.$this->evidence->id, config('filesystems.attachments_disk'));

            $attributes['support_original_name'] = $this->requestSupportFile->getClientOriginalName();
            $attributes['support_stored_name'] = basename($storedPath);
            $attributes['support_disk_path'] = $storedPath;
            $attributes['support_mime_type'] = $this->requestSupportFile->getMimeType();
            $attributes['support_size_bytes'] = $this->requestSupportFile->getSize();
        }

        // RF5/doble clic: Gate::authorize() de arriba ya comprobó que no
        // había otra Pendiente, pero esa lectura y este insert no son
        // atómicos entre sí — dos envíos casi simultáneos (doble clic, o
        // dos pestañas) podían pasar ambos el chequeo y toparse recién
        // aquí con el índice único parcial de la migración. Se captura esa
        // única causa posible de UniqueConstraintViolationException (nunca
        // otra) y se convierte en el mismo error de formulario que ya
        // vería un segundo intento algo más lento.
        try {
            $request = ExemptionRequest::create($attributes);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            $this->addError('requestJustification', 'Ya existe una solicitud pendiente para esta evidencia.');

            return;
        }

        AuditLog::record('exemption_requested', $request, [
            'evidence_id' => $this->evidence->id,
            'reason' => $reason->value,
        ]);

        $this->requestReason = null;
        $this->requestJustification = '';
        $this->requestSupportFile = null;
        $this->evidence->refresh();

        session()->flash('status', 'Solicitud de exención enviada. Mientras se aprueba, sigues obligado a entregar.');
    }

    /**
     * RF6: el docente puede retirar su propia solicitud mientras siga
     * Pendiente.
     */
    public function withdrawExemptionRequest(): void
    {
        Gate::authorize('withdrawExemptionRequest', $this->evidence);

        ExemptionRequest::pendingFor($this->evidence)?->withdraw();

        session()->flash('status', 'Solicitud de exención retirada.');
    }

    /**
     * Para decidir, en la vista, si se muestra el aviso de "no puedes
     * eximirte en este estado" en vez de no mostrar nada — chequea solo el
     * ROL (quién podría eximir en general), nunca el estado, que es lo
     * que EvidencePolicy::markExempt() decide de verdad. Esto es
     * puramente de presentación: sin él, alguien con el rol correcto pero
     * en un estado bloqueado (Enviada/Aprobada) no vería ninguna pista de
     * por qué la sección de exención no aparece.
     */
    public function canManageExemptionByRole(): bool
    {
        return auth()->id() === $this->evidence->user_id
            || auth()->user()->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
    }

    /**
     * RF4/RF18: la solicitud Pendiente de esta evidencia (si hay una) y la
     * última ya decidida/retirada (para mostrar la observación de un
     * rechazo previo, RF18) — como mucho una está Pendiente a la vez
     * (RF5), así que no hace falta traer más de una de cada.
     */
    public function pendingExemptionRequest(): ?ExemptionRequest
    {
        return ExemptionRequest::pendingFor($this->evidence);
    }

    public function latestResolvedExemptionRequest(): ?ExemptionRequest
    {
        return ExemptionRequest::where('evidence_id', $this->evidence->id)
            ->where('status', '!=', ExemptionRequestStatus::Pending)
            ->latest('id')
            ->first();
    }

    /**
     * Mensaje de la franja de estado del rediseño visual — envuelve
     * EvidenceStatus::teacherStatusMessage() (el caso base por estado) con
     * el contexto real que sí importa para no prometer algo que la
     * pantalla no permite: periodo no activo (cubre Pendiente/Borrador/
     * Devuelta/Vencida por igual, ver acceptsEvidenceSubmissions()),
     * Vencida (regla nueva de la directora: due_at solo identifica el
     * atraso, el bloqueo real lo decide closes_at — ver las 3 variantes
     * abajo), y Pendiente/Borrador con la fecha límite ya pasada (nunca
     * "antes de la fecha límite" cuando ya pasó). Devuelta no entra en ese
     * último caso a propósito: reenviar tras devolución sí se permite
     * pasado el cierre (ver submit()), así que su mensaje por defecto
     * sigue siendo correcto incluso pasado closes_at.
     */
    public function statusMessage(): string
    {
        $status = $this->evidence->status;
        $deliverable = $this->evidence->deliverable;

        if ($status->isEditable() && ! $deliverable->acceptsEvidenceSubmissions()) {
            return "No puedes enviarla mientras el periodo esté en estado \"{$deliverable->academicPeriod->status->label()}\".";
        }

        if ($status === EvidenceStatus::Expired) {
            if ($this->blockedByClosingDate()) {
                return $this->closingDateBlockedMessage();
            }

            if ($deliverable->closes_at !== null) {
                return "El plazo venció el {$deliverable->due_at->toReadable()}; aún puedes enviarla hasta el cierre ({$deliverable->closes_at->toReadable()}).";
            }

            return 'El plazo venció; puedes enviarla y se registrará como entrega tardía.';
        }

        if ($status->isEditable() && $this->blockedByClosingDate()) {
            return $this->closingDateBlockedMessage();
        }

        return $status->teacherStatusMessage();
    }

    public function render()
    {
        $this->evidence->load([
            'deliverable.academicPeriod',
            'deliverable.activity.component',
            'deliverable.crossCuttingCommitment',
            'deliverable.recipients',
            'currentVersion.files',
            'currentVersion.links',
            'versions.files',
            'versions.links',
            'reviews.reviewer',
            'reviews.observations',
            'reviews.version',
        ]);

        return view('livewire.evidence.evidence-workspace', [
            'allowed' => $this->allowedTypes(),
            'canManageExemptionByRole' => $this->canManageExemptionByRole(),
            'referenceFiles' => $this->evidence->deliverable->activeReferenceFiles()->get(),
            'pendingExemptionRequest' => $this->pendingExemptionRequest(),
            'latestResolvedExemptionRequest' => $this->latestResolvedExemptionRequest(),
            'exemptionReasons' => ExemptionReason::cases(),
        ])->title($this->evidence->deliverable->name);
    }
}
