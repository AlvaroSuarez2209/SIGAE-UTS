<?php

namespace App\Livewire\Deliverables;

use App\Enums\DeliverableEmploymentRuleType;
use App\Enums\DeliverableStatus;
use App\Enums\EmploymentType;
use App\Enums\EvidenceType;
use App\Enums\PeriodicityType;
use App\Enums\RoleName;
use App\Livewire\Concerns\HasReferenceFileUploads;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\Component as ActivityComponent;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\DeliverableReferenceFile;
use App\Models\DeliverableTemplate;
use App\Models\Subcomponent;
use App\Models\User;
use App\Rules\HttpUrl;
use App\Services\Deliverables\RecipientResolver;
use App\Services\LeadershipScope;
use App\Services\Reviews\ReviewerDistributor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
class DeliverableForm extends Component
{
    use HasReferenceFileUploads, WithFileUploads;

    public ?Deliverable $deliverable = null;

    /**
     * Bug "el filtro de periodo se pierde al pulsar Volver" (mismo
     * patrón que ReviewShow, commit 3be7623): esta pantalla nunca decide
     * su valor, solo lo recibe por la URL (puesto ahí por el enlace
     * "Nuevo entregable"/"Editar" de DeliverableIndex) y lo reenvía tal
     * cual en "Volver"/"Cancelar" y en los redirects de
     * saveAsDraft()/save().
     */
    #[Url]
    public ?int $periodFilter = null;

    public function deliverablesIndexUrl(): string
    {
        return route('deliverables.index', ['periodFilter' => $this->periodFilter ?? '']);
    }

    public string $scope_type = 'activity';

    public ?int $academic_period_id = null;

    public ?int $activity_id = null;

    /**
     * Ajustes 15-dic, prompt 5: filtros puramente de interfaz para acotar
     * qué actividad elegir en el paso 2 — nunca se guardan, activity_id
     * sigue siendo el único campo real (mismo patrón que
     * LeadershipForm::$component_id/$subcomponent_id).
     */
    public ?int $component_id = null;

    public ?int $subcomponent_id = null;

    public ?int $cross_cutting_commitment_id = null;

    public ?int $template_id = null;

    public string $name = '';

    public string $description = '';

    public string $instructions = '';

    public string $completion_criteria = '';

    /**
     * Punto 5 (renombrado en la corrección del punto B: "formato
     * institucional" -> "referencia"): enlace de referencia — se copia
     * desde la plantilla al elegirla (ver updatedTemplateId()) y se
     * limpia al volver a "sin plantilla", igual que los demás campos
     * copiados.
     */
    public string $reference_url = '';

    /**
     * Prompt 4 (quién entrega), RF3: reemplaza el único `is_mandatory` —
     * matriz por vinculación (EmploymentType::value => 'mandatory'/
     * 'optional'/'not_applicable'), igual para las 6 vinculaciones
     * siempre presentes (ver defaultEmploymentRules()). Vive en el paso 5
     * (Destinatarios), no en el 4: RF3 es "sobre la base [de
     * destinatarios], definir por vinculación", no una propiedad suelta
     * de la evidencia.
     *
     * @var array<string, string>
     */
    public array $employmentRules = [];

    /**
     * Prompt 5 (revisores asignados y reparto), RF9: nunca se muestra en
     * este asistente (no es un paso del wizard) — solo guarda la
     * propuesta de la plantilla elegida (ver updatedTemplateId()) para
     * aplicarla UNA SOLA VEZ, al crear, en save(). Editar un entregable
     * ya existente nunca toca sus revisores desde aquí: eso vive
     * exclusivamente en App\Livewire\Deliverables\DeliverableReviewers.
     *
     * @var array<int>
     */
    public array $reviewerUserIds = [];

    public ?string $reviewerSharingMode = null;

    /**
     * Segunda revisión de la directora, punto 5 (fase B): "Entrega del
     * intersemestral" — solo los docentes de 11 meses (Planta, TC 11M,
     * MT 11M) pueden recibirla (ver candidateTeachers() y
     * User::isEligibleRecipientOf()).
     */
    public bool $is_intersemester = false;

    public string $periodicity_type = '';

    public string $opens_at = '';

    public string $due_at = '';

    public string $closes_at = '';

    public array $allowed_evidence_types = [];

    public array $allowed_file_types = [];

    public int $max_files = 1;

    public int $max_file_size_mb = 10;

    public ?int $weight_percentage = null;

    /**
     * Prompt 4 (quién entrega), RF2: 'activity_hours' (a, solo para
     * scope_type 'activity' — docentes con horas en la actividad),
     * 'all_active' (b, todos los docentes activos, cualquier scope_type) o
     * 'specific' (c). Antes solo existían 'all'/'specific'; ver la
     * migración de datos 2026_12_17_000005.
     */
    public string $recipient_mode = 'activity_hours';

    public array $recipient_ids = [];

    public bool $periodLocked = false;

    /**
     * RF-038: archivo(s) de referencia nuevos, pendientes de subir al
     * confirmar (save()/saveAsDraft()) — el Deliverable puede no existir
     * todavía en los primeros pasos del asistente, así que no se pueden
     * guardar antes de eso (ver attachReferenceFile(), que exige un
     * $this->deliverable ya persistido). Los ya existentes (edición) no
     * viven en una propiedad aparte: render() los lee frescos de
     * $this->deliverable->activeReferenceFiles cada vez. La propiedad
     * $newReferenceFiles y su validación viven en
     * HasReferenceFileUploads, compartido con TemplateForm (punto C).
     *
     * Punto C de las correcciones post-prueba: ids de los archivos de
     * referencia de la plantilla elegida, "heredados" al entregable que
     * se está creando — se muestran en la lista junto a los ya
     * guardados y los recién subidos, marcados como heredados, con
     * opción de quitarlos (removeInheritedReferenceFile()) antes de
     * guardar. Solo se duplican de verdad (ver
     * copyReferenceFileFromTemplate()) los que sigan aquí al guardar —
     * si el usuario quita uno heredado, no se copia. Se reemplazan por
     * completo (nunca se combinan) cada vez que cambia la plantilla
     * elegida; lo que el usuario ya subió a mano en $newReferenceFiles
     * nunca se toca. Se llama *Ids (no inheritedReferenceFiles a
     * secas) para no chocar con la clave de datos de vista del mismo
     * nombre en render() — esa sí trae los modelos completos.
     */
    public array $inheritedReferenceFileIds = [];

