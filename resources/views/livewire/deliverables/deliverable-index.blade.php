<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Entregables</h1>
        @can('create', \App\Models\Deliverable::class)
            <a href="{{ route('deliverables.create', ['periodFilter' => $periodFilter ?? '']) }}" class="btn-primary">
                Nuevo entregable
            </a>
        @endcan
    </div>

    <x-setup-step-notice route="deliverables.index" />

    <p class="section-subtitle">
        Un entregable puede estar ligado a una actividad de la distribución o ser un compromiso transversal, sin depender de ninguna actividad.
    </p>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-4">
        <select wire:model.live="periodFilter" class="field-input mt-0 w-full md:w-auto">
            <option value="">Todos los periodos</option>
            @foreach ($periods as $period)
                <option value="{{ $period->id }}">{{ $period->name }} ({{ $period->status->label() }})</option>
            @endforeach
        </select>

        @if ($isLeaderOnly)
            <label class="flex items-center gap-2 text-sm text-text-secondary">
                <input type="checkbox" wire:model.live="onlyMine" class="field-checkbox">
                Solo los míos
            </label>
        @endif

        @if (count($selectedIds))
            {{-- Prompt 5 (revisores asignados y reparto), RF8: "en uno o
                 varios entregables a la vez" — aplica el mismo pool y modo
                 a todos los seleccionados (ver DeliverableReviewersBulk). --}}
            <a href="{{ $this->bulkAssignReviewersUrl() }}" class="btn-secondary">
                Asignar revisores a {{ count($selectedIds) }} entregable(s)
            </a>
        @endif
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell"></th>
                    <th class="table-header-cell">Nombre</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell">Ámbito</th>
                    <th class="table-header-cell">Obligatorios/Opcionales</th>
                    <th class="table-header-cell">Fecha límite</th>
                    <th class="table-header-cell text-right">Destinatarios</th>
                    <th class="table-header-cell text-right">Revisores</th>
                    <th class="table-header-cell">Creado por</th>
                    <th class="table-header-cell text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($deliverables as $deliverable)
                    <tr wire:key="deliverable-{{ $deliverable->id }}" class="table-row">
                        <td class="table-cell">
                            @can('assignReviewers', $deliverable)
                                <input type="checkbox" wire:model.live="selectedIds" value="{{ $deliverable->id }}" class="field-checkbox">
                            @endcan
                        </td>
                        <td class="table-cell">
                            {{ $deliverable->name }}
                            @if ($deliverable->is_intersemester)
                                <span class="badge bg-accent-subtle text-accent">Intersemestral</span>
                            @endif
                        </td>
                        <td class="table-cell"><x-status-badge :status="$deliverable->status" /></td>
                        <td class="table-cell text-text-secondary">
                            @if ($deliverable->isCrossCutting())
                                <span class="badge bg-category-subtle text-category">
                                    <x-icon name="link" class="h-3.5 w-3.5" />
                                    Transversal
                                </span>
                                {{ $deliverable->crossCuttingCommitment->name }}
                            @else
                                {{ $deliverable->activity->component->name }} — {{ $deliverable->activity->name }}
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">
                            {{ $deliverable->recipients->where('pivot.is_mandatory', true)->count() }}/{{ $deliverable->recipients->where('pivot.is_mandatory', false)->count() }}
                        </td>
                        <td class="table-cell text-text-secondary">{{ $deliverable->due_at->toReadable() }}</td>
                        <td class="table-cell text-right">
                            <a href="{{ route('deliverables.recipients', [$deliverable, 'periodFilter' => $periodFilter ?? '']) }}" class="btn-text text-text-secondary">
                                {{ $deliverable->recipients->count() }}
                            </a>
                        </td>
                        <td class="table-cell text-right">
                            <a href="{{ route('deliverables.reviewers', [$deliverable, 'periodFilter' => $periodFilter ?? '']) }}" class="btn-text text-text-secondary">
                                {{ $deliverable->reviewer_sharing_mode === null ? 'Sin asignar' : $deliverable->reviewers->count() }}
                            </a>
                        </td>
                        <td class="table-cell text-text-secondary">{{ $deliverable->creator?->name ?? '—' }}</td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                @can('update', $deliverable)
                                    <x-icon-button icon="pencil" label="Editar" :href="route('deliverables.edit', [$deliverable, 'periodFilter' => $periodFilter ?? ''])" />
                                @else
                                    <x-icon-button icon="eye" label="Ver" :href="route('deliverables.recipients', [$deliverable, 'periodFilter' => $periodFilter ?? ''])" />
                                @endcan
                                @can('delete', $deliverable)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $deliverable->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10">
                            @if ($noVigenteLeadership)
                                <x-empty-state icon="shield-check" title="No tienes un liderazgo vigente" description="Contacta al administrador para que te asigne un liderazgo vigente sobre un programa o actividad." />
                            @else
                                <x-empty-state icon="document" title="No hay entregables registrados" description='Usa el botón "Nuevo entregable" para crear el primero.' />
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $deliverables->links() }}
    </div>

    <x-catalog-delete-modal
        :model="$deleting"
        type-label="entregable"
        :blockers="$deletionBlockers"
        :error="$deletionError"
        delete-action="deleteDeliverable"
    />
</div>
