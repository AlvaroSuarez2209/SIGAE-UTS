<div class="mx-auto max-w-3xl">
    <div class="mb-6 flex items-center justify-between gap-4">
        <div>
            <h1 class="page-title">{{ $deliverable->name }}</h1>
            <p class="text-sm text-text-secondary">
                @if ($deliverable->isCrossCutting())
                    {{ $deliverable->crossCuttingCommitment->name }} (transversal)
                @else
                    {{ $deliverable->activity->component->name }} — {{ $deliverable->activity->name }}
                @endif
            </p>
        </div>
        <a href="{{ $this->deliverablesIndexUrl() }}" class="btn-text text-text-secondary">Volver a Entregables</a>
    </div>

    @if ($locked)
        <div class="mb-6 rounded-md border border-border-subtle bg-status-warning-subtle p-3 text-sm text-status-warning">
            Coordinación ya asignó o cambió los revisores de este entregable — un líder no puede volver a modificarlos aquí.
        </div>
    @endif

    <div class="mb-6">
        <h2 class="mb-2 text-base font-semibold text-text-primary">Revisores</h2>

        @if (count($poolUsers))
            <ul class="mb-3 space-y-2">
                @foreach ($poolUsers as $reviewer)
                    <li class="flex items-center justify-between rounded-md border border-border-subtle p-2">
                        <span>
                            {{ $reviewer->name }}
                            @if ($sharingMode === 'split')
                                <span class="badge bg-neutral-subtle text-text-secondary">{{ $reviewerCounts[$reviewer->id] ?? 0 }} pendiente(s)</span>
                            @endif
                        </span>
                        @if ($canEdit)
                            <button type="button" wire:click="removeReviewer({{ $reviewer->id }})" class="btn-text text-status-error">Quitar</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @else
            <x-empty-state icon="users" title="Sin revisores asignados" description="Este entregable sigue el orden normal: líder, coordinación, administrador." />
        @endif

        @if ($canEdit)
            <div class="mb-4 flex flex-wrap items-end gap-4">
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

            @if (count($candidateTeachers))
                <ul class="mb-4 max-h-56 space-y-1 overflow-y-auto">
                    @foreach ($candidateTeachers as $candidate)
                        <li class="flex items-center justify-between rounded-md border border-border-subtle p-2 text-sm">
                            <span>{{ $candidate->name }}</span>
                            <button type="button" wire:click="addReviewer({{ $candidate->id }})" class="btn-text">Agregar</button>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="mb-4 text-sm text-text-secondary">Ningún docente activo coincide con la búsqueda.</p>
            @endif
        @endif
    </div>

    @if (count($poolUsers) > 1)
        <div class="mb-6">
            <h2 class="mb-2 text-base font-semibold text-text-primary">Reparto</h2>
            <div class="flex items-center gap-4">
                <label class="flex items-center gap-2">
                    <input type="radio" value="shared" @checked($sharingMode === 'shared') @disabled(! $canEdit) wire:click="setSharingMode('shared')">
                    Compartido (cualquiera decide)
                </label>
                <label class="flex items-center gap-2">
                    <input type="radio" value="split" @checked($sharingMode === 'split') @disabled(! $canEdit) wire:click="setSharingMode('split')">
                    Repartido (uno por docente)
                </label>
            </div>

            @if ($sharingMode === 'split' && $canEdit)
                <button type="button" wire:click="distributeEvenly" class="btn-secondary mt-3">Distribuir equitativamente</button>
            @endif
        </div>
    @endif

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Docente</th>
                    <th class="table-header-cell">Revisor</th>
                    <th class="table-header-cell">Estado</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($pendingRecipients as $recipient)
                    <tr class="table-row">
                        <td class="table-cell">{{ $recipient->name }}</td>
                        <td class="table-cell">
                            @if ($sharingMode === 'split' && $canEdit && count($poolUsers) > 0)
                                <select
                                    wire:change="moveRecipient({{ $recipient->id }}, $event.target.value)"
                                    class="field-input w-48"
                                >
                                    <option value="">Sin asignar (cae a la cascada normal)</option>
                                    @foreach ($poolUsers as $reviewer)
                                        @if ($reviewer->id !== $recipient->id)
                                            <option value="{{ $reviewer->id }}" @selected(($recipientReviewerMap[$recipient->id] ?? null) == $reviewer->id)>{{ $reviewer->name }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            @elseif ($sharingMode === 'split')
                                {{ $poolUsers->firstWhere('id', $recipientReviewerMap[$recipient->id] ?? null)?->name ?? 'Sin asignar' }}
                            @else
                                Cualquiera del pool
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">Pendiente</td>
                    </tr>
                @empty
                @endforelse
                @foreach ($decidedRecipients as $recipient)
                    <tr class="table-row">
                        <td class="table-cell">{{ $recipient->name }}</td>
                        <td class="table-cell text-text-secondary">
                            {{ $poolUsers->firstWhere('id', $recipientReviewerMap[$recipient->id] ?? null)?->name ?? '—' }}
                        </td>
                        <td class="table-cell text-text-secondary">Decidida (no se reparte de nuevo)</td>
                    </tr>
                @endforeach
                @if (count($pendingRecipients) === 0 && count($decidedRecipients) === 0)
                    <tr>
                        <td colspan="3">
                            <x-empty-state icon="users" title="Sin destinatarios" description="Este entregable todavía no tiene destinatarios." />
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    @if ($canEdit)
        <div class="mt-6 flex items-center gap-3">
            <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" class="btn-primary">
                <span wire:loading.remove wire:target="save">Guardar</span>
                <span wire:loading wire:target="save">Guardando...</span>
            </button>
        </div>
    @endif
</div>