    /**
     * Ajustes 15-dic, prompt 5: distingue "Nombre" autocompletado desde la
     * actividad elegida (ver updatedActivityId()) de uno que el usuario ya
     * tocó a mano — una vez en true, cambiar de actividad nunca vuelve a
     * sobrescribirlo. Se reinicia a false al volver a "sin plantilla" (ver
     * updatedTemplateId()) y se fuerza a true al editar un entregable ya
     * guardado (ver mount()), para que su nombre real nunca se pierda.
     *
     * Decisión de precedencia plantilla-vs-actividad: elegir una plantilla
     * fija el nombre a $template->name y SIEMPRE marca este flag en true
     * (igual que si el usuario lo hubiera escrito a mano) — una plantilla
     * es una elección deliberada de contenido, así que su nombre nunca
     * debe perderse si después se cambia de actividad. "Sin plantilla" es
     * la única acción que reactiva el autocompletado desde la actividad.
     */
    public bool $nameManuallyEdited = false;

    /**
     * Prioridad 5: wizard de 6 pasos sobre el mismo componente/formulario
     * de siempre — el estado del borrador vive únicamente aquí, en las
     * propiedades públicas del componente, nunca en BD (ver diagnóstico:
     * un Deliverable incomplete violaría su propio CHECK de "un solo
     * ámbito" y dispararía sync()/ensureEvidencesForRecipients() con datos
     * a medias). Avanzar de paso no persiste nada; solo save() lo hace.
     */
    public const TOTAL_STEPS = 6;

    public int $step = 1;

    public int $maxStepReached = 1;

