<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Subcomponentes</h1>
        <button type="button" wire:click="openCreate" class="btn-primary">
            Nuevo
        </button>
    </div>

    <x-setup-step-notice route="catalogs.subcomponents" />

    <x-flash-message />

    <p class="section-subtitle">
        Subdivisiones de un componente, por ejemplo Procesos OACA, Procesos ODA o Comités.
    </p>

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar subcomponente..."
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
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell min-w-[240px] text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($subcomponents as $subcomponent)
                    <tr wire:key="subcomponent-{{ $subcomponent->id }}" class="table-row">
                        <td class="table-cell">{{ $subcomponent->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $subcomponent->component->name }}</td>
                        <td class="table-cell">
                            <x-active-badge :active="$subcomponent->is_active" />
                        </td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                <x-icon-button icon="pencil" label="Editar" wire:click="openEdit({{ $subcomponent->id }})" />
                                <x-table-toggle-slot>
                                    @if ($subcomponent->is_active)
                                        <x-icon-button
                                            icon="power"
                                            label="Desactivar"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Desactivar subcomponente',
                                                body: '¿Desactivar el subcomponente <strong>{{ e($subcomponent->name) }}</strong>? Ya no estará disponible para asociarlo a nuevas actividades, pero las actividades ya creadas no se ven afectadas.',
                                                confirmLabel: 'Desactivar',
                                                variant: 'warning',
                                                action: () => $wire.toggleActive({{ $subcomponent->id }}),
                                            })"
                                        />
                                    @else
                                        <x-icon-button icon="power" label="Activar" wire:click="toggleActive({{ $subcomponent->id }})" />
                                    @endif
                                </x-table-toggle-slot>
                                @can('delete', $subcomponent)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $subcomponent->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4">
                            @if (filled($search))
                                <x-empty-state icon="document" title="Sin resultados para esta búsqueda" description="Prueba con otro término o revisa los filtros." />
                            @else
                                <x-empty-state icon="document" title="No hay subcomponentes registrados" description='Usa el botón "Nuevo" para crear el primero.' />
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($showModal)
        <div
            class="fixed inset-0 z-10 flex items-center justify-center bg-text-primary/40 px-4"
            x-on:keydown.escape.window="$wire.closeModal()"
            role="dialog"
            aria-modal="true"
            aria-labelledby="subcomponent-modal-title"
        >
            <div class="card w-full {{ $editing ? 'max-w-md' : 'max-w-lg' }} max-h-[90vh] overflow-y-auto p-6 shadow-lg">
                <h2 id="subcomponent-modal-title" class="mb-4 text-base font-semibold text-text-primary">
                    {{ $editing ? 'Editar subcomponente' : 'Nuevo subcomponente' }}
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

                    @if ($editing)
                        <div>
                            <label class="field-label">Nombre</label>
                            <input type="text" wire:model="name" class="field-input">
                            @error('name') <p class="field-error">{{ $message }}</p> @enderror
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
                                :max="\App\Livewire\Catalogs\SubcomponentIndex::MAX_BULK_NAMES"
                                singular="subcomponente"
                                plural="subcomponentes"
                            />
                        </div>
                    @endif

                    <div class="flex items-center gap-2">
                        <input type="checkbox" wire:model="is_active" id="is_active" class="field-checkbox">
                        <label for="is_active" class="text-sm text-text-secondary">Activo</label>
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
        type-label="subcomponente"
        :blockers="$deletionBlockers"
        :suggestion="$deletionSuggestion"
        :error="$deletionError"
        delete-action="deleteSubcomponent"
        deactivate-action="toggleActive"
    />
</div>
