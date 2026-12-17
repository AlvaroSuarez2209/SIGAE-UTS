<div class="mx-auto max-w-2xl">
    <h1 class="mb-6 page-title">
        {{ $deliverable ? 'Editar entregable' : 'Nuevo entregable' }}
    </h1>

    @if ($periodLocked)
        <div class="mb-4 flex items-center gap-2 rounded-md bg-status-warning-subtle p-4 text-sm text-status-warning">
            <x-icon name="alert-triangle" class="h-4 w-4 shrink-0" />
            Este periodo está cerrado o archivado. El entregable se muestra en modo de solo consulta.
        </div>

        {{-- Solo consulta: nada es editable, así que no tiene sentido el
             wizard — se muestra todo de corrido, como antes de Prioridad 5. --}}
        <div class="card space-y-6 p-6">
            <div class="space-y-4">
                <h2 class="form-section-title">Vinculación</h2>
                <p><span class="field-label">Periodo académico</span> {{ $periods->firstWhere('id', $academic_period_id)?->name }}</p>
                @if ($scope_type === 'activity')
                    <p><span class="field-label">Actividad</span> {{ $activities->firstWhere('id', $activity_id)?->name }}</p>
                @else
                    <p><span class="field-label">Compromiso transversal</span> {{ $commitments->firstWhere('id', $cross_cutting_commitment_id)?->name }}</p>
                @endif
            </div>

            <div class="space-y-4">
                <h2 class="form-section-title">Información general</h2>
                <p><span class="field-label">Nombre</span> {{ $name }}</p>
                @if ($description)<p><span class="field-label">Descripción</span> {{ $description }}</p>@endif
                @if ($instructions)<p><span class="field-label">Instrucciones</span> {{ $instructions }}</p>@endif
                @if ($completion_criteria)<p><span class="field-label">Criterio de cumplimiento</span> {{ $completion_criteria }}</p>@endif
                @if ($reference_url)
                    <p>
                        <span class="field-label">Enlace de referencia</span>
                        <a href="{{ $reference_url }}" target="_blank" rel="noopener noreferrer" class="text-brand-primary hover:underline">Abrir enlace</a>
                    </p>
                @endif
                @if ($referenceFiles->isNotEmpty())
                    <div>
                        <span class="field-label">Archivo(s) de referencia</span>
                        <ul class="mt-1 space-y-1">
                            @foreach ($referenceFiles as $file)
                                <li>
                                    <a href="{{ route('deliverable-reference-files.download', $file) }}" class="text-brand-primary hover:underline">
                                        {{ $file->original_name }}
                                    </a>
                                    <span class="text-text-secondary">({{ $file->readable_size }})</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="space-y-4">
                <h2 class="form-section-title">Programación</h2>
                <p><span class="field-label">Periodicidad</span> {{ collect($periodicityOptions)->first(fn ($o) => $o->value === $periodicity_type)?->label() }}</p>
                <p><span class="field-label">Apertura</span> {{ $opens_at }}</p>
                <p><span class="field-label">Fecha límite</span> {{ $due_at }}</p>
                @if ($closes_at)<p><span class="field-label">Cierre</span> {{ $closes_at }}</p>@endif
            </div>

            <div class="space-y-4">
                <h2 class="form-section-title">Evidencia y evaluación</h2>
                <p><span class="field-label">Tipos de evidencia</span> {{ collect($evidenceTypeOptions)->filter(fn ($o) => in_array($o->value, $allowed_evidence_types))->map->label()->join(', ') }}</p>
                <p><span class="field-label">Peso porcentual</span> {{ $weight_percentage ? $weight_percentage.'%' : 'Igual que los demás obligatorios' }}</p>
                @if ($is_intersemester)
                    <p><span class="badge bg-accent-subtle text-sm text-accent">Intersemestral</span></p>
                @endif
            </div>

            <div class="space-y-4">
                <h2 class="form-section-title">Destinatarios</h2>
                <p>
                    {{ $deliverable->recipients->count() }} docente(s)
                    ({{ $deliverable->recipients->where('pivot.is_mandatory', true)->count() }} obligatorio(s),
                    {{ $deliverable->recipients->where('pivot.is_mandatory', false)->count() }} opcional(es))
                </p>
            </div>
        </div>

        <div class="mt-6">
            <a href="{{ $this->deliverablesIndexUrl() }}" class="btn-text text-text-secondary">Volver</a>
        </div>
    @else
        {{-- Indicador de pasos --}}
        @php
            $stepLabels = [1 => 'Vinculación', 2 => 'Información', 3 => 'Programación', 4 => 'Evidencia', 5 => 'Destinatarios', 6 => 'Confirmar'];
        @endphp

        {{-- Escritorio/tablet (sm y mayor): grilla con número + etiqueta de
             cada paso, igual que antes. --}}
        <ol class="mb-6 hidden grid-cols-6 gap-1 text-center text-xs sm:grid">
            @foreach ($stepLabels as $n => $label)
                <li>
                    <button
                        type="button"
                        wire:click="goToStep({{ $n }})"
                        @if ($n > $maxStepReached) disabled @endif
                        class="w-full rounded-md border py-2 {{ $step === $n ? 'border-brand-primary bg-brand-primary-subtle font-semibold text-brand-primary' : ($n <= $maxStepReached ? 'border-border-subtle text-text-secondary hover:bg-surface-muted' : 'border-border-subtle text-text-secondary/50 cursor-not-allowed') }}"
                    >
                        <span class="block">{{ $n }}</span>
                        <span class="block">{{ $label }}</span>
                    </button>
                </li>
            @endforeach
        </ol>

        {{-- Móvil (debajo de sm): las 6 etiquetas de texto no caben sin
             superponerse en el ancho real disponible (~375-414px), así que
             solo se muestra el paso activo como texto, y el resto de pasos
             como puntos de progreso sin etiqueta. --}}
        <div class="mb-6 sm:hidden">
            <p class="mb-2 text-sm font-medium text-text-primary">
                Paso {{ $step }} de {{ $totalSteps }} — {{ $stepLabels[$step] }}
            </p>
            <div class="flex items-center gap-1">
                @foreach ($stepLabels as $n => $label)
                    <button
                        type="button"
                        wire:click="goToStep({{ $n }})"
                        @if ($n > $maxStepReached) disabled @endif
                        aria-label="Paso {{ $n }} de {{ $totalSteps }}: {{ $label }}"
                        class="flex h-8 w-8 shrink-0 items-center justify-center"
                    >
                        <span class="block h-2.5 w-2.5 rounded-full {{ $step === $n ? 'bg-brand-primary' : ($n <= $maxStepReached ? 'bg-brand-primary/40' : 'bg-border-subtle') }}"></span>
                    </button>
                @endforeach
            </div>
        </div>

        <form wire:submit="save" class="card p-6">
            {{-- Paso 1: Vinculación --}}
            <div class="space-y-4" @unless ($step === 1) style="display:none" @endunless>
                <h2 class="form-section-title">Vinculación</h2>

                @if (! $deliverable && $templates->isNotEmpty())
                    <div>
                        <label for="template_id" class="field-label">
                            Cargar desde plantilla <span class="font-normal text-text-secondary">(opcional)</span>
                        </label>
                        <select id="template_id" wire:model.live="template_id" class="field-input">
                            <option value="">Sin plantilla — llenar manualmente</option>
                            @foreach ($templates as $tpl)
                                <option value="{{ $tpl->id }}">{{ $tpl->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div>
                    <span class="field-label">¿A qué está ligado este entregable?</span>
                    <div class="mt-2 flex flex-wrap gap-6">
                        <label class="flex items-center gap-2 text-sm text-text-secondary">
                            <input type="radio" name="scope_type" wire:model.live="scope_type" value="activity" class="field-radio">
                            Una actividad de la distribución
                        </label>
                        @unless ($isLeaderOnly)
                            <label class="flex items-center gap-2 text-sm text-text-secondary">
                                <input type="radio" name="scope_type" wire:model.live="scope_type" value="cross_cutting" class="field-radio">
                                Compromiso transversal (sin actividad)
                            </label>
                        @endunless
                    </div>
                    <x-field-error field="scope_type" />
                </div>

                <div>
                    <label for="academic_period_id" class="field-label">Periodo académico</label>
                    <select id="academic_period_id" wire:model.live="academic_period_id" class="field-input" aria-invalid="{{ $errors->has('academic_period_id') ? 'true' : 'false' }}" aria-describedby="academic_period_id-error">
                        <option value="">Selecciona un periodo</option>
                        @foreach ($periods as $period)
                            <option value="{{ $period->id }}">{{ $period->name }} ({{ $period->status->label() }})</option>
                        @endforeach
                    </select>
                    <x-field-error field="academic_period_id" />
                </div>

                @if ($scope_type === 'activity')
                    <div>
                        <label for="component_id" class="field-label">
                            Componente <span class="font-normal text-text-secondary">(opcional — solo sirve para filtrar las actividades)</span>
                        </label>
                        <select id="component_id" wire:model.live="component_id" class="field-input">
                            <option value="">Selecciona...</option>
                            @foreach ($components as $component)
                                <option value="{{ $component->id }}">{{ $component->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="subcomponent_id" class="field-label">
                            Subcomponente <span class="font-normal text-text-secondary">(opcional — solo sirve para filtrar las actividades)</span>
                        </label>
                        <select id="subcomponent_id" wire:model.live="subcomponent_id" class="field-input" @unless ($component_id) disabled @endunless>
                            <option value="">Todos</option>
                            @foreach ($availableSubcomponents as $subcomponent)
                                <option value="{{ $subcomponent->id }}">{{ $subcomponent->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div>
                        <label for="cross_cutting_commitment_id" class="field-label">Clasificación del compromiso</label>
                        <select id="cross_cutting_commitment_id" wire:model="cross_cutting_commitment_id" class="field-input" aria-invalid="{{ $errors->has('cross_cutting_commitment_id') ? 'true' : 'false' }}" aria-describedby="cross_cutting_commitment_id-error">
                            <option value="">Selecciona una clasificación</option>
                            @foreach ($commitments as $commitment)
                                <option value="{{ $commitment->id }}">{{ $commitment->name }}</option>
                            @endforeach
                        </select>
                        <x-field-error field="cross_cutting_commitment_id" />
                    </div>
                @endif
            </div>

            {{-- Paso 2: Información general --}}
            <div class="space-y-4" @unless ($step === 2) style="display:none" @endunless>
                <h2 class="form-section-title">Información general</h2>

                @if ($scope_type === 'activity')
                    <div>
                        <label for="activity_id" class="field-label">Actividad</label>
                        <select id="activity_id" wire:model.live="activity_id" class="field-input" aria-invalid="{{ $errors->has('activity_id') ? 'true' : 'false' }}" aria-describedby="activity_id-error">
                            <option value="">Selecciona una actividad</option>
                            <x-activity-select-options :activities="$activities" />
                        </select>
                        <x-field-error field="activity_id" />
                    </div>
                @endif

                <div>
                    <label for="name" class="field-label">Nombre</label>
                    <input type="text" id="name" wire:model="name" class="field-input" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" aria-describedby="name-error">
                    <x-field-error field="name" />
                </div>

                <div>
                    <label for="description" class="field-label">Descripción <span class="font-normal text-text-secondary">(opcional)</span></label>
                    <textarea id="description" wire:model="description" rows="2" class="field-input" aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}" aria-describedby="description-error"></textarea>
                    <x-field-error field="description" />
                </div>

                <div>
                    <label for="instructions" class="field-label">Instrucciones <span class="font-normal text-text-secondary">(opcional)</span></label>
                    <textarea id="instructions" wire:model="instructions" rows="3" class="field-input" aria-invalid="{{ $errors->has('instructions') ? 'true' : 'false' }}" aria-describedby="instructions-error"></textarea>
                    <x-field-error field="instructions" />
                </div>

                <div>
                    <label for="completion_criteria" class="field-label">Criterio de cumplimiento <span class="font-normal text-text-secondary">(opcional)</span></label>
                    <textarea id="completion_criteria" wire:model="completion_criteria" rows="2" class="field-input" aria-invalid="{{ $errors->has('completion_criteria') ? 'true' : 'false' }}" aria-describedby="completion_criteria-error"></textarea>
                    <x-field-error field="completion_criteria" />
                </div>

                <div>
                    <label for="reference_url" class="field-label">Enlace de referencia <span class="font-normal text-text-secondary">(opcional)</span></label>
                    <p class="field-help" id="reference_url-help">Material adicional, opcional, para entender mejor el entregable.</p>
                    <input type="text" id="reference_url" wire:model="reference_url" placeholder="https://..." class="field-input" aria-invalid="{{ $errors->has('reference_url') ? 'true' : 'false' }}" aria-describedby="reference_url-help reference_url-error">
                    <x-field-error field="reference_url" />
                </div>

                {{-- RF-038: plantilla/instructivo/material de referencia --}}
                <div>
                    <span class="field-label">
                        Archivo(s) de referencia <span class="font-normal text-text-secondary">(opcional — máx. {{ \App\Models\DeliverableReferenceFile::MAX_FILES }}, {{ \App\Models\DeliverableReferenceFile::MAX_FILE_SIZE_MB }}MB c/u, formatos: {{ collect(\App\Models\DeliverableReferenceFile::ALLOWED_TYPES)->map(fn ($e) => ".$e")->join(', ') }})</span>
                    </span>
                    <p class="field-help">Material adicional, opcional, para entender mejor el entregable.</p>

                    @if ($referenceFiles->isNotEmpty())
                        <ul class="mt-2 space-y-1">
                            @foreach ($referenceFiles as $file)
                                <li class="flex items-center justify-between gap-3 rounded-md border border-border-subtle px-3 py-2">
                                    <div class="flex min-w-0 items-center gap-2">
                                        <x-icon name="paperclip" class="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span class="truncate text-base text-text-primary">{{ $file->original_name }}</span>
                                        <span class="shrink-0 text-sm text-text-secondary">({{ $file->readable_size }})</span>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-3">
                                        @if ($file->existsOnDisk())
                                            <a href="{{ route('deliverable-reference-files.download', $file) }}" class="btn-text">Descargar</a>
                                        @else
                                            <span class="text-sm font-medium text-status-error">Archivo no disponible</span>
                                        @endif
                                        <button
                                            type="button"
                                            wire:click="removeReferenceFile({{ $file->id }})"
                                            wire:loading.attr="disabled"
                                            class="flex items-center gap-1 text-sm font-medium text-status-error hover:underline"
                                        >
                                            <x-icon name="trash" class="h-4 w-4" />
                                            Quitar
                                        </button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    {{-- Punto C: archivos de la plantilla elegida, heredados al
                         entregable — se duplican de verdad recién al guardar
                         (ver DeliverableForm::copyReferenceFileFromTemplate()),
                         así que hasta entonces se pueden quitar sin dejar rastro. --}}
                    @if ($inheritedReferenceFiles->isNotEmpty())
                        <ul class="mt-2 space-y-1">
                            @foreach ($inheritedReferenceFiles as $file)
                                <li class="flex items-center justify-between gap-3 rounded-md border border-border-subtle bg-surface-muted px-3 py-2">
                                    <div class="flex min-w-0 items-center gap-2">
                                        <x-icon name="paperclip" class="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span class="truncate text-base text-text-primary">{{ $file->original_name }}</span>
                                        <span class="shrink-0 text-sm text-text-secondary">({{ $file->readable_size }})</span>
                                        <span class="badge shrink-0 bg-brand-primary-subtle text-brand-primary-dark">Heredado de la plantilla</span>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-3">
                                        @if (! $file->existsOnDisk())
                                            <span class="text-sm font-medium text-status-error">Archivo no disponible</span>
                                        @endif
                                        <button
                                            type="button"
                                            wire:click="removeInheritedReferenceFile({{ $file->id }})"
                                            class="flex items-center gap-1 text-sm font-medium text-status-error hover:underline"
                                        >
                                            <x-icon name="trash" class="h-4 w-4" />
                                            Quitar
                                        </button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($referenceFiles->count() + $inheritedReferenceFiles->count() + count($newReferenceFiles) < \App\Models\DeliverableReferenceFile::MAX_FILES)
                        <x-file-dropzone
                            wire-model="newReferenceFiles"
                            :multiple="true"
                            accept="{{ collect(\App\Models\DeliverableReferenceFile::ALLOWED_TYPES)->map(fn ($e) => '.'.$e)->join(',') }}"
                            class="mt-2"
                        />
                    @else
                        <p class="field-help mt-2">
                            Ya alcanzaste el máximo de {{ \App\Models\DeliverableReferenceFile::MAX_FILES }} archivo(s) de referencia permitido(s). Quita uno para poder subir otro.
                        </p>
                    @endif

                    @if (! empty($newReferenceFiles))
                        <ul class="mt-2 space-y-1">
                            @foreach ($newReferenceFiles as $index => $file)
                                <li class="flex items-center justify-between gap-3 rounded-md border border-border-subtle px-3 py-2">
                                    <div class="flex min-w-0 items-center gap-2">
                                        <x-icon name="paperclip" class="h-4 w-4 shrink-0 text-text-secondary" />
                                        <span class="truncate text-base text-text-primary">{{ $file->getClientOriginalName() }}</span>
                                        <span class="shrink-0 text-sm text-text-secondary">({{ \App\Models\EvidenceFile::formatReadableSize($file->getSize()) }})</span>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-3">
                                        <button
                                            type="button"
                                            wire:click="removeNewReferenceFile({{ $index }})"
                                            class="flex items-center gap-1 text-sm font-medium text-status-error hover:underline"
                                        >
                                            <x-icon name="trash" class="h-4 w-4" />
                                            Quitar
                                        </button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <x-field-error field="newReferenceFiles" />
                    <x-field-error field="newReferenceFiles.*" />
                </div>
            </div>

            {{-- Paso 3: Programación --}}
            <div class="space-y-4" @unless ($step === 3) style="display:none" @endunless>
                <h2 class="form-section-title">Programación</h2>

                <div>
                    <label for="periodicity_type" class="field-label">Tipo de periodicidad</label>
                    <select id="periodicity_type" wire:model="periodicity_type" class="field-input" aria-invalid="{{ $errors->has('periodicity_type') ? 'true' : 'false' }}" aria-describedby="periodicity_type-error">
                        @foreach ($periodicityOptions as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </select>
                    <x-field-error field="periodicity_type" />
                </div>

                <div class="space-y-4">
                    <div>
                        <label for="opens_at" class="field-label">Apertura</label>
                        <input type="datetime-local" id="opens_at" wire:model="opens_at" class="field-input" aria-invalid="{{ $errors->has('opens_at') ? 'true' : 'false' }}" aria-describedby="opens_at-error">
                        <x-field-error field="opens_at" />
                    </div>
                    <div>
                        <label for="due_at" class="field-label">Fecha límite</label>
                        <input type="datetime-local" id="due_at" wire:model="due_at" class="field-input" aria-invalid="{{ $errors->has('due_at') ? 'true' : 'false' }}" aria-describedby="due_at-error">
                        <x-field-error field="due_at" />
                    </div>
                    <div>
                        <label for="closes_at" class="field-label">Cierre <span class="font-normal text-text-secondary">(opc.)</span></label>
                        <input type="datetime-local" id="closes_at" wire:model="closes_at" class="field-input" aria-invalid="{{ $errors->has('closes_at') ? 'true' : 'false' }}" aria-describedby="closes_at-error">
                        <x-field-error field="closes_at" />
                    </div>
                </div>
            </div>

            {{-- Paso 4: Configuración de evidencia y evaluación --}}
            <div class="space-y-4" @unless ($step === 4) style="display:none" @endunless>
                <h2 class="form-section-title">Evidencia y evaluación</h2>

                <div>
                    <span class="field-label">Tipos de evidencia permitidos</span>
                    <div class="mt-2 space-y-1">
                        @foreach ($evidenceTypeOptions as $option)
                            <label class="flex items-center gap-2 text-sm text-text-secondary">
                                <input type="checkbox" wire:model="allowed_evidence_types" value="{{ $option->value }}" class="field-checkbox">
                                {{ $option->label() }}
                            </label>
                        @endforeach
                    </div>
                    <x-field-error field="allowed_evidence_types" />
                </div>

                <div>
                    <span class="field-label">Formatos de archivo permitidos <span class="font-normal text-text-secondary">(si aplica)</span></span>
                    <div class="mt-2 flex flex-wrap gap-3">
                        @foreach ($fileTypeOptions as $extension)
                            <label class="flex items-center gap-1 text-sm text-text-secondary">
                                <input type="checkbox" wire:model="allowed_file_types" value="{{ $extension }}" class="field-checkbox">
                                .{{ $extension }}
                            </label>
                        @endforeach
                    </div>
                    <x-field-error field="allowed_file_types" />
                </div>

                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label for="max_files" class="field-label">Máximo de archivos</label>
                        <input type="number" min="1" id="max_files" wire:model="max_files" class="field-input" aria-invalid="{{ $errors->has('max_files') ? 'true' : 'false' }}" aria-describedby="max_files-error">
                        <x-field-error field="max_files" />
                    </div>
                    <div>
                        <label for="max_file_size_mb" class="field-label">Tamaño máximo (MB)</label>
                        <input type="number" min="1" id="max_file_size_mb" wire:model="max_file_size_mb" class="field-input" aria-invalid="{{ $errors->has('max_file_size_mb') ? 'true' : 'false' }}" aria-describedby="max_file_size_mb-error">
                        <x-field-error field="max_file_size_mb" />
                    </div>
                </div>

                <div>
                    <label for="weight_percentage" class="field-label">
                        Peso porcentual <span class="font-normal text-text-secondary">(opcional; si se deja en blanco, pesa igual que los demás obligatorios)</span>
                    </label>
                    <div class="relative mt-1">
                        <input type="number" min="1" max="100" id="weight_percentage" wire:model="weight_percentage" class="field-input mt-0 pr-8" aria-invalid="{{ $errors->has('weight_percentage') ? 'true' : 'false' }}" aria-describedby="weight_percentage-error">
                        <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-text-secondary">%</span>
                    </div>
                    <x-field-error field="weight_percentage" />
                </div>

                <div class="flex items-center gap-2">
                    <input type="checkbox" wire:model="is_intersemester" id="is_intersemester" class="field-checkbox">
                    <label for="is_intersemester" class="text-sm text-text-secondary">
                        Entrega del intersemestral <span class="font-normal text-text-secondary">(solo los docentes de 11 meses — Planta, Tiempo completo 11M, Medio tiempo 11M — pueden recibirla)</span>
                    </label>
                </div>
            </div>

            {{-- Paso 5: Destinatarios --}}
            <div class="space-y-6" @unless ($step === 5) style="display:none" @endunless>
                <h2 class="form-section-title">Destinatarios</h2>

                <div>
                    <p class="field-label mb-2">Base</p>
                    <div class="flex flex-wrap gap-6">
                        @if ($scope_type === 'activity')
                            <label class="flex items-center gap-2 text-sm text-text-secondary">
                                <input type="radio" name="recipient_mode" wire:model.live="recipient_mode" value="activity_hours" class="field-radio">
                                Docentes con horas en la actividad
                            </label>
                        @endif
                        <label class="flex items-center gap-2 text-sm text-text-secondary">
                            <input type="radio" name="recipient_mode" wire:model.live="recipient_mode" value="all_active" class="field-radio">
                            Todos los docentes activos
                        </label>
                        <label class="flex items-center gap-2 text-sm text-text-secondary">
                            <input type="radio" name="recipient_mode" wire:model.live="recipient_mode" value="specific" class="field-radio">
                            Seleccionar docentes específicos
                        </label>
                    </div>

                    @if ($recipient_mode === 'specific')
                        <div class="mt-3 max-h-48 space-y-1 overflow-y-auto rounded-md border border-border-subtle p-3">
                            @forelse ($candidateTeachers as $teacher)
                                <label class="flex items-center gap-2 text-sm text-text-secondary">
                                    <input type="checkbox" wire:model="recipient_ids" value="{{ $teacher->id }}" class="field-checkbox">
                                    {{ $teacher->name }}
                                </label>
                            @empty
                                <p class="text-sm text-text-secondary">
                                    @if ($recipient_mode === 'activity_hours')
                                        No hay docentes asignados a esta actividad en este periodo todavía.
                                    @else
                                        No hay docentes disponibles.
                                    @endif
                                </p>
                            @endforelse
                        </div>
                    @elseif ($candidateTeachers->isEmpty())
                        <p class="field-help text-status-warning mt-2">
                            Todavía no hay ningún docente que cumpla este ámbito. Puedes guardarlo como borrador mientras se resuelve; no podrás publicarlo hasta que haya al menos uno.
                        </p>
                    @else
                        <p class="field-help mt-2">
                            {{ $candidateTeachers->count() }} docente(s) cumplen este ámbito. La matriz de abajo decide quién queda incluido y si es obligatorio u opcional.
                        </p>
                    @endif
                    <x-field-error field="recipient_ids" />
                </div>

                <div>
                    <p class="field-label mb-2">Obligatoriedad por vinculación</p>
                    <div class="divide-y divide-border-subtle rounded-md border border-border-subtle">
                        @foreach ($employmentTypeOptions as $employmentType)
                            <div class="flex items-center justify-between gap-4 p-3">
                                <span class="text-sm text-text-secondary">{{ $employmentType->label() }}</span>
                                <select wire:model="employmentRules.{{ $employmentType->value }}" class="field-input w-44">
                                    @foreach ($employmentRuleOptions as $ruleOption)
                                        <option value="{{ $ruleOption->value }}">{{ $ruleOption->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- RF6: obligatorios, opcionales, no aplica y la lista con
                     nombre y vinculación, antes de guardar o publicar. --}}
                <div class="space-y-2 rounded-md border border-border-subtle p-4">
                    <p class="field-label">Vista previa de destinatarios</p>
                    @php
                        $mandatoryCount = $resolvedRecipients['included']->where('is_mandatory', true)->count();
                        $optionalCount = $resolvedRecipients['included']->where('is_mandatory', false)->count();
                        $notApplicableCount = $resolvedRecipients['excludedNotApplicable']->count();
                    @endphp
                    <p class="text-sm text-text-secondary">
                        Obligatorios: {{ $mandatoryCount }} · Opcionales: {{ $optionalCount }} · No aplica: {{ $notApplicableCount }}
                    </p>
                    @if ($resolvedRecipients['excludedNoEmploymentType']->isNotEmpty())
                        <p class="field-help flex items-center gap-1.5 text-status-warning">
                            <x-icon name="alert-circle" class="h-3.5 w-3.5 shrink-0" />
                            Sin vinculación definida, no incluido(s): {{ $resolvedRecipients['excludedNoEmploymentType']->pluck('name')->join(', ') }}.
                        </p>
                    @endif
                    @if ($resolvedRecipients['included']->isNotEmpty())
                        <ul class="mt-1 max-h-48 space-y-1 overflow-y-auto text-sm text-text-secondary">
                            @foreach ($resolvedRecipients['included'] as $row)
                                <li>
                                    {{ $row['user']->name }}
                                    <span class="text-text-secondary">
                                        ({{ \App\Enums\EmploymentType::tryFrom($row['user']->employment_type)?->label() ?? 'Sin definir' }} —
                                        {{ $row['is_mandatory'] ? 'Obligatorio' : 'Opcional' }})
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            {{-- Paso 6: Vista previa y confirmación --}}
            <div class="space-y-6" @unless ($step === 6) style="display:none" @endunless>
                <div class="flex items-center gap-3">
                    <h2 class="form-section-title">Vista previa y confirmación</h2>
                    @if ($deliverable)
                        <x-status-badge :status="$deliverable->status" />
                    @endif
                </div>
                <p class="field-help">
                    @if ($deliverable && $deliverable->status->value === 'published')
                        Revisa los datos antes de guardar los cambios.
                    @else
                        Revisa los datos antes de publicar. Mientras no haya al menos un destinatario resuelto, solo puedes guardarlo como borrador.
                    @endif
                    Puedes volver a cualquier paso para corregirlo.
                </p>

                <div class="space-y-4 rounded-md border border-border-subtle p-4">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h3 class="font-semibold text-text-primary">Vinculación</h3>
                            <p class="text-sm text-text-secondary">Periodo: {{ $periods->firstWhere('id', $academic_period_id)?->name ?? '—' }}</p>
                            @unless ($scope_type === 'activity')
                                <p class="text-sm text-text-secondary">Compromiso transversal: {{ $commitments->firstWhere('id', $cross_cutting_commitment_id)?->name ?? '—' }}</p>
                            @endunless
                        </div>
                        <button type="button" wire:click="goToStep(1)" class="btn-text shrink-0 text-text-secondary">Editar</button>
                    </div>

                    <div class="flex items-start justify-between gap-4 border-t border-border-subtle pt-4">
                        <div>
                            <h3 class="font-semibold text-text-primary">Información general</h3>
                            @if ($scope_type === 'activity')
                                <p class="text-sm text-text-secondary">Actividad: {{ $activities->firstWhere('id', $activity_id)?->name ?? '—' }}</p>
                            @endif
                            <p class="text-sm text-text-secondary">Nombre: {{ $name ?: '—' }}</p>
                            @if ($description)<p class="text-sm text-text-secondary">Descripción: {{ $description }}</p>@endif
                            <p class="text-sm text-text-secondary">
                                Archivo(s) de referencia: {{ $referenceFiles->count() + count($newReferenceFiles) }}
                            </p>
                        </div>
                        <button type="button" wire:click="goToStep(2)" class="btn-text shrink-0 text-text-secondary">Editar</button>
                    </div>

                    <div class="flex items-start justify-between gap-4 border-t border-border-subtle pt-4">
                        <div>
                            <h3 class="font-semibold text-text-primary">Programación</h3>
                            <p class="text-sm text-text-secondary">Periodicidad: {{ collect($periodicityOptions)->first(fn ($o) => $o->value === $periodicity_type)?->label() ?? '—' }}</p>
                            <p class="text-sm text-text-secondary">Apertura: {{ $opens_at ?: '—' }} · Fecha límite: {{ $due_at ?: '—' }}@if ($closes_at) · Cierre: {{ $closes_at }}@endif</p>
                        </div>
                        <button type="button" wire:click="goToStep(3)" class="btn-text shrink-0 text-text-secondary">Editar</button>
                    </div>

                    <div class="flex items-start justify-between gap-4 border-t border-border-subtle pt-4">
                        <div>
                            <h3 class="font-semibold text-text-primary">Evidencia y evaluación</h3>
                            <p class="text-sm text-text-secondary">
                                Tipos: {{ collect($evidenceTypeOptions)->filter(fn ($o) => in_array($o->value, $allowed_evidence_types))->map->label()->join(', ') ?: '—' }}
                            </p>
                            <p class="text-sm text-text-secondary">
                                Máx. {{ $max_files }} archivo(s), {{ $max_file_size_mb }}MB c/u
                                @if ($allowed_file_types) · formatos: {{ collect($allowed_file_types)->map(fn ($e) => ".$e")->join(', ') }}@endif
                            </p>
                            <p class="text-sm text-text-secondary">
                                Peso: {{ $weight_percentage ? $weight_percentage.'%' : 'igual que los demás obligatorios' }}
                                @if ($is_intersemester) · <span class="badge bg-accent-subtle text-accent">Intersemestral</span>@endif
                            </p>
                        </div>
                        <button type="button" wire:click="goToStep(4)" class="btn-text shrink-0 text-text-secondary">Editar</button>
                    </div>

                    <div class="flex items-start justify-between gap-4 border-t border-border-subtle pt-4">
                        <div>
                            <h3 class="font-semibold text-text-primary">Destinatarios</h3>
                            @php
                                $previewMandatory = $resolvedRecipients['included']->where('is_mandatory', true)->count();
                                $previewOptional = $resolvedRecipients['included']->where('is_mandatory', false)->count();
                            @endphp
                            <p class="text-sm text-text-secondary">
                                {{ $resolvedRecipients['included']->count() }} docente(s): {{ $previewMandatory }} obligatorio(s), {{ $previewOptional }} opcional(es).
                                No aplica: {{ $resolvedRecipients['excludedNotApplicable']->count() }}.
                            </p>
                        </div>
                        <button type="button" wire:click="goToStep(5)" class="btn-text shrink-0 text-text-secondary">Editar</button>
                    </div>
                </div>
            </div>

            <div class="mt-6 flex items-center gap-3">
                @if ($step > 1)
                    <button type="button" wire:click="previousStep" class="btn-text text-text-secondary">Atrás</button>
                @endif

                @if ($step < $totalSteps)
                    <button type="button" wire:click="nextStep" class="btn-primary">Siguiente</button>
                @else
                    @if (! $deliverable || $deliverable->status->value === 'draft')
                        <button
                            type="button"
                            wire:click="saveAsDraft"
                            wire:loading.attr="disabled"
                            wire:target="saveAsDraft,save"
                            class="btn-secondary"
                        >
                            <span wire:loading.remove wire:target="saveAsDraft">Guardar como borrador</span>
                            <span wire:loading wire:target="saveAsDraft">Guardando...</span>
                        </button>
                        <button
                            type="button"
                            @click="$dispatch('confirm-modal', {
                                title: 'Publicar entregable',
                                body: 'Vas a publicar este entregable: quedará visible para los docentes destinatarios de inmediato y ya no podrás editarlo libremente, solo hacer ajustes puntuales. ¿Continuar?',
                                confirmLabel: 'Publicar',
                                variant: 'warning',
                                action: () => $wire.save(),
                            })"
                            wire:loading.attr="disabled"
                            wire:target="saveAsDraft,save"
                            class="btn-primary"
                        >
                            <span wire:loading.remove wire:target="save">Publicar</span>
                            <span wire:loading wire:target="save">Publicando...</span>
                        </button>
                    @else
                        <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">Guardar cambios</span>
                            <span wire:loading wire:target="save">Guardando...</span>
                        </button>
                    @endif
                @endif

                <a href="{{ $this->deliverablesIndexUrl() }}" class="btn-text text-text-secondary">Cancelar</a>
            </div>
        </form>
    @endif
</div>
