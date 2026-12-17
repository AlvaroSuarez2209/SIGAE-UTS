<div class="mx-auto max-w-2xl">
    <h1 class="mb-6 page-title">
        {{ $template ? 'Editar plantilla' : 'Nueva plantilla' }}
    </h1>

    <form wire:submit="save" class="card space-y-4 p-6">
        <div>
            <label class="field-label">Nombre</label>
            <input type="text" wire:model="name" class="field-input">
            @error('name') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Descripción <span class="font-normal text-text-secondary">(opcional)</span></label>
            <textarea wire:model="description" rows="2" class="field-input"></textarea>
            @error('description') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Instrucciones <span class="font-normal text-text-secondary">(opcional)</span></label>
            <textarea wire:model="instructions" rows="3" class="field-input"></textarea>
            @error('instructions') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Criterio de cumplimiento <span class="font-normal text-text-secondary">(opcional)</span></label>
            <textarea wire:model="completion_criteria" rows="2" class="field-input"></textarea>
            @error('completion_criteria') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Enlace de referencia <span class="font-normal text-text-secondary">(opcional)</span></label>
            <p class="field-help">Material adicional, opcional, para entender mejor el entregable.</p>
            <input type="text" wire:model="reference_url" placeholder="https://..." class="field-input">
            @error('reference_url') <p class="field-error">{{ $message }}</p> @enderror
        </div>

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

            @if ($referenceFiles->count() + count($newReferenceFiles) < \App\Models\DeliverableReferenceFile::MAX_FILES)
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

            @error('newReferenceFiles') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Tipo de periodicidad</label>
            <select wire:model="periodicity_type" class="field-input">
                @foreach ($periodicityOptions as $option)
                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                @endforeach
            </select>
            @error('periodicity_type') <p class="field-error">{{ $message }}</p> @enderror
        </div>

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
            @error('allowed_evidence_types') <p class="field-error">{{ $message }}</p> @enderror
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
            @error('allowed_file_types') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div class="grid grid-cols-2 gap-4">
            <div>
                <label class="field-label">Máximo de archivos</label>
                <input type="number" min="1" wire:model="max_files" class="field-input">
                @error('max_files') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="field-label">Tamaño máximo (MB)</label>
                <input type="number" min="1" wire:model="max_file_size_mb" class="field-input">
                @error('max_file_size_mb') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div>
            <label class="field-label">
                Peso porcentual <span class="font-normal text-text-secondary">(opcional; si se deja en blanco, pesa igual que los demás obligatorios)</span>
            </label>
            <input type="number" min="1" max="100" wire:model="weight_percentage" class="field-input">
            @error('weight_percentage') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <p class="field-label mb-2">
                Obligatoriedad por vinculación <span class="font-normal text-text-secondary">(valor por defecto para los entregables creados desde esta plantilla, editable después por cada uno)</span>
            </p>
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

        <div>
            <p class="field-label mb-2">
                Revisores propuestos <span class="font-normal text-text-secondary">(se copian al entregable nuevo al elegir esta plantilla, editable después desde su propia pantalla de Revisores)</span>
            </p>

            @if (count($reviewerPoolUsers))
                <ul class="mb-3 space-y-2">
                    @foreach ($reviewerPoolUsers as $reviewer)
                        <li class="flex items-center justify-between rounded-md border border-border-subtle p-2 text-sm">
                            <span>{{ $reviewer->name }}</span>
                            <button type="button" wire:click="removeReviewerProposal({{ $reviewer->id }})" class="btn-text text-status-error">Quitar</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if (count($reviewerPoolUsers) > 1)
                <div class="mb-3 flex items-center gap-4 text-sm">
                    <label class="flex items-center gap-2">
                        <input type="radio" value="shared" wire:model="reviewerSharingMode">
                        Compartido
                    </label>
                    <label class="flex items-center gap-2">
                        <input type="radio" value="split" wire:model="reviewerSharingMode">
                        Repartido
                    </label>
                </div>
            @endif

            <div class="mb-3 flex flex-wrap items-end gap-4">
                <div class="min-w-[220px] flex-1">
                    <x-search-input wire:model.live.debounce.300ms="reviewerSearch" placeholder="Buscar por nombre..." />
                </div>
                <div>
                    <select wire:model.live="activityFilter" class="field-input mt-0">
                        <option value="">Filtrar por actividad</option>
                        @foreach ($activities as $activity)
                            <option value="{{ $activity->id }}">{{ $activity->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            @if (count($reviewerCandidateTeachers))
                <ul class="max-h-44 space-y-1 overflow-y-auto">
                    @foreach ($reviewerCandidateTeachers as $candidate)
                        <li class="flex items-center justify-between rounded-md border border-border-subtle p-2 text-sm">
                            <span>{{ $candidate->name }}</span>
                            <button type="button" wire:click="addReviewerProposal({{ $candidate->id }})" class="btn-text">Agregar</button>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-text-secondary">Ningún docente activo coincide con la búsqueda.</p>
            @endif
        </div>

        <div class="flex items-center gap-2">
            <input type="checkbox" wire:model="is_intersemester" id="is_intersemester" class="field-checkbox">
            <label for="is_intersemester" class="text-sm text-text-secondary">
                Entrega del intersemestral <span class="font-normal text-text-secondary">(valor por defecto para los entregables creados desde esta plantilla; solo los docentes de 11 meses pueden recibirla)</span>
            </label>
        </div>

        <div class="flex items-center gap-2">
            <input type="checkbox" wire:model="is_active" id="is_active" class="field-checkbox">
            <label for="is_active" class="text-sm text-text-secondary">Activa</label>
        </div>

        <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">Guardar</span>
                <span wire:loading wire:target="save">Guardando...</span>
            </button>
            <a href="{{ $this->templatesIndexUrl() }}" class="btn-text text-text-secondary">Cancelar</a>
        </div>
    </form>
</div>