    public function mount(?Deliverable $deliverable = null): void
    {
        $this->deliverable = $deliverable?->exists ? $deliverable : null;

        Gate::authorize($this->deliverable ? 'update' : 'create', $this->deliverable ?? Deliverable::class);

        if ($this->deliverable) {
            $this->scope_type = $this->deliverable->isCrossCutting() ? 'cross_cutting' : 'activity';
            $this->academic_period_id = $this->deliverable->academic_period_id;
            $this->activity_id = $this->deliverable->activity_id;

            if ($this->activity_id) {
                $activity = Activity::find($this->activity_id);
                $this->component_id = $activity?->component_id;
                $this->subcomponent_id = $activity?->subcomponent_id;
            }

            $this->cross_cutting_commitment_id = $this->deliverable->cross_cutting_commitment_id;
            $this->name = $this->deliverable->name;
            // El nombre ya guardado nunca debe perderse por el
            // autocompletado si, al editar, se cambia de actividad.
            $this->nameManuallyEdited = true;
            $this->description = (string) $this->deliverable->description;
            $this->instructions = (string) $this->deliverable->instructions;
            $this->completion_criteria = (string) $this->deliverable->completion_criteria;
            $this->reference_url = (string) $this->deliverable->reference_url;
            $this->employmentRules = $this->loadEmploymentRules($this->deliverable);
            $this->is_intersemester = $this->deliverable->is_intersemester;
            $this->periodicity_type = $this->deliverable->periodicity_type->value;
            $this->opens_at = $this->deliverable->opens_at->format('Y-m-d\TH:i');
            $this->due_at = $this->deliverable->due_at->format('Y-m-d\TH:i');
            $this->closes_at = $this->deliverable->closes_at?->format('Y-m-d\TH:i') ?? '';
            $this->allowed_evidence_types = $this->deliverable->allowed_evidence_types->map->value->all();
            $this->allowed_file_types = $this->deliverable->allowed_file_types ?? [];
            $this->max_files = $this->deliverable->max_files;
            $this->max_file_size_mb = $this->deliverable->max_file_size_mb;
            $this->weight_percentage = $this->deliverable->weight_percentage;
            $this->recipient_ids = $this->deliverable->recipients()->pluck('users.id')->all();
            // Prompt 4 (quién entrega): el recipient_mode persistido ya es
            // directamente uno de los 3 valores reales ('activity_hours',
            // 'all_active', 'specific') desde la migración de datos
            // 2026_12_17_000005 — a diferencia del punto 11 de la revisión
            // de la directora (ver historial), ya no hace falta traducir
            // nada aquí.
            $this->recipient_mode = $this->deliverable->recipient_mode;
            $this->periodLocked = in_array($this->deliverable->academicPeriod->status->value, ['closed', 'archived']);
            // Edición: los datos ya existen y son válidos (o el formulario
            // está bloqueado por completo si el periodo cerró), así que no
            // tiene sentido forzar una progresión lineal paso a paso.
            $this->maxStepReached = self::TOTAL_STEPS;
        } else {
            $this->periodicity_type = PeriodicityType::Single->value;
            $this->employmentRules = $this->defaultEmploymentRules();
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadEmploymentRules(Deliverable|DeliverableTemplate $source): array
    {
        return collect(EmploymentType::cases())
            ->mapWithKeys(fn (EmploymentType $c) => [$c->value => $source->ruleFor($c)->value])
            ->all();
    }

    /**
     * BUG (revisión de la directora, punto 10): volver a "sin plantilla"
     * hacía return aquí sin limpiar nada, dejando pegados los 11 campos que
     * el bloque de abajo copia — reproducible con plantilla → avanzar →
     * volver → "sin plantilla" → avanzar. Se restablecen a los mismos
     * valores que tendrían si el componente montara sin plantilla desde el
     * principio (ver mount(), rama sin $deliverable).
     */
    public function updatedTemplateId(): void
    {
        if (! $this->template_id) {
            // Ajustes 15-dic, prompt 5: "sin plantilla" reactiva el
            // autocompletado del nombre desde la actividad ya elegida (si
            // hay una) — el que traía la plantilla ya no aplica.
            $this->nameManuallyEdited = false;
            $this->name = $this->activity_id ? (Activity::find($this->activity_id)?->name ?? '') : '';
            $this->description = '';
            $this->instructions = '';
            $this->completion_criteria = '';
            $this->reference_url = '';
            $this->inheritedReferenceFileIds = [];
            $this->employmentRules = $this->defaultEmploymentRules();
            $this->is_intersemester = false;
            $this->periodicity_type = PeriodicityType::Single->value;
            $this->allowed_evidence_types = [];
            $this->allowed_file_types = [];
            $this->max_files = 1;
            $this->max_file_size_mb = 10;
            $this->weight_percentage = null;
            $this->reviewerUserIds = [];
            $this->reviewerSharingMode = null;

            return;
        }

        $template = DeliverableTemplate::find($this->template_id);

        if (! $template) {
            return;
        }

        $this->name = $template->name;
        // Ver docblock de $nameManuallyEdited: una plantilla fija el
        // nombre de forma deliberada, así que un cambio de actividad
        // después nunca debe sobrescribirlo.
        $this->nameManuallyEdited = true;
        $this->description = (string) $template->description;
        $this->instructions = (string) $template->instructions;
        $this->completion_criteria = (string) $template->completion_criteria;
        $this->reference_url = (string) $template->reference_url;
        // Cambiar de una plantilla a otra reemplaza por completo lo
        // heredado de la anterior — nunca se combinan.
        $this->inheritedReferenceFileIds = $template->activeReferenceFiles()->pluck('id')->all();
        $this->employmentRules = $this->loadEmploymentRules($template);
        $this->is_intersemester = $template->is_intersemester;
        $this->periodicity_type = $template->periodicity_type->value;
        $this->allowed_evidence_types = $template->allowed_evidence_types;
        $this->allowed_file_types = $template->allowed_file_types ?? [];
        $this->max_files = $template->max_files;
        $this->max_file_size_mb = $template->max_file_size_mb;
        $this->weight_percentage = $template->weight_percentage;
        $this->reviewerUserIds = $template->reviewers()->pluck('users.id')->all();
        $this->reviewerSharingMode = $template->reviewer_sharing_mode;
    }

    public function removeInheritedReferenceFile(int $templateFileId): void
    {
        $this->inheritedReferenceFileIds = array_values(array_diff($this->inheritedReferenceFileIds, [$templateFileId]));
    }

    public function updatedScopeType(): void
    {
        $this->activity_id = null;
        $this->component_id = null;
        $this->subcomponent_id = null;
        $this->cross_cutting_commitment_id = null;
        $this->recipient_ids = [];
        $this->resetErrorBag('recipient_ids');

        // RF2: 'activity_hours' no existe para un compromiso transversal
        // (no hay "horas en la actividad" que resolver) — mismo criterio
        // que candidateTeachers().
        if ($this->scope_type === 'cross_cutting' && $this->recipient_mode === 'activity_hours') {
            $this->recipient_mode = 'all_active';
        }
    }

    /**
     * Ajustes 15-dic, prompt 5: cascada Componente > Subcomponente >
     * Actividad — mismo patrón que LeadershipForm::updatedComponentId().
     * Limpia también el nombre autocompletado (nunca uno ya editado a
     * mano) porque la actividad que lo originó deja de estar elegida.
     */
    public function updatedComponentId(): void
    {
        $this->subcomponent_id = null;
        $this->activity_id = null;

        if (! $this->nameManuallyEdited) {
            $this->name = '';
        }
    }

    public function updatedSubcomponentId(): void
    {
        $this->activity_id = null;

        if (! $this->nameManuallyEdited) {
            $this->name = '';
        }
    }

    /**
     * Cuadro de seguimiento, punto 10: "que el docente seleccionado no se
     * pierda al cambiar el periodo o la actividad en el formulario".
     * Antes, cambiar de actividad vaciaba recipient_ids por completo,
     * incluso si el docente ya seleccionado seguía siendo un candidato
     * válido en la nueva actividad (ej. un docente asignado a dos
     * actividades del mismo periodo). Ahora solo se quitan los ids que
     * de verdad dejan de ser candidatos (ver pruneRecipientIdsToCandidates()).
     */
    public function updatedActivityId(): void
    {
        $this->recipient_ids = $this->pruneRecipientIdsToCandidates();
        $this->resetErrorBag('recipient_ids');

        // Bug real (prompt 4, RF8): si ya hay una plantilla elegida, su
        // matriz (cargada en updatedTemplateId()) es el valor inicial —
        // igual que reference_url o $nameManuallyEdited, nunca la pisa un
        // cambio posterior de actividad. Sin plantilla, sigue viniendo de
        // la actividad (ver defaultEmploymentRules()).
        if (! $this->template_id) {
            $this->employmentRules = $this->defaultEmploymentRules();
        }

        // Ajustes 15-dic, prompt 5: autocompleta "Nombre" con el de la
        // actividad elegida — nunca si el usuario ya lo editó a mano, o si
        // una plantilla ya lo fijó (ver $nameManuallyEdited).
        if (! $this->nameManuallyEdited) {
            $this->name = $this->activity_id ? (Activity::find($this->activity_id)?->name ?? '') : '';
        }
    }

    /**
     * Cualquier edición real del campo (el usuario escribiendo) marca el
     * nombre como "ya no autocompletable" — ver $nameManuallyEdited. Este
     * hook nunca se dispara por las asignaciones internas de arriba (solo
     * por el valor que de verdad llega en la petición desde el campo de
     * texto), así que no hay riesgo de marcarlo por error al autocompletar.
     */
    public function updatedName(): void
    {
        $this->nameManuallyEdited = true;
    }

    /**
     * Punto 4 de la revisión de la directora (ampliado en el prompt 4 a una
     * matriz por vinculación): el valor inicial se toma de la actividad
     * elegida (se puede editar después, por vinculación, en el paso 5) —
     * nunca al revés, ComplianceCalculator sigue sin leer Activity::
     * is_mandatory (ver test de regresión en ComplianceCalculatorTest). Las
     * 6 vinculaciones parten del mismo valor sugerido; RF3 es justo lo que
     * permite diferenciarlas después.
     *
     * @return array<string, string>
     */
    private function defaultEmploymentRules(): array
    {
        $isMandatory = $this->scope_type === 'activity' && $this->activity_id
            ? (Activity::find($this->activity_id)?->is_mandatory ?? true)
            : true;

        $rule = $isMandatory ? DeliverableEmploymentRuleType::Mandatory->value : DeliverableEmploymentRuleType::Optional->value;

        return collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $c) => [$c->value => $rule])->all();
    }

