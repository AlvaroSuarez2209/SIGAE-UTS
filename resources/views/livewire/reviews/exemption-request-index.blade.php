<div>
    <x-reviews-tabs active="exemption-requests" />

    <h1 class="mb-6 page-title">Solicitudes de exención</h1>

    <p class="section-subtitle">
        Solicitudes pendientes que te corresponde decidir — nunca las tuyas propias.
    </p>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Docente</th>
                    <th class="table-header-cell">Entregable</th>
                    <th class="table-header-cell">Actividad</th>
                    <th class="table-header-cell">Motivo</th>
                    <th class="table-header-cell">Justificación</th>
                    <th class="table-header-cell">Soporte</th>
                    <th class="table-header-cell">Fecha</th>
                    <th class="table-header-cell text-right">Decisión</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($requests as $request)
                    <tr wire:key="exemption-request-{{ $request->id }}" class="table-row align-top">
                        <td class="table-cell">{{ $request->evidence->user->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $request->evidence->deliverable->name }}</td>
                        <td class="table-cell text-text-secondary">
                            @if ($request->evidence->deliverable->isCrossCutting())
                                <span class="badge bg-category-subtle text-category">
                                    <x-icon name="link" class="h-3.5 w-3.5" />
                                    Transversal
                                </span>
                            @else
                                {{ $request->evidence->deliverable->activity->component->name }} — {{ $request->evidence->deliverable->activity->name }}
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">{{ $request->reason->label() }}</td>
                        <td class="table-cell max-w-xs text-text-secondary">{{ $request->justification }}</td>
                        <td class="table-cell text-text-secondary">
                            @if ($request->hasSupport())
                                <a href="{{ route('exemption-requests.support-download', $request) }}" class="btn-text">
                                    {{ $request->support_original_name }}
                                </a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">{{ $request->created_at->toReadable() }}</td>
                        <td class="table-cell text-right">
                            @if ($rejectingRequestId === $request->id)
                                <div class="space-y-2 text-left">
                                    <textarea
                                        wire:model="rejectObservation"
                                        rows="2"
                                        class="field-input"
                                        placeholder="Observación (obligatoria)"
                                        aria-invalid="{{ $errors->has('rejectObservation') ? 'true' : 'false' }}"
                                    ></textarea>
                                    <x-field-error field="rejectObservation" />
                                    <div class="flex justify-end gap-2">
                                        <button type="button" class="btn-secondary" wire:click="cancelReject">Cancelar</button>
                                        <button type="button" class="btn-danger" wire:click="reject" wire:loading.attr="disabled" wire:target="reject">
                                            <span wire:loading.remove wire:target="reject">Confirmar rechazo</span>
                                            <span wire:loading wire:target="reject">Rechazando...</span>
                                        </button>
                                    </div>
                                </div>
                            @else
                                <div class="flex justify-end gap-2">
                                    <button type="button" class="btn-secondary" wire:click="startReject({{ $request->id }})">
                                        Rechazar
                                    </button>
                                    <button
                                        type="button"
                                        class="btn-success"
                                        @click="$dispatch('confirm-modal', {
                                            title: 'Aprobar solicitud de exención',
                                            body: '¿Aprobar la solicitud de exención de {{ e($request->evidence->user->name) }}? La evidencia quedará Exenta y dejará de contar en su porcentaje de avance.',
                                            confirmLabel: 'Aprobar',
                                            variant: 'success',
                                            action: () => $wire.approve({{ $request->id }}),
                                        })"
                                        wire:loading.attr="disabled"
                                        wire:target="approve({{ $request->id }})"
                                    >
                                        Aprobar
                                    </button>
                                </div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8">
                            <x-empty-state icon="check-circle" title="No hay solicitudes de exención pendientes" description="Aquí aparecerán las solicitudes que debas decidir." />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
