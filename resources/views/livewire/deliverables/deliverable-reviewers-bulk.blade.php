<div class="mx-auto max-w-3xl">
    <div class="mb-6 flex items-center justify-between gap-4">
        <h1 class="page-title">Asignar revisores a {{ count($deliverables) }} entregable(s)</h1>
        <a href="{{ route('deliverables.index') }}" class="btn-text text-text-secondary">Volver a Entregables</a>
    </div>

    <ul class="mb-6 list-disc space-y-1 pl-5 text-sm text-text-secondary">
        @foreach ($deliverables as $deliverable)
            <li>{{ $deliverable->name }}</li>
        @endforeach
    </ul>

    <div class="mb-6">
        <h2 class="mb-2 text-base font-semibold text-text-primary">Revisores</h2>

        @if (count($poolUsers))
            <ul class="mb-3 space-y-2">
                @foreach ($poolUsers as $reviewer)
                    <li class="flex items-center justify-between rounded-md border border-border-subtle p-2">
                        <span>{{ $reviewer->name }}</span>
                        <button type="button" wire:click="removeReviewer({{ $reviewer->id }})" class="btn-text text-status-error">Quitar</button>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="mb-3 text-sm text-text-secondary">Todavía no agregas ningún revisor.</p>
        @endif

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
    </div>

    @if (count($poolUsers) > 1)
        <div class="mb-6">
            <h2 class="mb-2 text-base font-semibold text-text-primary">Reparto</h2>
            <p class="mb-2 text-sm text-text-secondary">
                En Repartido, cada entregable distribuye a sus propios destinatarios pendientes en partes iguales entre este mismo pool — puedes ajustar a mano cada uno después, desde su propia pantalla de Revisores.
            </p>
            <div class="flex items-center gap-4">
                <label class="flex items-center gap-2">
                    <input type="radio" value="shared" @checked($sharingMode === 'shared') wire:click="setSharingMode('shared')">
                    Compartido (cualquiera decide)
                </label>
                <label class="flex items-center gap-2">
                    <input type="radio" value="split" @checked($sharingMode === 'split') wire:click="setSharingMode('split')">
                    Repartido (uno por docente)
                </label>
            </div>
        </div>
    @endif

    <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" class="btn-primary">
        <span wire:loading.remove wire:target="save">Guardar</span>
        <span wire:loading wire:target="save">Guardando...</span>
    </button>
</div>