    /**
     * Mismo bug del diagnóstico anterior (ver updatedActivityId()), visto
     * al revés: cambiar de PERIODO nunca tocaba recipient_ids, dejando
     * ids de docentes que ya no son candidatos (sin TeacherAssignment en
     * el periodo nuevo) seleccionados de forma invisible — su checkbox ya
     * no aparece en la lista, que se filtra por candidateTeachers(), así
     * que si el usuario no volvía al paso 5 a notarlo, save()/saveAsDraft()
     * los guardaba igual como destinatarios inválidos para ese ámbito.
     */
    public function updatedAcademicPeriodId(): void
    {
        $this->recipient_ids = $this->pruneRecipientIdsToCandidates();
        $this->resetErrorBag('recipient_ids');
    }

    /**
     * Mismo motivo que updatedActivityId()/updatedAcademicPeriodId(): a
     * diferencia de is_mandatory (que nunca afecta quién es candidato),
     * is_intersemester y las fechas opens_at/due_at sí pueden sacar a un
     * docente 4M de la lista de candidatos (ver candidateTeachers()) — si
     * ya estaba marcado en recipient_ids antes de este cambio, hay que
     * quitarlo para no guardarlo como destinatario inválido.
     */
    public function updatedIsIntersemester(): void
    {
        $this->recipient_ids = $this->pruneRecipientIdsToCandidates();
        $this->resetErrorBag('recipient_ids');
    }

    public function updatedOpensAt(): void
    {
        $this->recipient_ids = $this->pruneRecipientIdsToCandidates();
        $this->resetErrorBag('recipient_ids');
    }

    public function updatedDueAt(): void
    {
        $this->recipient_ids = $this->pruneRecipientIdsToCandidates();
        $this->resetErrorBag('recipient_ids');
    }

    /**
     * Quita de recipient_ids solo los que de verdad dejaron de ser
     * candidatos para el ámbito (actividad + periodo, o transversal)
     * actual — nunca un vaciado completo, para no perder una selección
     * que sigue siendo válida tras el cambio.
     */
    private function pruneRecipientIdsToCandidates(): array
    {
        $candidateIds = $this->candidateTeachers()->pluck('id')->all();

        return array_values(array_intersect($this->recipient_ids, $candidateIds));
    }

    /**
     * El aviso rojo de "no se puede publicar sin destinatarios" (punto 1
     * de la revisión de la directora) solo debe aparecer tras un intento
     * de publicar fallido — si el usuario cambia de modo antes de
     * reintentar, no debe quedar un error viejo compitiendo con el aviso
     * amarillo informativo de "todavía no hay nadie en este ámbito".
     */
    public function updatedRecipientMode(): void
    {
        $this->resetErrorBag('recipient_ids');
    }

    protected function referenceFileOwner(): Deliverable|DeliverableTemplate|null
    {
        return $this->deliverable;
    }

    /**
     * Cada archivo heredado todavía en la lista ocupa un cupo del tope
     * (DeliverableReferenceFile::MAX_FILES) aunque no sea una fila real
     * todavía — se copiará al guardar si sigue presente.
     */
    protected function reservedReferenceFileSlots(): int
    {
        return count($this->inheritedReferenceFileIds);
    }

    /**
     * Sobre un archivo YA guardado (edición) — a diferencia de los
     * pendientes de arriba, esto actúa de inmediato (is_active = false +
     * auditoría), no espera a save()/saveAsDraft(). Ajuste de permisos
     * (líder en Entregables/Plantillas, punto 3): $referenceFile llega
     * resuelto directo desde el id que mande la petición (wire:click), que
     * el cliente puede manipular — nunca basta con que mount() ya haya
     * autorizado 'update' una vez sobre $this->deliverable, hay que
     * exigirlo de nuevo aquí Y comprobar que el archivo de verdad es de
     * este entregable (si no, 403, aunque el usuario sí pueda editar OTRO
     * entregable suyo).
     */
    public function removeReferenceFile(DeliverableReferenceFile $referenceFile): void
    {
        Gate::authorize('update', $this->deliverable);
        abort_if($referenceFile->deliverable_id !== $this->deliverable->id, 403);

        $this->deliverable->removeReferenceFile($referenceFile, auth()->user());
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): mismo criterio
     * que DeliverableIndex::isLeaderOnly() — Coordinación/Administrador
     * nunca se restringen, incluso si también tienen el rol Líder.
     */
    private function isLeaderOnly(): bool
    {
        $user = auth()->user();

        return $user->hasRole(RoleName::Leader) && ! $user->hasAnyRole([RoleName::Administrator, RoleName::Coordination]);
    }

