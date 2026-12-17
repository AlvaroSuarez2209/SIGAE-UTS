<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Actividades</h1>
        <button type="button" wire:click="openCreate" class="btn-primary">
            Nueva
        </button>
    </div>

    <x-setup-step-notice route="catalogs.activities" />

    <x-flash-message />

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar actividad..."
            class="w-full max-w-xs"
        />

        <select wire:model.live="statusFilter" class="field-input mt-0 w-full md:w-auto">
            <option value="">Todos los estados</option>
            <option value="active">Activo</option>
            <option value="inactive">Inactivo</option>
        </select>
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Nombre</th>
                    <th class="table-header-cell">Componente</th>
                    <th class="table-header-cell">Subcomponente</th>
                    <th class="table-header-cell">Descripción</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell min-w-[240px] text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($activities as $activity)
                    <tr wire:key="activity-{{ $activity->id }}" class="table-row">
                        <td class="table-cell">{{ $activity->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $activity->component->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $activity->subcomponent?->name ?? '—' }}</td>
                        <td class="table-cell max-w-xs text-text-secondary" @if ($activity->description) title="{{ $activity->description }}" @endif>
                            <span class="line-clamp-2">{{ $activity->description ?: '—' }}</span>
                        </td>
                        <td class="table-cell">
                            <x-active-badge :active="$activity->is_active" />
                        </td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                <x-icon-button icon="pencil" label="Editar" wire:click="openEdit({{ $activity->id }})" />
                                <x-table-toggle-slot>
                                    @if ($activity->is_active)
                                        <x-icon-button
                                            icon="power"
                                            label="Desactivar"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Desactivar actividad',
                                                body: '¿Desactivar la actividad <strong>{{ e($activity->name) }}</strong>? Ya no estará disponible para nuevas asignaciones o entregables, pero las asignaciones y entregables ya creados no se ven afectados.',
                                                confirmLabel: 'Desactivar',
                                                variant: 'warning',
                                                action: () => $wire.toggleActive({{ $activity->id }}),
                                            })"
                                        />
                                    @else
                                        <x-icon-button icon="power" label="Activar" wire:click="toggleActive({{ $activity->id }})" />
                                    @endif
                                </x-table-toggle-slot>
                                @can('delete', $activity)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $activity->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            @if (filled($search))
                                <x-empty-state icon="document" title="Sin resultados para esta búsqueda" description="Prueba con otro término o revisa los filtros." />
                            @else
                                <x-empty-state icon="document" title="No hay actividades registradas" description='Usa el botón "Nueva" para crear la primera.' />
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $activities->links() }}
    </div>

    @if ($showModal)
        <div
            class="fixed inset-0 z-10 flex items-center justify-center bg-text-primary/40 px-4"
            x-on:keydown.escape.window="$wire.closeModal()"
            role="dialog"
            aria-modal="true"
            aria-labelledby="activity-modal-title"
        >
            <div class="card w-full {{ $editing ? 'max-w-md' : 'max-w-lg' }} max-h-[90vh] overflow-y-auto p-6 shadow-lg">
                <h2 id="activity-modal-title" class="mb-4 text-base font-semibold text-text-primary">
                    {{ $editing ? 'Editar actividad' : 'Nueva actividad' }}
                </h2>

                <form wire:submit="save" class="space-y-4">
                    <div>
                        <label class="field-label">Componente</label>
                        <select wire:model.live="component_id" class="field-input">
                            <option value="">Selecciona un componente</option>
                            @foreach ($components as $component)
                                <option value="{{ $component->id }}">{{ $component->name }}</option>
                            @endforeach
                        </select>
                        @error('component_id') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="field-label">
                            Subcomponente <span class="font-normal text-text-secondary">(opcional)</span>
                        </label>
                        <select wire:model.live="subcomponent_id" class="field-input" @if (! $component_id) disabled @endif>
                            <option value="">Sin subcomponente</option>
                            @foreach ($availableSubcomponents as $subcomponent)
                                <option value="{{ $subcomponent->id }}">{{ $subcomponent->name }}</option>
                            @endforeach
                        </select>
                        @error('subcomponent_id') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    @if ($editing)
                        <div>
                            <label class="field-label">Nombre</label>
                            <input type="text" wire:model="name" class="field-input">
                            @error('name') <p class="field-error">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="field-label">
                                Descripción <span class="font-normal text-text-secondary">(opcional)</span>
                            </label>
                            <textarea wire:model="description" rows="2" class="field-input"></textarea>
                            @error('description') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <div>
                            <x-tag-input
                                wire-model="names"
                                pending-model="pendingName"
                                label="Nombre"
                                placeholder="Escribe un nombre y pulsa Enter o coma..."
                                field="names"
                            />

                            <x-bulk-create-preview
                                :rows="$namesPreview"
                                :max="\App\Livewire\Catalogs\ActivityIndex::MAX_BULK_NAMES"
                                singular="actividad"
                                plural="actividades"
                            />
                        </div>
                    @endif

                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="is_mandatory" id="is_mandatory" class="field-checkbox">
                        <label for="is_mandatory" class="text-sm text-text-secondary">
                            Obligatoria <span class="font-normal text-text-secondary">(el docente debe cumplirla; los entregables nuevos de esta actividad nacen obligatorios por defecto)</span>
                        </label>
                    </div>

                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="is_active" id="is_active" class="field-checkbox">
                        <label for="is_active" class="text-sm text-text-secondary">Activo</label>
                    </div>

                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="no_leader" id="no_leader" class="field-checkbox">
                        <label for="no_leader" class="text-sm text-text-secondary">
                            Sin líder: revisa la coordinación <span class="font-normal text-text-secondary">(las evidencias de esta actividad siempre van a la coordinación, aunque exista un líder de todo el programa)</span>
                        </label>
                    </div>

                    <div class="flex items-center gap-3 pt-2">
                        <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                            <span wire:loading.remove wire:target="save">Guardar</span>
                            <span wire:loading wire:target="save">Guardando...</span>
                        </button>
                        <button type="button" wire:click="closeModal" class="btn-text text-text-secondary">
                            Cancelar
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <x-catalog-delete-modal
        :model="$deleting"
        type-label="actividad"
        :blockers="$deletionBlockers"
        :suggestion="$deletionSuggestion"
        :error="$deletionError"
        delete-action="deleteActivity"
        deactivate-action="toggleActive"
    />
</div>
