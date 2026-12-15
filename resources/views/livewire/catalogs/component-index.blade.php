<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Componentes</h1>
        <button type="button" wire:click="openCreate" class="btn-primary">
            Nuevo
        </button>
    </div>

    <x-setup-step-notice route="catalogs.components" />

    <x-flash-message />

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar componente..."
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
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell min-w-[240px] text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($components as $componentRow)
                    <tr wire:key="component-{{ $componentRow->id }}" class="table-row">
                        <td class="table-cell">{{ $componentRow->name }}</td>
                        <td class="table-cell">
                            <x-active-badge :active="$componentRow->is_active" />
                        </td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                <x-icon-button icon="pencil" label="Editar" wire:click="openEdit({{ $componentRow->id }})" />
                                <x-table-toggle-slot>
                                    @if ($componentRow->is_active)
                                        <x-icon-button
                                            icon="power"
                                            label="Desactivar"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Desactivar componente',
                                                body: '¿Desactivar el componente <strong>{{ e($componentRow->name) }}</strong>? Ya no estará disponible para crear nuevas actividades, pero las actividades ya creadas no se ven afectadas.',
                                                confirmLabel: 'Desactivar',
                                                variant: 'warning',
                                                action: () => $wire.toggleActive({{ $componentRow->id }}),
                                            })"
                                        />
                                    @else
                                        <x-icon-button icon="power" label="Activar" wire:click="toggleActive({{ $componentRow->id }})" />
                                    @endif
                                </x-table-toggle-slot>
                                @can('delete', $componentRow)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $componentRow->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3">
                            @if (filled($search))
                                <x-empty-state icon="document" title="Sin resultados para esta búsqueda" description="Prueba con otro término o revisa el filtro de estado." />
                            @else
                                <x-empty-state icon="document" title="No hay componentes registrados" description='Usa el botón "Nuevo" para crear el primero.' />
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
            aria-labelledby="component-modal-title"
        >
            <div class="card w-full {{ $editing ? 'max-w-md' : 'max-w-lg' }} max-h-[90vh] overflow-y-auto p-6 shadow-lg">
                <h2 id="component-modal-title" class="mb-4 text-base font-semibold text-text-primary">
                    {{ $editing ? 'Editar componente' : 'Nuevo componente' }}
                </h2>

                <form wire:submit="save" class="space-y-4">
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

                            <div class="mt-2 rounded-md border border-border-subtle bg-surface-muted p-2 text-sm" aria-live="polite">
                                @php $validCount = collect($namesPreview)->where('problem', null)->count(); @endphp
                                @if (count($namesPreview) === 0)
                                    <p class="text-text-secondary">Agrega al menos un nombre para crear.</p>
                                @else
                                    <p class="font-medium text-text-primary">
                                        {{ $validCount === 1 ? 'Se creará 1 componente.' : "Se crearán {$validCount} componentes." }}
                                    </p>
                                    @if (count($namesPreview) > \App\Livewire\Catalogs\ComponentIndex::MAX_BULK_NAMES)
                                        <p class="mt-1 text-status-error">
                                            Supera el máximo de {{ \App\Livewire\Catalogs\ComponentIndex::MAX_BULK_NAMES }} componentes por envío (tienes {{ count($namesPreview) }}).
                                        </p>
                                    @endif
                                    {{-- Compacto a propósito: nombres en una sola fila con wrap
                                         (como palabras separadas por espacio), no una línea por
                                         nombre — con pocos nombres ocupa solo un renglón; con
                                         muchos, crece hasta ~6 líneas visibles y luego scrollea
                                         internamente (max-h-36 ≈ 6 líneas de texto, no la caja
                                         completa). --}}
                                    <ul class="mt-1 flex max-h-36 flex-wrap gap-x-3 gap-y-1 overflow-y-auto">
                                        @foreach ($namesPreview as $row)
                                            <li class="{{ $row['problem'] ? 'font-medium text-status-error' : 'text-text-secondary' }}">
                                                {{ $row['value'] }}@if ($row['problem']) ({{ $row['problem'] }})@endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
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
        type-label="componente"
        :blockers="$deletionBlockers"
        :suggestion="$deletionSuggestion"
        :error="$deletionError"
        delete-action="deleteComponent"
        deactivate-action="toggleActive"
    />
</div>