    /**
     * Prompt 4 (quién entrega), RF2: la base de destinatarios depende del
     * modo elegido, no solo del scope_type — 'activity_hours' (a, exige
     * actividad+periodo elegidos) sigue siendo exclusiva de un entregable
     * de actividad; 'all_active'/'specific' (b/c) usan la misma base
     * (todos los docentes activos) para cualquiera de los dos scope_type,
     * a diferencia de antes (donde un entregable de actividad SOLO podía
     * resolver por horas). Fase B: la elegibilidad por fecha (4M/Cátedra,
     * intersemestral) sigue aplicando sobre cualquier base.
     */
    private function candidateTeachers(): Collection
    {
        if ($this->recipient_mode === 'activity_hours' && $this->scope_type === 'activity') {
            if (! $this->activity_id || ! $this->academic_period_id) {
                return collect();
            }

            $teachers = User::whereHas('teacherAssignments', fn ($q) => $q
                ->where('activity_id', $this->activity_id)
                ->where('academic_period_id', $this->academic_period_id)
            )->orderByAccentInsensitive('name')->get();
        } else {
            $teachers = RecipientResolver::allActiveTeachers();
        }

        return RecipientResolver::eligibleByDate($teachers, $this->is_intersemester, $this->opens_at ?: null, $this->due_at ?: null);
    }

    /**
     * @return array<string, DeliverableEmploymentRuleType>
     */
    private function ruleMap(): array
    {
        return collect(EmploymentType::cases())->mapWithKeys(
            fn (EmploymentType $c) => [$c->value => DeliverableEmploymentRuleType::from($this->employmentRules[$c->value] ?? 'mandatory')]
        )->all();
    }

    /**
     * RF3/RF4/RF6/RF7: aplica la matriz de vinculación sobre la base
     * resuelta — en modo 'specific', la base es solo lo marcado en
     * recipient_ids (intersecado contra candidateTeachers() para rechazar
     * en servidor cualquier id ajeno al ámbito, mismo criterio que antes).
     *
     * @return array{included: Collection<int, array{user: User, is_mandatory: bool}>, excludedNotApplicable: Collection<int, User>, excludedNoEmploymentType: Collection<int, User>}
     */
    private function resolveRecipients(): array
    {
        $candidates = $this->candidateTeachers();

        $pool = $this->recipient_mode === 'specific'
            ? $candidates->whereIn('id', $this->recipient_ids)->values()
            : $candidates;

        return RecipientResolver::applyEmploymentMatrix($pool, fn (EmploymentType $type) => $this->ruleMap()[$type->value]);
    }

    /**
     * Reglas agrupadas por paso del wizard, para poder validar solo el
     * paso visible al avanzar ("Siguiente") y el conjunto completo al
     * confirmar (save()) — misma fuente única de verdad en ambos casos,
     * nunca reglas duplicadas o que puedan desincronizarse entre sí.
     */
    private function rulesForStep(int $step): array
    {
        return match ($step) {
            1 => [
                'academic_period_id' => [
                    'required',
                    Rule::exists('academic_periods', 'id')->whereIn('status', ['planning', 'active']),
                ],
                'scope_type' => ['required', 'in:activity,cross_cutting'],
                'cross_cutting_commitment_id' => ['required_if:scope_type,cross_cutting', 'nullable', 'exists:cross_cutting_commitments,id'],
            ],
            2 => [
                // Ajustes 15-dic, prompt 5: la actividad se mueve del paso
                // 1 (Vinculación) al inicio del paso 2 (Información) — el
                // paso 1 solo se queda con los filtros de interfaz
                // (component_id/subcomponent_id, nunca validados, ver
                // mismo criterio que LeadershipForm).
                'activity_id' => ['required_if:scope_type,activity', 'nullable', 'exists:activities,id'],
                'name' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:2000'],
                'instructions' => ['nullable', 'string', 'max:5000'],
                'completion_criteria' => ['nullable', 'string', 'max:2000'],
                'reference_url' => ['nullable', 'string', 'max:2048', new HttpUrl],
            ],
            3 => [
                'periodicity_type' => ['required', 'in:'.implode(',', array_column(PeriodicityType::cases(), 'value'))],
                'opens_at' => ['required', 'date'],
                'due_at' => ['required', 'date', 'after_or_equal:opens_at'],
                'closes_at' => ['nullable', 'date', 'after_or_equal:due_at'],
            ],
            4 => [
                'allowed_evidence_types' => ['required', 'array', 'min:1'],
                'allowed_evidence_types.*' => ['in:'.implode(',', array_column(EvidenceType::cases(), 'value'))],
                'allowed_file_types' => ['nullable', 'array'],
                'max_files' => ['required', 'integer', 'min:1', 'max:20'],
                'max_file_size_mb' => ['required', 'integer', 'min:1', 'max:100'],
                'weight_percentage' => ['nullable', 'integer', 'min:1', 'max:100'],
                'is_intersemester' => ['boolean'],
            ],
            default => [],
        };
    }

    private function validationMessages(): array
    {
        return [
            'academic_period_id.exists' => 'El periodo seleccionado no admite nuevos entregables (está cerrado o archivado).',
            'activity_id.required_if' => 'Selecciona la actividad a la que pertenece este entregable.',
            'cross_cutting_commitment_id.required_if' => 'Selecciona la clasificación del compromiso transversal.',
        ];
    }

