<div class="mx-auto max-w-5xl">
    @php
        $deliverable = $evidence->deliverable;
        $isCrossCutting = $deliverable->isCrossCutting();
        $sameDueAndClose = $deliverable->closes_at && $deliverable->due_at->eq($deliverable->closes_at);
        $assignment = $evidence->matchingTeacherAssignment();
        $version = $evidence->currentVersion;
        $lateDays = $deliverable->lateSubmissionDays($version?->submitted_at);

        // Mismo mapeo de tono que <x-status-badge> (ver status-badge.blade.php)
        // — ajustes al rediseño visual, punto 5: la franja de estado ahora
        // usa el mismo color por estado que ya usa la insignia, en vez de un
        // gris neutro siempre igual.
        $statusTones = [
            'neutral' => 'bg-surface-muted text-text-secondary',
            'secondary' => 'bg-surface-muted text-secondary',
            'primary' => 'bg-brand-primary-subtle text-brand-primary-dark',
            'warning' => 'bg-status-warning-subtle text-status-warning',
            'success' => 'bg-status-success-subtle text-status-success',
            'error' => 'bg-status-error-subtle text-status-error',
            'accent' => 'bg-accent-subtle text-accent',
        ];
        $statusToneClasses = $statusTones[$evidence->status->color()] ?? $statusTones['neutral'];

        // Prompt 5 (revisores asignados y reparto), RF21: "el docente que
        // entrega ve quién lo revisa" — reviewersFor() ya resuelve esto
        // completo (revisor asignado si lo hay, si no la cascada normal de
        // líder/coordinación/administrador), así que esto funciona igual
        // con o sin revisor asignado.
        $reviewerNames = \App\Services\Reviews\ReviewerResolver::reviewersFor($evidence)->pluck('name')->join(', ');
    @endphp

    {{--
        Ajustes al rediseño visual, punto 1: "Volver" pasa a botón
        secundario con ícono, en la esquina superior derecha en escritorio
        y encima del título en pantalla estrecha — mismo truco order-N/
        lg:order-none que el resto del layout.
    --}}
    <div class="mb-2 flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
        <div class="order-2 flex flex-wrap items-center gap-3 lg:order-none">
            <h1 class="page-title">{{ $deliverable->name }}</h1>
            <x-status-badge :status="$evidence->status" class="text-sm" />
        </div>
        <a href="{{ $this->myDeliverablesIndexUrl() }}" class="btn-secondary order-1 w-fit lg:order-none">
            <x-icon name="chevron-left" class="h-4 w-4" />
            Volver
        </a>
    </div>

    {{--
        Ajustes al rediseño visual, punto 3: dos grupos (Contexto,
        Etiquetas) con más separación entre grupos (gap-x-6) que dentro de
        cada uno (gap-x-3), en tamaño de párrafo (text-base).
    --}}
    <div class="mb-6 flex flex-wrap items-center gap-x-6 gap-y-2 text-base text-text-secondary">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            @if ($assignment)
                <span>{{ $assignment->programUnit->name }}</span>
                <span>·</span>
            @endif
            <span>{{ $deliverable->academicPeriod->name }}</span>
            <span>·</span>
            @if ($isCrossCutting)
                <span>Transversal: {{ $deliverable->crossCuttingCommitment->name }}</span>
            @else
                <span>{{ $deliverable->activity->component->name }}</span>
                <span>·</span>
                <span>{{ $deliverable->activity->name }}</span>
            @endif
            @if ($reviewerNames !== '')
                <span>·</span>
                <span>Revisa: {{ $reviewerNames }}</span>
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            @if ($evidence->isMandatoryForRecipient())
                <span class="badge bg-status-warning-subtle text-sm text-status-warning">
                    Obligatoria{{ $deliverable->weight_percentage !== null ? ' ('.$deliverable->weight_percentage.'%)' : '' }}
                </span>
            @endif
            @if ($deliverable->is_intersemester)
                <span class="badge bg-accent-subtle text-sm text-accent">Intersemestral</span>
            @endif
            <span class="inline-flex items-center gap-1">
                <x-icon name="calendar" class="h-4 w-4 shrink-0" />
                @if ($sameDueAndClose)
                    Límite y cierre: {{ $deliverable->due_at->toReadable() }}
                @else
                    Límite: {{ $deliverable->due_at->toReadable() }}
                    @if ($deliverable->closes_at)
                        · Cierre: {{ $deliverable->closes_at->toReadable() }}
                    @endif
                @endif
            </span>
            @if ($version?->submitted_at)
                <span class="inline-flex items-center gap-1">
                    <x-icon name="send" class="h-4 w-4 shrink-0" />
                    Enviado: {{ $version->submitted_at->toReadable() }}
                    @if ($lateDays !== null)
                        <span class="font-medium text-status-warning">({{ $lateDays }} {{ $lateDays === 1 ? 'día' : 'días' }} tarde)</span>
                    @endif
                </span>
            @endif
        </div>
    </div>

    {{--
        Ajustes al rediseño visual, punto 5: recuadro con color por
        estado (mismo tono que la insignia), ícono, y tamaño de párrafo —
        ya no texto suelto sobre un gris neutro siempre igual.
    --}}
    <div class="mb-6 flex items-center gap-2 rounded-md p-4 text-base {{ $statusToneClasses }}">
        <x-icon :name="$evidence->status->icon()" class="h-4 w-4 shrink-0" />
        {{ $this->statusMessage() }}
    </div>

    {{--
        Segunda revisión de la directora, punto 4: una evidencia en
        "Requiere ajustes" debe decir qué corregir, quién lo pidió y
        cuándo, sin depender de que el historial de versiones tenga una
        versión enviada. $evidence->reviews ya viene ordenado del más
        reciente al más antiguo (latest('decided_at')).
    --}}
    @if ($evidence->status === \App\Enums\EvidenceStatus::NeedsAdjustment)
        @php
            $returnReview = $evidence->reviews->firstWhere('decision', \App\Enums\ReviewDecision::Returned);
        @endphp
        <div class="card mb-6 p-5">
            <h2 class="form-section-title mb-2">Motivo de la devolución</h2>
            @if ($returnReview)
                <p class="mb-2 text-sm text-text-secondary">
                    Devuelta por {{ $returnReview->reviewer->name }} · {{ $returnReview->decided_at->toReadable() }}
                </p>
                @forelse ($returnReview->observations as $observation)
                    <p class="text-base text-text-primary">{{ $observation->body }}</p>
                @empty
                    <p class="text-base text-text-secondary">El revisor no escribió observaciones.</p>
                @endforelse
            @else
                <p class="text-base text-text-secondary">
                    No hay un registro de revisión asociado a esta devolución. Consulta con tu líder qué debes corregir.
                </p>
            @endif
        </div>
    @endif

    <x-flash-message />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">
        {{-- Columna principal: Instrucciones, Tu entrega, Versiones anteriores. --}}
        <div class="contents lg:flex lg:flex-col lg:col-span-2 lg:gap-6">
            @if ($deliverable->description || $deliverable->instructions || $deliverable->completion_criteria)
                <div class="order-4 lg:order-none">
                    <div class="card space-y-4 p-4">
                        @if ($deliverable->description)
                            <div>
                                <h2 class="form-section-title mb-1">Descripción</h2>
                                <x-formatted-text :text="$deliverable->description" />
                            </div>
                        @endif
                        @if ($deliverable->instructions)
                            <div>
                                <h2 class="form-section-title mb-1">Instrucciones</h2>
                                <x-formatted-text :text="$deliverable->instructions" />
                            </div>
                        @endif
                        @if ($deliverable->completion_criteria)
                            <div>
                                <h2 class="form-section-title mb-1">Criterio de cumplimiento</h2>
                                <x-formatted-text :text="$deliverable->completion_criteria" />
                            </div>
                        @endif
                    </div>
                </div>
            @endif

            <div class="order-3 lg:order-none">
                <div class="card space-y-4 p-6">
                    <h2 class="form-section-title">Tu entrega</h2>

                    @if ($evidence->status->isEditable() && ! $this->blockedByClosingDate())
                        @if (in_array('text', $allowed))
                            <div>
                                <label for="description" class="field-label">Texto de la evidencia</label>
                                <textarea id="description" wire:model="description" rows="5" class="field-input" aria-invalid="{{ $errors->has('description') ? 'true' : 'false' }}" aria-describedby="description-error"></textarea>
                                <x-field-error field="description" />
                            </div>
                        @endif

                        @if (in_array('file', $allowed))
                            @php
                                // draftVersionOrNull(), no currentVersion a secas: tras una
                                // reapertura, currentVersion sigue siendo la versión YA
                                // enviada/revisada hasta la primera edición real — ver
                                // Evidence::draftVersionOrNull() y el mismo criterio en
                                // EvidenceWorkspace::saveDraft()/removeFile().
                                $draftVersion = $evidence->draftVersionOrNull();
                                $currentFiles = $draftVersion?->files ?? collect();
                                $draftFileCount = $currentFiles->count();
                            @endphp
                            <div>
                                <label class="field-label">
                                    Archivos
                                    <span class="field-help inline">{{ $deliverable->fileConstraintsLabel }}</span>
                                </label>

                                @if ($currentFiles->isNotEmpty())
                                    <ul class="mt-2 space-y-1">
                                        @foreach ($currentFiles as $file)
                                            <x-evidence-file-row :file="$file" :removable="true" :available="$file->existsOnDisk()" />
                                        @endforeach
                                    </ul>
                                @endif

                                @if ($draftFileCount < $deliverable->max_files)
                                    <x-file-dropzone wire-model="newFiles" :multiple="true" class="mt-2" />

                                    @if (! empty($newFiles))
                                        <ul class="mt-2 space-y-1">
                                            @foreach ($newFiles as $index => $file)
                                                <li class="flex items-center justify-between gap-3 rounded-md border border-border-subtle px-3 py-2">
                                                    <div class="flex min-w-0 items-center gap-2">
                                                        <x-icon name="paperclip" class="h-4 w-4 shrink-0 text-text-secondary" />
                                                        <span class="truncate text-base text-text-primary">{{ $file->getClientOriginalName() }}</span>
                                                        <span class="shrink-0 text-sm text-text-secondary">({{ $this->formatFileSize($file->getSize()) }})</span>
                                                    </div>
                                                    <div class="flex shrink-0 items-center gap-3">
                                                        <button
                                                            type="button"
                                                            wire:click="removeNewFile({{ $index }})"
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
                                @else
                                    <p class="field-help">
                                        Ya alcanzaste el máximo de {{ $deliverable->max_files }} archivo(s) permitido(s). Quita el actual para poder subir uno nuevo.
                                    </p>
                                @endif
                                <x-field-error field="newFiles" />
                                <x-field-error field="newFiles.*" />
                            </div>
                        @endif

                        @if (in_array('link', $allowed))
                            <div>
                                <label class="field-label">Enlaces</label>

                                @if ($evidence->currentVersion && $evidence->currentVersion->links->isNotEmpty())
                                    <ul class="mt-2 space-y-1">
                                        @foreach ($evidence->currentVersion->links as $link)
                                            <x-evidence-link-row :link="$link" :removable="true" />
                                        @endforeach
                                    </ul>
                                @endif

                                <div class="mt-2 flex gap-2">
                                    <label for="newLinkUrl" class="sr-only">URL del enlace</label>
                                    <input type="url" id="newLinkUrl" wire:model="newLinkUrl" placeholder="https://..." class="field-input mt-0" aria-invalid="{{ $errors->has('newLinkUrl') ? 'true' : 'false' }}" aria-describedby="newLinkUrl-error">
                                    <label for="newLinkLabel" class="sr-only">Etiqueta del enlace (opcional)</label>
                                    <input type="text" id="newLinkLabel" wire:model="newLinkLabel" placeholder="Etiqueta (opcional)" class="field-input mt-0 w-48" aria-invalid="{{ $errors->has('newLinkLabel') ? 'true' : 'false' }}" aria-describedby="newLinkLabel-error">
                                    <button
                                        type="button"
                                        wire:click="addLink"
                                        wire:loading.attr="disabled"
                                        wire:target="addLink"
                                        class="btn-secondary whitespace-nowrap"
                                    >
                                        <span wire:loading.remove wire:target="addLink">Agregar</span>
                                        <span wire:loading wire:target="addLink">Agregando...</span>
                                    </button>
                                </div>
                                <x-field-error field="newLinkUrl" />
                                <x-field-error field="newLinkLabel" />
                            </div>
                        @endif

                        <div>
                            <label for="submissionComment" class="field-label">
                                Comentario <span class="font-normal text-text-secondary">(opcional, máx. 2000 caracteres)</span>
                            </label>
                            <textarea id="submissionComment" wire:model="submissionComment" rows="3" maxlength="2000" class="field-input" aria-invalid="{{ $errors->has('submissionComment') ? 'true' : 'false' }}" aria-describedby="submissionComment-error"></textarea>
                            <x-field-error field="submissionComment" />
                        </div>

                        @if ($submissionError)
                            <div class="flex items-center gap-2 rounded-md bg-status-error-subtle p-3 text-sm text-status-error">
                                <x-icon name="alert-circle" class="h-4 w-4 shrink-0" />
                                {{ $submissionError }}
                            </div>
                        @endif

                        <div class="flex items-center gap-3 pt-2">
                            <button
                                type="button"
                                wire:click="saveDraft"
                                wire:loading.attr="disabled"
                                wire:target="saveDraft,submit"
                                class="btn-secondary"
                            >
                                <span wire:loading.remove wire:target="saveDraft">Guardar borrador</span>
                                <span wire:loading wire:target="saveDraft">Guardando...</span>
                            </button>
                            <button
                                type="button"
                                class="btn-primary"
                                @click="$dispatch('confirm-modal', {
                                    title: 'Enviar evidencia',
                                    body: '¿Confirmas el envío? Una vez enviado no podrás editar esta evidencia directamente.',
                                    confirmLabel: 'Enviar evidencia',
                                    variant: 'primary',
                                    action: () => $wire.submit(),
                                })"
                                wire:loading.attr="disabled"
                                wire:target="saveDraft,submit"
                            >
                                <span wire:loading.remove wire:target="submit">Enviar evidencia</span>
                                <span wire:loading wire:target="submit">Enviando...</span>
                            </button>
                        </div>
                    @else
                        @php
                            $readOnlyVersion = $evidence->currentVersion;
                            $readOnlyFiles = $readOnlyVersion?->files ?? collect();
                            $readOnlyLinks = $readOnlyVersion?->links ?? collect();
                        @endphp

                        @if ($readOnlyVersion?->description)
                            <p class="whitespace-pre-line text-base text-text-primary">{{ $readOnlyVersion->description }}</p>
                        @endif

                        @if ($readOnlyFiles->isNotEmpty())
                            <ul class="space-y-1">
                                @foreach ($readOnlyFiles as $file)
                                    <x-evidence-file-row :file="$file" :available="$file->existsOnDisk()" />
                                @endforeach
                            </ul>
                        @endif

                        @if ($readOnlyLinks->isNotEmpty())
                            <ul class="space-y-1">
                                @foreach ($readOnlyLinks as $link)
                                    <x-evidence-link-row :link="$link" />
                                @endforeach
                            </ul>
                        @endif

                        @if ($readOnlyVersion?->submission_comment)
                            <p class="text-base text-text-secondary">
                                <span class="font-medium text-text-primary">Comentario:</span> {{ $readOnlyVersion->submission_comment }}
                            </p>
                        @endif

                        @if (! $readOnlyVersion?->description && $readOnlyFiles->isEmpty() && $readOnlyLinks->isEmpty() && ! $readOnlyVersion?->submission_comment)
                            <p class="text-sm text-text-secondary">Esta entrega no tiene contenido adjunto.</p>
                        @endif
                    @endif
                </div>
            </div>

            @if ($evidence->versions->contains(fn ($v) => $v->submitted_at !== null))
                <div class="order-6 lg:order-none">
                    <div class="card p-6">
                        <h2 class="form-section-title mb-3">Versiones anteriores</h2>
                        <x-evidence-version-history :evidence="$evidence" />
                    </div>
                </div>
            @endif
        </div>

        {{-- Columna lateral: Material de referencia, Otras acciones. --}}
        <div class="contents lg:flex lg:flex-col lg:col-span-1 lg:gap-6">
            @if ($deliverable->reference_url || $referenceFiles->isNotEmpty())
                <div class="order-5 lg:order-none">
                    <x-reference-material-card :deliverable="$deliverable" :referenceFiles="$referenceFiles" />
                </div>
            @endif

            @php $isSelfExemption = auth()->id() === $evidence->user_id; @endphp

            @if ($evidence->status->value === 'exempt')
                <div class="order-7 lg:order-none">
                    {{-- Visible para cualquiera que pueda ver esta página (docente, líder
                         y Coordinación/Administrador) — antes la razón no se le
                         mostraba a nadie, ni siquiera a quien quedó exento. --}}
                    <div class="card space-y-4 p-6">
                        <h2 class="form-section-title">Exención activa</h2>
                        <p class="text-base text-text-secondary">
                            Esta evidencia está marcada como exenta.
                            {{ $isSelfExemption ? 'No puedes editarla ni enviarla' : 'El docente no puede editarla ni enviarla' }}
                            mientras la exención esté activa.
                        </p>
                        <div>
                            <span class="field-label">Motivo</span>
                            <p class="text-base text-text-primary">{{ $evidence->exemption_reason ?? '—' }}</p>
                        </div>

                        {{--
                            RF19/RF20: exclusivo de Administración/Coordinación
                            (nunca sobre su propia evidencia, ver
                            EvidencePolicy::removeExemption()) — el docente
                            dueño ya no puede quitar su propia exención.
                        --}}
                        @can('removeExemption', $evidence)
                            <div>
                                <label for="removeExemptionReason" class="field-label">
                                    Motivo de la reversión <span class="font-normal text-text-secondary">(obligatorio)</span>
                                </label>
                                <textarea id="removeExemptionReason" wire:model="removeExemptionReason" rows="2" class="field-input" placeholder="Explica por qué se revierte esta exención." aria-invalid="{{ $errors->has('removeExemptionReason') ? 'true' : 'false' }}"></textarea>
                                <x-field-error field="removeExemptionReason" />
                            </div>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$dispatch('confirm-modal', {
                                    title: 'Quitar exención',
                                    body: '¿Quitar la exención de esta evidencia? Volverá a Pendiente o, si la fecha límite ya pasó, a Vencida.',
                                    confirmLabel: 'Quitar exención',
                                    variant: 'warning',
                                    action: () => $wire.removeExemption(),
                                })"
                                wire:loading.attr="disabled"
                                wire:target="removeExemption"
                            >
                                <span wire:loading.remove wire:target="removeExemption">Quitar exención</span>
                                <span wire:loading wire:target="removeExemption">Quitando...</span>
                            </button>
                        @endcan
                    </div>
                </div>
            @elseif ($pendingExemptionRequest)
                <div class="order-7 lg:order-none">
                    {{--
                        RF4: el estado de la evidencia no cambia mientras la
                        solicitud está pendiente — sigue obligado a entregar
                        (RF2), visible para el docente, su líder y
                        Coordinación/Administrador por igual.
                    --}}
                    <div class="card space-y-4 p-6">
                        <h2 class="form-section-title">Solicitud de exención pendiente</h2>
                        <p class="text-base text-text-secondary">
                            Tu solicitud será revisada. Mientras se aprueba, sigues obligado a entregar.
                        </p>
                        <div>
                            <span class="field-label">Motivo</span>
                            <p class="text-base text-text-primary">{{ $pendingExemptionRequest->reason->label() }}</p>
                        </div>
                        <div>
                            <span class="field-label">Justificación</span>
                            <p class="text-base text-text-primary">{{ $pendingExemptionRequest->justification }}</p>
                        </div>
                        @can('view', $pendingExemptionRequest)
                            @if ($pendingExemptionRequest->hasSupport())
                                <div>
                                    <span class="field-label">Soporte</span>
                                    <p><a href="{{ route('exemption-requests.support-download', $pendingExemptionRequest) }}" class="btn-text">{{ $pendingExemptionRequest->support_original_name }}</a></p>
                                </div>
                            @endif
                        @endcan
                        <p class="text-sm text-text-secondary">Solicitada el {{ $pendingExemptionRequest->created_at->toReadable() }}.</p>

                        @can('withdrawExemptionRequest', $evidence)
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$dispatch('confirm-modal', {
                                    title: 'Retirar solicitud',
                                    body: '¿Retirar tu solicitud de exención? Puedes volver a solicitarla más adelante.',
                                    confirmLabel: 'Retirar solicitud',
                                    variant: 'warning',
                                    action: () => $wire.withdrawExemptionRequest(),
                                })"
                                wire:loading.attr="disabled"
                                wire:target="withdrawExemptionRequest"
                            >
                                <span wire:loading.remove wire:target="withdrawExemptionRequest">Retirar solicitud</span>
                                <span wire:loading wire:target="withdrawExemptionRequest">Retirando...</span>
                            </button>
                        @endcan
                    </div>
                </div>
            @elseif (auth()->user()->can('markExempt', $evidence))
                {{--
                    Ajustes al rediseño visual, punto 6: pasa de tarjeta
                    siempre visible a sección plegada, cerrada por
                    defecto — el texto y el formulario quedan dentro. El
                    botón de exentar pasa de btn-warning (relleno ámbar) a
                    btn-secondary (contorno): sigue siendo una acción
                    disponible, no una advertencia activa. Solo llega aquí
                    Administración/Coordinación eximiendo a OTRO docente
                    (RF20) — el dueño nunca pasa este @can desde el prompt 3.
                --}}
                <div class="order-7 lg:order-none">
                    <x-disclosure summary="¿El docente no puede realizar esta entrega?">
                        <div class="space-y-4">
                            <p class="text-base text-text-secondary">
                                Eximir a este docente de este entregable: deja de estar obligado a enviarlo y ya no cuenta en su % de avance.
                            </p>
                            <div>
                                <label for="exemptionJustification" class="field-label">
                                    Justificación <span class="font-normal text-text-secondary">(obligatoria)</span>
                                </label>
                                <textarea id="exemptionJustification" wire:model="exemptionJustification" rows="3" class="field-input" placeholder="Explica por qué el docente no puede realizar esta entrega." aria-invalid="{{ $errors->has('exemptionJustification') ? 'true' : 'false' }}" aria-describedby="exemptionJustification-error"></textarea>
                                <x-field-error field="exemptionJustification" />
                            </div>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$dispatch('confirm-modal', {
                                    title: 'Marcar evidencia como exenta',
                                    body: '¿Marcar esta evidencia como exenta? El docente ya no tendrá que enviarla y dejará de contar en su porcentaje de avance. Esta acción quedará registrada en la auditoría.',
                                    confirmLabel: 'Marcar como exento',
                                    variant: 'warning',
                                    action: () => $wire.markExempt(),
                                })"
                                wire:loading.attr="disabled"
                                wire:target="markExempt"
                            >
                                <span wire:loading.remove wire:target="markExempt" class="inline-flex items-center gap-2">
                                    <x-icon name="shield-check" class="h-4 w-4" />
                                    Marcar como exento
                                </span>
                                <span wire:loading wire:target="markExempt">Marcando...</span>
                            </button>
                        </div>
                    </x-disclosure>
                </div>
            @elseif (auth()->user()->can('requestExemption', $evidence))
                {{--
                    RF1-RF3: el docente dueño pide la exención — ya no se
                    marca a sí mismo de un clic (prompt 3).
                --}}
                <div class="order-7 lg:order-none">
                    <x-disclosure summary="¿No puedes realizar esta entrega?">
                        <div class="space-y-4">
                            @if ($latestResolvedExemptionRequest && $latestResolvedExemptionRequest->status->value === 'rejected')
                                <div class="rounded-md bg-status-warning-subtle p-3 text-sm text-status-warning">
                                    <p class="font-semibold">Tu solicitud anterior fue rechazada.</p>
                                    <p>{{ $latestResolvedExemptionRequest->decision_observation }}</p>
                                </div>
                            @endif
                            <p class="text-base text-text-secondary">
                                Si no puedes realizar esta entrega, explica el motivo. Tu solicitud será revisada. Mientras se aprueba, sigues obligado a entregar.
                            </p>
                            <div>
                                <label for="requestReason" class="field-label">Motivo</label>
                                <select id="requestReason" wire:model="requestReason" class="field-input" aria-invalid="{{ $errors->has('requestReason') ? 'true' : 'false' }}">
                                    <option value="">Selecciona un motivo</option>
                                    @foreach ($exemptionReasons as $reasonOption)
                                        <option value="{{ $reasonOption->value }}">{{ $reasonOption->label() }}</option>
                                    @endforeach
                                </select>
                                <x-field-error field="requestReason" />
                            </div>
                            <div>
                                <label for="requestJustification" class="field-label">
                                    Justificación <span class="font-normal text-text-secondary">(obligatoria)</span>
                                </label>
                                <textarea id="requestJustification" wire:model="requestJustification" rows="3" class="field-input" placeholder="Explica por qué no puedes realizar esta entrega." aria-invalid="{{ $errors->has('requestJustification') ? 'true' : 'false' }}"></textarea>
                                <x-field-error field="requestJustification" />
                            </div>
                            <div>
                                <label for="requestSupportFile" class="field-label">
                                    Soporte
                                    <span class="font-normal text-text-secondary">
                                        ({{ in_array($requestReason, ['masters_student', 'doctoral_student'], true) ? 'obligatorio para este motivo' : 'opcional' }})
                                    </span>
                                </label>
                                <input type="file" id="requestSupportFile" wire:model="requestSupportFile" class="field-input" aria-invalid="{{ $errors->has('requestSupportFile') ? 'true' : 'false' }}" />
                                <x-field-error field="requestSupportFile" />
                            </div>
                            <button
                                type="button"
                                class="btn-secondary"
                                @click="$dispatch('confirm-modal', {
                                    title: 'Solicitar exención',
                                    body: '¿Solicitar la exención de este entregable? Tu solicitud será revisada; mientras se aprueba, sigues obligado a entregar.',
                                    confirmLabel: 'Solicitar exención',
                                    variant: 'warning',
                                    action: () => $wire.requestExemption(),
                                })"
                                wire:loading.attr="disabled"
                                wire:target="requestExemption"
                            >
                                <span wire:loading.remove wire:target="requestExemption" class="inline-flex items-center gap-2">
                                    <x-icon name="shield-check" class="h-4 w-4" />
                                    Solicitar exención
                                </span>
                                <span wire:loading wire:target="requestExemption">Enviando...</span>
                            </button>
                        </div>
                    </x-disclosure>
                </div>
            @elseif ($canManageExemptionByRole)
                <div class="order-7 lg:order-none">
                    {{-- Tiene el rol para eximir (dueño, Administrador o Coordinación)
                         pero el estado actual no lo permite. --}}
                    <div class="card space-y-2 p-6">
                        <h2 class="form-section-title">Exención</h2>
                        <p class="text-sm text-text-secondary">
                            {{ $isSelfExemption ? 'No puedes solicitar la exención en este momento.' : 'No se puede eximir esta evidencia en este momento.' }}
                        </p>
                        <x-disclosure summary="Por qué">
                            @if ($isSelfExemption)
                                No puedes solicitar la exención mientras esta evidencia esté Enviada o Aprobada, ni si ya tienes una solicitud pendiente. Esta evidencia está en estado "{{ $evidence->status->label() }}" — si ya la enviaste, espera a que tu líder la revise o la devuelva primero; si ya fue aprobada, no se puede eximir.
                            @else
                                No se puede eximir una evidencia Enviada o Aprobada. Esta evidencia está en estado "{{ $evidence->status->label() }}" — si ya fue enviada, debe devolverse primero; si ya fue aprobada, no se puede eximir.
                            @endif
                        </x-disclosure>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
