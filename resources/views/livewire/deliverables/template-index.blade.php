<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Plantillas de entregables</h1>
        @can('create', \App\Models\DeliverableTemplate::class)
            <a href="{{ route('deliverable-templates.create', ['search' => $search, 'statusFilter' => $statusFilter]) }}" class="btn-primary">
                Nueva plantilla
            </a>
        @endcan
    </div>

    <x-setup-step-notice route="deliverable-templates.index" />

    <p class="section-subtitle">
        Una plantilla es una configuración reutilizable (reglas, tipos de evidencia, criterios) que puedes usar como punto
        de partida al crear varios entregables concretos con fechas distintas.
    </p>

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar plantilla..."
            class="w-full max-w-xs"
        />

        <select wire:model.live="statusFilter" class="field-input mt-0 w-full md:w-auto">
            <option value="">Todos los estados</option>
            <option value="active">Activo</option>
            <option value="inactive">Inactivo</option>
        </select>

        @if ($isLeaderOnly)
            <label class="flex items-center gap-2 text-sm text-text-secondary">
                <input type="checkbox" wire:model.live="onlyMine" class="field-checkbox">
                Solo los míos
            </label>
        @endif
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Nombre</th>
                    <th class="table-header-cell">Periodicidad</th>
                    <th class="table-header-cell">Obligatorio</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell">Creado por</th>
                    <th class="table-header-cell min-w-[240px] text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($templates as $template)
                    <tr wire:key="template-{{ $template->id }}" class="table-row">
                        <td class="table-cell">{{ $template->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $template->periodicity_type->label() }}</td>
                        <td class="table-cell text-text-secondary">{{ $template->is_mandatory ? 'Sí' : 'No' }}</td>
                        <td class="table-cell">
                            <x-active-badge :active="$template->is_active" />
                        </td>
                        <td class="table-cell text-text-secondary">{{ $template->creator?->name ?? '—' }}</td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                @can('update', $template)
                                    <x-icon-button icon="pencil" label="Editar" :href="route('deliverable-templates.edit', [$template, 'search' => $search, 'statusFilter' => $statusFilter])" />
                                    <x-table-toggle-slot>
                                        @if ($template->is_active)
                                            <x-icon-button
                                                icon="power"
                                                label="Desactivar"
                                                @click="$dispatch('confirm-modal', {
                                                    title: 'Desactivar plantilla',
                                                    body: '¿Desactivar la plantilla <strong>{{ e($template->name) }}</strong>? Ya no estará disponible para crear nuevos entregables a partir de ella, pero los entregables ya creados no se ven afectados.',
                                                    confirmLabel: 'Desactivar',
                                                    variant: 'warning',
                                                    action: () => $wire.toggleActive({{ $template->id }}),
                                                })"
                                            />
                                        @else
                                            <x-icon-button icon="power" label="Activar" wire:click="toggleActive({{ $template->id }})" />
                                        @endif
                                    </x-table-toggle-slot>
                                @endcan
                                @can('delete', $template)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $template->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            <x-empty-state icon="document" title="No hay plantillas registradas" description='Usa el botón "Nueva plantilla" para crear la primera.' />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <x-catalog-delete-modal
        :model="$deleting"
        type-label="plantilla"
        :error="$deletionError"
        delete-action="deleteTemplate"
    />
</div>
