<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Periodos académicos</h1>
        <button type="button" wire:click="openCreate" class="btn-primary">
            Nuevo periodo
        </button>
    </div>

    <x-setup-step-notice route="periods.index" />

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Nombre</th>
                    <th class="table-header-cell">Fechas</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell min-w-[280px] text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($periods as $period)
                    <tr wire:key="period-{{ $period->id }}" class="table-row">
                        <td class="table-cell">{{ $period->name }}</td>
                        <td class="table-cell text-text-secondary">
                            {{ $period->start_date->toReadable() }} – {{ $period->end_date->toReadable() }}
                        </td>
                        <td class="table-cell">
                            <x-status-badge :status="$period->status" />
                        </td>
                        <td class="table-cell text-right">
                            <x-table-actions>
                                <x-icon-button icon="pencil" label="Editar" wire:click="openEdit({{ $period->id }})" />

                                <x-table-toggle-slot min-width="5.5rem">
                                    @if ($period->status->value === 'planning')
                                        <x-icon-button
                                            icon="power"
                                            label="Activar periodo"
                                            variant="success"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Activar periodo académico',
                                                body: '¿Activar el periodo <strong>{{ e($period->name) }}</strong>? Los docentes podrán empezar a cargar evidencias para este periodo.',
                                                confirmLabel: 'Activar periodo',
                                                variant: 'success',
                                                action: () => $wire.activate({{ $period->id }}),
                                            })"
                                        />
                                    @elseif ($period->status->value === 'active')
                                        <x-icon-button
                                            icon="lock-closed"
                                            label="Cerrar periodo"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Cerrar periodo académico',
                                                body: '¿Cerrar el periodo <strong>{{ e($period->name) }}</strong>? Esta acción bloqueará las cargas y modificaciones ordinarias para este periodo.',
                                                confirmLabel: 'Cerrar periodo',
                                                variant: 'warning',
                                                action: () => $wire.close({{ $period->id }}),
                                            })"
                                        />
                                    @elseif ($period->status->value === 'closed')
                                        <x-icon-button
                                            icon="lock-closed"
                                            label="Archivar periodo"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Archivar periodo académico',
                                                body: '¿Archivar el periodo <strong>{{ e($period->name) }}</strong>? Pasará a un estado de solo lectura.',
                                                confirmLabel: 'Archivar periodo',
                                                variant: 'secondary',
                                                action: () => $wire.archive({{ $period->id }}),
                                            })"
                                        />
                                        <x-icon-button
                                            icon="lock-open"
                                            label="Reabrir periodo"
                                            @click="$dispatch('confirm-modal', {
                                                title: 'Reabrir periodo académico',
                                                body: '¿Reabrir el periodo <strong>{{ e($period->name) }}</strong>? Es una excepción que quedará registrada.',
                                                confirmLabel: 'Reabrir periodo',
                                                variant: 'warning',
                                                action: () => $wire.reopen({{ $period->id }}),
                                            })"
                                        />
                                    @endif
                                </x-table-toggle-slot>

                                @can('delete', $period)
                                    <x-delete-button wire:click="openDeleteConfirmation({{ $period->id }})">Eliminar</x-delete-button>
                                @endcan
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4">
                            <x-empty-state icon="clock" title="No hay periodos registrados" description='Usa el botón "Nuevo periodo" para crear el primero.' />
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
            aria-labelledby="period-modal-title"
        >
            <div class="card w-full max-w-md p-6 shadow-lg">
                <h2 id="period-modal-title" class="mb-4 text-base font-semibold text-text-primary">
                    {{ $editing ? 'Editar periodo' : 'Nuevo periodo' }}
                </h2>

                @if ($periodLocked)
                    <div class="mb-4 flex items-center gap-2 rounded-md bg-status-warning-subtle p-4 text-sm text-status-warning">
                        <x-icon name="alert-triangle" class="h-4 w-4 shrink-0" />
                        Este periodo está cerrado o archivado y no se puede modificar.
                    </div>
                @endif

                <form wire:submit="save" class="space-y-4">
                    <div>
                        <label class="field-label">Nombre</label>
                        <input type="text" wire:model="name" placeholder="Ej. 2026-1" class="field-input" @if ($periodLocked) disabled @endif>
                        @error('name') <p class="field-error">{{ $message }}</p> @enderror
                    </div>

                    @if (! $editing || $editing->status->value === 'planning')
                        <div>
                            <label class="field-label">Fecha de inicio</label>
                            <input type="date" wire:model="start_date" class="field-input">
                            @error('start_date') <p class="field-error">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="field-label">Fecha de fin</label>
                            <input type="date" wire:model="end_date" class="field-input">
                            @error('end_date') <p class="field-error">{{ $message }}</p> @enderror
                        </div>
                    @elseif (! $periodLocked)
                        <p class="field-help">
                            Las fechas solo se pueden modificar mientras el periodo está en planeación.
                        </p>
                    @else
                        <div>
                            <label class="field-label">Fecha de inicio</label>
                            <input type="date" value="{{ $start_date }}" class="field-input" disabled>
                        </div>

                        <div>
                            <label class="field-label">Fecha de fin</label>
                            <input type="date" value="{{ $end_date }}" class="field-input" disabled>
                        </div>
                    @endif

                    <div class="flex items-center gap-3 pt-2">
                        @unless ($periodLocked)
                            <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                                <span wire:loading.remove wire:target="save">Guardar</span>
                                <span wire:loading wire:target="save">Guardando...</span>
                            </button>
                        @endunless
                        <button type="button" wire:click="closeModal" class="btn-text text-text-secondary">
                            {{ $periodLocked ? 'Cerrar' : 'Cancelar' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <x-catalog-delete-modal
        :model="$deleting"
        type-label="periodo académico"
        :blockers="$deletionBlockers"
        :protected-message="$deletionProtectedMessage"
        :error="$deletionError"
        delete-action="deletePeriod"
        :requires-code="true"
    />
</div>