    /**
     * El paso 5 (Destinatarios) no tiene reglas de Validator: se exige un
     * destinatario resuelto con una comprobación manual. Esto solo se
     * exige al publicar (save()), nunca al guardar como borrador ni al
     * avanzar de paso en el wizard — un borrador puede guardarse antes de
     * que existan asignaciones docentes que resolver.
     *
     * Cubre 2 casos de "entregable sin ningún destinatario real" (revisión
     * de la directora, punto 1): modo "subset" sin nada marcado, y modo
     * "all" cuando el ámbito elegido no resuelve a ningún docente (ej. una
     * actividad todavía sin asignaciones, o un compromiso transversal sin
     * docentes activos). Antes de este cambio, el segundo caso no se
     * validaba y el entregable quedaba creado sin nadie que pudiera
     * cumplirlo.
     */
    private function validateRecipients(): bool
    {
        $this->resetErrorBag('recipient_ids');

        if ($this->recipient_mode === 'specific' && empty($this->recipient_ids)) {
            $this->addError('recipient_ids', 'Selecciona al menos un docente destinatario.');

            return false;
        }

        if ($this->recipient_mode !== 'specific' && $this->candidateTeachers()->isEmpty()) {
            $this->addError('recipient_ids', 'Todavía no hay ningún docente que cumpla este ámbito; no se puede publicar sin destinatarios. Puedes guardarlo como borrador mientras tanto.');

            return false;
        }

        // RF3/RF7: aunque haya candidatos, la matriz (No aplica) o la
        // falta de vinculación pueden dejar la resolución final vacía —
        // mismo aviso de "no se puede publicar sin destinatarios".
        if ($this->resolveRecipients()['included']->isEmpty()) {
            $this->addError('recipient_ids', 'Ningún docente de este ámbito queda incluido con la matriz de vinculación actual; no se puede publicar sin destinatarios.');

            return false;
        }

        return true;
    }

    /**
     * En qué paso vive un campo, para poder devolver al usuario al paso
     * correcto si save()/saveAsDraft() fallan en un campo que ya no es
     * visible (el wizard ya avanzó más allá de ese paso).
     */
    private function stepForField(string $field): int
    {
        $base = explode('.', $field)[0];

        foreach ([1, 2, 3, 4] as $step) {
            if (array_key_exists($base, $this->rulesForStep($step))) {
                return $step;
            }
        }

        return 1;
    }

    public function nextStep(): void
    {
        if ($this->periodLocked) {
            return;
        }

        $rules = $this->rulesForStep($this->step);

        if ($rules !== []) {
            $this->validate($rules, $this->validationMessages());
        }

        $this->step = min($this->step + 1, self::TOTAL_STEPS);
        $this->maxStepReached = max($this->maxStepReached, $this->step);
    }

    public function previousStep(): void
    {
        $this->resetErrorBag();
        $this->step = max($this->step - 1, 1);
    }

    public function goToStep(int $step): void
    {
        if ($step < 1 || $step > self::TOTAL_STEPS || $step > $this->maxStepReached) {
            return;
        }

        $this->resetErrorBag();
        $this->step = $step;
    }

    private function validatedCoreData(): array
    {
        try {
            $data = $this->validate(
                array_merge(
                    $this->rulesForStep(1),
                    $this->rulesForStep(2),
                    $this->rulesForStep(3),
                    $this->rulesForStep(4),
                ),
                $this->validationMessages(),
            );
        } catch (ValidationException $e) {
            $this->step = $this->stepForField(array_key_first($e->errors()));

            throw $e;
        }

        $this->authorizeScope($data);

        return $data;
    }

    /**
     * Ajuste de permisos (líder en Entregables/Plantillas): rechazo en
     * servidor de un periodo/actividad fuera del ámbito del líder — cubre
     * tanto una petición manipulada (que nunca pasó por los selectores ya
     * filtrados de render()) como un cambio de ámbito al editar un
     * entregable que empezó dentro del ámbito. Administrador/Coordinación
     * nunca se restringen (ver DeliverablePolicy::createWithinScope()).
     */
    private function authorizeScope(array $data): void
    {
        Gate::authorize('createWithinScope', [
            Deliverable::class,
            (int) $data['academic_period_id'],
            $data['scope_type'],
            $data['scope_type'] === 'activity' ? (int) $data['activity_id'] : null,
        ]);
    }

    private function normalizeData(array $data): array
    {
        $data['activity_id'] = $data['scope_type'] === 'activity' ? $data['activity_id'] : null;
        $data['cross_cutting_commitment_id'] = $data['scope_type'] === 'cross_cutting' ? $data['cross_cutting_commitment_id'] : null;
        $data['description'] = $data['description'] ?: null;
        $data['instructions'] = $data['instructions'] ?: null;
        $data['completion_criteria'] = $data['completion_criteria'] ?: null;
        $data['reference_url'] = $data['reference_url'] ?: null;
        $data['closes_at'] = $data['closes_at'] ?: null;
        $data['allowed_file_types'] = $data['allowed_file_types'] ?: null;
        $data['deliverable_template_id'] = $this->template_id;
        // Ajuste de permisos (líder en Entregables/Plantillas, punto 1): se
        // fija solo al crear (ver save()/saveAsDraft(), que llaman a esto
        // antes de Deliverable::create()), nunca al editar — la autoría no
        // cambia de dueño por el simple hecho de que otra persona con
        // permiso (administrador/coordinación) lo edite después. Mismo
        // criterio que TemplateForm::save().
        if (! $this->deliverable) {
            $data['created_by'] = auth()->id();
        }
        // Punto 11 de la revisión de la directora (ampliado en el prompt 4
        // a 3 valores): persiste el ámbito real para que
        // TeacherAssignmentObserver sepa a qué entregables sumar un
        // docente nuevo sin que nadie reabra el formulario. 'activity_hours'
        // nunca aplica a un compromiso transversal (ver updatedScopeType()).
        $data['recipient_mode'] = $this->scope_type === 'cross_cutting' && $this->recipient_mode === 'activity_hours'
            ? 'all_active'
            : $this->recipient_mode;
        unset($data['scope_type']);

        return $data;
    }

