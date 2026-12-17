<div class="mx-auto max-w-2xl">
    <h1 class="mb-2 page-title">Topes de horas por vinculación</h1>
    <p class="mb-6 text-sm text-text-secondary">
        Tope semanal de horas que puede acumular un docente según su tipo de vinculación, usado al validar su
        distribución. El tope se define en horas de 60 minutos; las horas de las actividades se registran en
        unidades de 45 minutos (horas académicas).
    </p>

    <x-flash-message />

    <div class="card divide-y divide-border-subtle">
        @foreach ($limits as $limit)
            <div class="grid grid-cols-[200px_1fr_auto] items-start gap-4 p-4">
                <div>
                    <span class="field-label">{{ $labels[$limit->employment_type] ?? $limit->employment_type }}</span>
                    <p class="field-help">
                        {{ $limit->vigencia ?? 'Sin vigencia definida' }}
                    </p>
                </div>
                <div>
                    <label class="field-label" for="limit-{{ $limit->id }}">
                        Tope semanal ({{ $limit->employment_type === 'catedra' ? 'horas académicas de 45 min' : 'horas de 60 min' }})
                    </label>
                    <input
                        type="number"
                        min="1"
                        step="1"
                        id="limit-{{ $limit->id }}"
                        wire:model="weeklyHourLimits.{{ $limit->id }}"
                        class="field-input mt-1 w-32"
                    >
                    @error("weeklyHourLimits.{$limit->id}") <p class="field-error">{{ $message }}</p> @enderror
                    @if ($equivalence = $this->equivalenceFor($limit->id))
                        <p class="field-help mt-1">{{ $equivalence }}</p>
                    @endif

                    <label class="field-label mt-3 block" for="warning-{{ $limit->id }}">
                        Aviso previo (opcional, nunca bloquea)
                    </label>
                    <input
                        type="number"
                        min="1"
                        step="1"
                        id="warning-{{ $limit->id }}"
                        wire:model="warningHourLimits.{{ $limit->id }}"
                        class="field-input mt-1 w-32"
                    >
                    @error("warningHourLimits.{$limit->id}") <p class="field-error">{{ $message }}</p> @enderror
                </div>
                <button
                    type="button"
                    wire:click="save({{ $limit->id }})"
                    wire:loading.attr="disabled"
                    wire:target="save({{ $limit->id }})"
                    class="btn-secondary mt-6"
                >
                    <span wire:loading.remove wire:target="save({{ $limit->id }})">Guardar</span>
                    <span wire:loading wire:target="save({{ $limit->id }})">Guardando...</span>
                </button>
            </div>
        @endforeach
    </div>
</div>
