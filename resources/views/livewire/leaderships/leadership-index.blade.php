<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Líderes</h1>
        <a href="{{ route('leaderships.create', ['search' => $search, 'periodFilter' => $periodFilter ?? '']) }}" class="btn-primary">
            Nuevo liderazgo
        </a>
    </div>

    <x-setup-step-notice route="leaderships.index" />

    <p class="section-subtitle">
        Un líder puede tener autoridad sobre todo un programa o solo sobre actividades específicas, con fecha de inicio y fin definidas.
    </p>

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar líder..."
            class="w-full max-w-xs"
        />

        <select wire:model.live="periodFilter" class="field-input mt-0 w-full md:w-auto">
            <option value="">Todos los periodos</option>
            @foreach ($periods as $period)
                <option value="{{ $period->id }}">{{ $period->name }} ({{ $period->status->label() }})</option>
            @endforeach
        </select>
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Líder</th>
                    <th class="table-header-cell">Periodo</th>
                    <th class="table-header-cell">Ámbito</th>
                    <th class="table-header-cell">Vigencia</th>
                    <th class="table-header-cell text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($leaderships as $leadership)
                    <tr wire:key="leadership-{{ $leadership->id }}" class="table-row">
                        <td class="table-cell">{{ $leadership->user->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $leadership->academicPeriod->name }}</td>
                        <td class="table-cell text-text-secondary">
                            {{ $leadership->programUnit->name }}
                            @if ($leadership->activity)
                                <span class="block text-xs text-text-secondary">Solo actividad: {{ $leadership->activity->name }}</span>
                            @elseif ($leadership->subcomponent)
                                <span class="block text-xs text-text-secondary">Solo subcomponente: {{ $leadership->subcomponent->name }}</span>
                            @elseif ($leadership->component)
                                <span class="block text-xs text-text-secondary">Solo componente: {{ $leadership->component->name }}</span>
                            @else
                                <span class="block text-xs text-text-secondary">Todo el programa</span>
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">
                            {{ $leadership->starts_at->toReadable() }}
                            –
                            {{ $leadership->ends_at?->toReadable() ?? 'vigente' }}
                        </td>
                        <td class="table-cell text-right whitespace-nowrap">
                            <x-table-actions>
                                <x-icon-button icon="pencil" label="Editar" :href="route('leaderships.edit', [$leadership, 'search' => $search, 'periodFilter' => $periodFilter ?? ''])" />
                                @unless ($leadership->ends_at)
                                    <x-icon-button
                                        icon="power"
                                        label="Finalizar"
                                        @click="$dispatch('confirm-modal', {
                                            title: 'Finalizar liderazgo',
                                            body: '¿Finalizar este liderazgo hoy? Se registrará la fecha actual como fecha de fin.',
                                            confirmLabel: 'Finalizar',
                                            variant: 'warning',
                                            action: () => $wire.endNow({{ $leadership->id }}),
                                        })"
                                    />
                                @endunless
                                @php
                                    $scopeKey = \App\Livewire\Leaderships\LeadershipIndex::scopeKey($leadership);
                                    $periodIsOpen = in_array($leadership->academicPeriod->status->value, ['planning', 'active'], true);
                                    $isOpenRow = $leadership->ends_at === null;
                                    $replacementLabel = $isOpenRow ? 'Reemplazar líder' : (! $openScopeKeys->contains($scopeKey) ? 'Designar líder' : null);
                                @endphp
                                @if ($periodIsOpen && $replacementLabel)
                                    <x-icon-button icon="swap" :label="$replacementLabel" wire:click="openReplace({{ $leadership->id }})" />
                                @endif
                            </x-table-actions>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            <x-empty-state icon="shield-check" title="No hay liderazgos registrados" description='Usa el botón "Nuevo liderazgo" para asignar un líder.' />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $leaderships->links() }}
    </div>

    @if ($periodFilter && $activitiesWithoutLeader->isNotEmpty())
        <div class="card mt-6 p-4">
            <h2 class="mb-2 text-sm font-semibold text-text-primary">Actividades sin líder</h2>
            <p class="mb-3 text-xs text-text-secondary">
                Estas actividades del periodo filtrado no tienen un líder vigente que las cubra: revisa la coordinación.
            </p>
            <ul class="divide-y divide-border-subtle text-sm">
                @foreach ($activitiesWithoutLeader as $item)
                    <li class="py-2 text-text-secondary">
                        <span class="text-text-primary">{{ $item['activity']->name }}</span>
                        — {{ $item['programUnit']->name }}
                        <span class="block text-xs">revisa la coordinación</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($replaceTarget)
        @php
            $isReplacing = $replaceTarget->ends_at === null;
        @endphp
        <div
            x-data
            x-on:keydown.escape.window="$wire.closeReplace()"
            class="fixed inset-0 z-10 flex items-center justify-center bg-text-primary/40 px-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="replace-modal-title"
        >
            <div class="card w-full max-w-md p-6 shadow-lg" x-trap.noreturn.noautofocus="true" x-init="$nextTick(() => $refs.replaceModalInitialFocus?.focus())">
                <h2 id="replace-modal-title" class="mb-2 text-base font-semibold text-text-primary">
                    {{ $isReplacing ? 'Reemplazar líder' : 'Designar líder' }}
                </h2>
                <p class="mb-4 text-sm text-text-secondary">
                    Ámbito: <strong>{{ $replaceTarget->programUnit->name }}</strong>
                    @if ($replaceTarget->activity)
                        — {{ $replaceTarget->activity->name }}
                    @elseif ($replaceTarget->subcomponent)
                        — {{ $replaceTarget->subcomponent->name }}
                    @elseif ($replaceTarget->component)
                        — {{ $replaceTarget->component->name }}
                    @else
                        — Todo el programa
                    @endif
                    ({{ $replaceTarget->academicPeriod->name }})
                </p>

                <div class="mb-4">
                    <label for="replace_user_id" class="field-label">Nuevo líder</label>
                    <select
                        id="replace_user_id"
                        wire:model="replace_user_id"
                        class="field-input"
                        aria-invalid="{{ $errors->has('replace_user_id') ? 'true' : 'false' }}"
                        aria-describedby="replace_user_id-error"
                    >
                        <option value="">Selecciona un usuario...</option>
                        @foreach ($leaders as $leader)
                            <option value="{{ $leader->id }}">{{ $leader->name }}</option>
                        @endforeach
                    </select>
                    <x-field-error field="replace_user_id" />
                    <p class="field-help">Si el usuario elegido todavía no tiene el rol Líder, se le asigna automáticamente.</p>
                </div>

                <div class="mb-4">
                    <label for="replace_effective_date" class="field-label">Fecha efectiva</label>
                    <input
                        type="date"
                        id="replace_effective_date"
                        wire:model="replace_effective_date"
                        class="field-input"
                        aria-invalid="{{ $errors->has('replace_effective_date') ? 'true' : 'false' }}"
                        aria-describedby="replace_effective_date-error"
                    >
                    <x-field-error field="replace_effective_date" />
                    @if ($isReplacing)
                        <p class="field-help">El liderazgo vigente finaliza el día anterior a esta fecha.</p>
                    @endif
                </div>

                <div class="mb-6">
                    <label for="replace_reason" class="field-label">Motivo (opcional)</label>
                    <textarea
                        id="replace_reason"
                        wire:model="replace_reason"
                        rows="3"
                        class="field-input"
                        aria-invalid="{{ $errors->has('replace_reason') ? 'true' : 'false' }}"
                        aria-describedby="replace_reason-error"
                    ></textarea>
                    <x-field-error field="replace_reason" />
                </div>

                <div class="flex items-center justify-end gap-3">
                    <button type="button" x-ref="replaceModalInitialFocus" wire:click="closeReplace" class="btn-secondary">Cancelar</button>
                    <button type="button" wire:click="confirmReplace" wire:loading.attr="disabled" wire:target="confirmReplace" class="btn-primary">
                        <span wire:loading.remove wire:target="confirmReplace">{{ $isReplacing ? 'Reemplazar' : 'Designar' }}</span>
                        <span wire:loading wire:target="confirmReplace">Guardando...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