    /**
     * Guarda sin publicar: no exige destinatarios resueltos (todavía no
     * importan) y nunca sincroniza destinatarios ni crea evidencia — un
     * entregable en Borrador no debe ser visible ni accionable para
     * ningún docente. Nunca revierte un entregable ya Publicado de vuelta
     * a Borrador (la transición es de un solo sentido); si se llama sobre
     * uno, no hace nada.
     */
    public function saveAsDraft(): void
    {
        if ($this->periodLocked) {
            $this->addError('academic_period_id', 'Este periodo está cerrado y no admite modificaciones ordinarias.');

            return;
        }

        if ($this->deliverable && $this->deliverable->status === DeliverableStatus::Published) {
            return;
        }

        $data = $this->normalizeData($this->validatedCoreData());
        $data['status'] = DeliverableStatus::Draft->value;

        $isNewDeliverable = ! $this->deliverable;

        if ($this->deliverable) {
            $this->deliverable->update($data);
        } else {
            $this->deliverable = Deliverable::create($data);
        }

        // Punto 3 (revisión de perfil Coordinación): "seleccionar un
        // docente, guardar como borrador y reabrirlo pierde la
        // selección" — saveAsDraft() nunca escribía recipient_ids en
        // deliverable_recipients (solo save() lo hacía), así que
        // mount() siempre la encontraba vacía al reabrir. Se sincroniza
        // igual que en save() (mismo criterio: la base se resuelve a
        // quienes cumplen el ámbito ahora), pero sin ensureEvidencesForRecipients()
        // — eso sigue siendo exclusivo de la publicación real, para que
        // ningún docente vea ni pueda actuar sobre nada mientras el
        // entregable siga en Borrador.
        $this->syncRecipientsAndRules();

        if ($isNewDeliverable) {
            $this->applyReviewerProposalFromTemplate();
        }

        $this->persistNewReferenceFiles();
        $this->copyReferenceFileFromTemplate($isNewDeliverable);

        session()->flash('status', 'Entregable guardado como borrador. No es visible para los docentes todavía.');

        $this->redirect($this->deliverablesIndexUrl(), navigate: false);
    }

    /**
     * Publica el entregable: exige destinatarios resueltos y dispara los
     * efectos reales (sync de destinatarios + evidencia pendiente por
     * cada uno). Si ya estaba Publicado, lo deja igual; si era un
     * Borrador, esta es la transición que lo activa.
     */
    public function save(): void
    {
        if ($this->periodLocked) {
            $this->addError('academic_period_id', 'Este periodo está cerrado y no admite modificaciones ordinarias.');

            return;
        }

        $data = $this->validatedCoreData();

        if (! $this->validateRecipients()) {
            $this->step = 5;

            return;
        }

        $data = $this->normalizeData($data);
        $data['status'] = DeliverableStatus::Published->value;

        $isNewDeliverable = ! $this->deliverable;

        if ($this->deliverable) {
            $this->deliverable->update($data);
        } else {
            $this->deliverable = Deliverable::create($data);
        }

        $recipientIds = $this->syncRecipientsAndRules();

        $this->deliverable->ensureEvidencesForRecipients($recipientIds);

        if ($isNewDeliverable) {
            $this->applyReviewerProposalFromTemplate();
        }

        $this->persistNewReferenceFiles();
        $this->copyReferenceFileFromTemplate($isNewDeliverable);

        session()->flash('status', 'Entregable guardado correctamente.');

        $this->redirect($this->deliverablesIndexUrl(), navigate: false);
    }

    /**
     * RF3/RF5: reemplaza siempre el juego completo de destinatarios (con su
     * is_mandatory ya resuelto por la matriz) y de reglas por vinculación —
     * mismo criterio que antes (sync() nunca hace un merge parcial).
     * Devuelve los ids de los destinatarios reales (los "No aplica"/sin
     * vinculación nunca entran aquí) para ensureEvidencesForRecipients().
     *
     * @return list<int>
     */
    private function syncRecipientsAndRules(): array
    {
        $resolved = $this->resolveRecipients();

        $pivotData = $resolved['included']->mapWithKeys(
            fn (array $row) => [$row['user']->id => ['is_mandatory' => $row['is_mandatory']]]
        )->all();

        $this->deliverable->recipients()->sync($pivotData);
        $this->deliverable->syncEmploymentRules($this->ruleMap());

        return array_keys($pivotData);
    }

    /**
     * Prompt 5 (revisores asignados y reparto), RF9: aplica la propuesta
     * de la plantilla (si trajo alguna) al pool del entregable recién
     * creado — llamado DESPUÉS de syncRecipientsAndRules(), para que en
     * modo Repartido ya exista el juego real de destinatarios sobre el
     * que distribuir. Sin propuesta (plantilla sin revisores, o creado
     * sin plantilla), no hace nada: el entregable nace sin revisor
     * asignado (RF16), igual que siempre.
     */
    private function applyReviewerProposalFromTemplate(): void
    {
        if ($this->reviewerUserIds === []) {
            return;
        }

        $pool = User::whereIn('id', $this->reviewerUserIds)->get();
        $recipientReviewerMap = [];

        if ($this->reviewerSharingMode === 'split') {
            $recipientReviewerMap = ReviewerDistributor::distributeEvenly($this->deliverable->recipients, $pool);
        }

        $this->deliverable->saveReviewers($this->reviewerUserIds, $this->reviewerSharingMode, $recipientReviewerMap, auth()->user());
    }

    /**
     * Sube y adjunta los archivos de referencia pendientes — llamado
     * siempre DESPUÉS de crear/actualizar $this->deliverable, nunca antes
     * (attachReferenceFile() exige un entregable ya persistido).
     */
    private function persistNewReferenceFiles(): void
    {
        foreach ($this->newReferenceFiles as $file) {
            $this->deliverable->attachReferenceFile($file, auth()->user());
        }

        $this->newReferenceFiles = [];
    }

    /**
     * Punto 5 (ampliado en el punto C: ahora son los que el usuario
     * dejó en $inheritedReferenceFileIds, no "todos los de la
     * plantilla" — si quitó uno de la lista antes de guardar, ese no
     * se copia). Al CREAR (nunca al editar — template_id no se
     * restaura en edición, ver mount()) un entregable a partir de una
     * plantilla, duplica cada archivo de referencia todavía heredado
     * como una fila nueva propia de este entregable — comparte
     * disk_path (el archivo físico es el mismo, no hace falta
     * copiarlo) pero necesita su propio stored_name único (constraint
     * de BD), que no se usa para nada más que esa unicidad.
     */
    private function copyReferenceFileFromTemplate(bool $isNewDeliverable): void
    {
        if (! $isNewDeliverable || empty($this->inheritedReferenceFileIds)) {
            return;
        }

        $templateFiles = DeliverableReferenceFile::whereIn('id', $this->inheritedReferenceFileIds)->get();

        foreach ($templateFiles as $templateFile) {
            $this->deliverable->referenceFiles()->create([
                'original_name' => $templateFile->original_name,
                'stored_name' => Str::random(40).'.'.pathinfo($templateFile->stored_name, PATHINFO_EXTENSION),
                'disk_path' => $templateFile->disk_path,
                'mime_type' => $templateFile->mime_type,
                'size_bytes' => $templateFile->size_bytes,
                'uploaded_by' => auth()->id(),
            ]);
        }
    }

    public function render()
    {
        $isLeaderOnly = $this->isLeaderOnly();

        // Ajuste de permisos (líder en Entregables/Plantillas): Activity no
        // tiene program_unit_id propio (Programas y el catálogo de
        // Componente/Subcomponente/Actividad son independientes) — el
        // ámbito del líder solo existe, en la práctica, como "actividades
        // que lidero en ESTE periodo" (ver LeadershipScope::ledActivityIdsInPeriod()),
        // así que sin periodo elegido no hay nada que ofrecer todavía.
        $ledActivities = $isLeaderOnly && $this->academic_period_id
            ? Activity::whereIn('id', LeadershipScope::ledActivityIdsInPeriod(auth()->user(), $this->academic_period_id))
                ->get(['id', 'component_id', 'subcomponent_id'])
            : null;
        $ledComponentIds = $ledActivities?->pluck('component_id')->unique()->values() ?? collect();
        $ledSubcomponentIds = $ledActivities?->pluck('subcomponent_id')->filter()->unique()->values() ?? collect();
        $ledActivityIds = $ledActivities?->pluck('id') ?? collect();

        return view('livewire.deliverables.deliverable-form', [
            'isLeaderOnly' => $isLeaderOnly,
            'periods' => AcademicPeriod::whereIn('status', ['planning', 'active'])
                ->orWhere('id', $this->academic_period_id)
                ->when($isLeaderOnly, fn ($query) => $query->whereIn('id', LeadershipScope::ledPeriodIds(auth()->user())))
                ->orderByDesc('start_date')
                ->get(),
            // Ajustes 15-dic, prompt 5: cascada Componente > Subcomponente
            // > Actividad en vez de la lista completa agrupada — mismo
            // criterio que LeadershipForm (activa, salvo la ya elegida,
            // en orden A-Z).
            'components' => ActivityComponent::where('is_active', true)
                ->orWhere('id', $this->component_id)
                ->when($isLeaderOnly, fn ($query) => $query->whereIn('id', $ledComponentIds))
                ->orderByAccentInsensitive('name')
                ->get(),
            'availableSubcomponents' => $this->component_id
                ? Subcomponent::where('component_id', $this->component_id)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->subcomponent_id))
                    ->when($isLeaderOnly, fn ($query) => $query->whereIn('id', $ledSubcomponentIds))
                    ->orderByAccentInsensitive('name')
                    ->get()
                : collect(),
            'activities' => $this->component_id
                ? Activity::with(['component', 'subcomponent'])
                    ->where('component_id', $this->component_id)
                    ->when($this->subcomponent_id, fn ($query) => $query->where('subcomponent_id', $this->subcomponent_id))
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $this->activity_id))
                    ->when($isLeaderOnly, fn ($query) => $query->whereIn('id', $ledActivityIds))
                    ->orderedByHierarchy()
                    ->get()
                : collect(),
            // El líder nunca gestiona compromisos transversales (ver
            // DeliverablePolicy): no hay forma clara de acotarlos a su
            // ámbito, así que quedan exclusivos de administrador/coordinación
            // (la opción "Compromiso transversal" tampoco se muestra en la
            // vista para el líder — ver $isLeaderOnly).
            'commitments' => $isLeaderOnly
                ? collect()
                : CrossCuttingCommitment::where('is_active', true)
                    ->orWhere('id', $this->cross_cutting_commitment_id)
                    ->orderByAccentInsensitive('name')
                    ->get(),
            'templates' => DeliverableTemplate::where('is_active', true)
                ->orWhere('id', $this->template_id)
                ->orderByAccentInsensitive('name')
                ->get(),
            'periodicityOptions' => PeriodicityType::cases(),
            'evidenceTypeOptions' => EvidenceType::cases(),
            'fileTypeOptions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'png', 'zip'],
            // Consultado explícito, no vía la relación directo en la vista:
            // Model::preventLazyLoading() está activo en local y tronaría
            // si la vista accediera a $deliverable->activeReferenceFiles
            // sin que ya viniera cargada.
            'referenceFiles' => $this->deliverable?->activeReferenceFiles()->get() ?? collect(),
            'inheritedReferenceFiles' => $this->inheritedReferenceFileIds
                ? DeliverableReferenceFile::whereIn('id', $this->inheritedReferenceFileIds)->get()
                : collect(),
            'candidateTeachers' => $this->candidateTeachers(),
            // RF6: obligatorios/opcionales/no aplica + lista nombre y
            // vinculación, antes de guardar o publicar (pasos 5 y 6).
            'resolvedRecipients' => $this->resolveRecipients(),
            'employmentTypeOptions' => EmploymentType::cases(),
            'employmentRuleOptions' => DeliverableEmploymentRuleType::cases(),
            'totalSteps' => self::TOTAL_STEPS,
        ])->title($this->deliverable ? 'Editar entregable' : 'Nuevo entregable');
    }
}
