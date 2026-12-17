<div class="mx-auto max-w-2xl">
    <div class="mb-6 flex items-center justify-between gap-4">
        <div>
            <h1 class="page-title">{{ $deliverable->name }}</h1>
            <p class="text-sm text-text-secondary">
                @if ($deliverable->isCrossCutting())
                    {{ $deliverable->crossCuttingCommitment->name }} (transversal)
                @else
                    {{ $deliverable->activity->component->name }} — {{ $deliverable->activity->name }}
                @endif
            </p>
        </div>
        <div class="flex items-center gap-3">
            {{-- Prompt 5 (revisores asignados y reparto) --}}
            <a href="{{ route('deliverables.reviewers', [$deliverable, 'periodFilter' => $periodFilter ?? '']) }}" class="btn-secondary">
                Revisores
            </a>
            <a href="{{ $this->deliverablesIndexUrl() }}" class="btn-text text-text-secondary">Volver a Entregables</a>
        </div>
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Docente</th>
                    <th class="table-header-cell">Vinculación</th>
                    <th class="table-header-cell">Obligatorio</th>
                    <th class="table-header-cell">Revisor</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell text-right">Acción</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($rows as $evidence)
                    @php($isMandatory = $deliverable->recipientIsMandatory($evidence->user_id))
                    <tr class="table-row">
                        <td class="table-cell">{{ $evidence->user->name }}</td>
                        <td class="table-cell">{{ $employmentTypeLabels[$evidence->user->employment_type] ?? 'Sin definir' }}</td>
                        <td class="table-cell">
                            @if ($canEdit)
                                {{-- RF4: cambia solo este destinatario, sin tocar
                                     la matriz de vinculación del entregable. --}}
                                <select
                                    wire:change="updateRecipientMandatory({{ $evidence->user_id }}, $event.target.value)"
                                    class="field-input w-32"
                                >
                                    <option value="1" @selected($isMandatory)>Obligatorio</option>
                                    <option value="0" @selected(! $isMandatory)>Opcional</option>
                                </select>
                            @else
                                {{ $isMandatory ? 'Obligatorio' : 'Opcional' }}
                            @endif
                        </td>
                        <td class="table-cell text-text-secondary">
                            {{-- RF22: "quién de verdad decide ahora mismo" —
                                 mismo criterio que ReportBuilder, por
                                 separado de la columna "Vinculación" de
                                 arriba (quién entrega, no quién revisa). --}}
                            {{ \App\Services\Reviews\ReviewerResolver::reviewersFor($evidence)->pluck('name')->join(', ') ?: '—' }}
                        </td>
                        <td class="table-cell">
                            @if (in_array($evidence->status->value, ['pending', 'draft'], true) && ! $isMandatory && $deliverable->due_at->isPast())
                                <span class="badge bg-neutral-subtle text-text-secondary">No entregado (opcional)</span>
                            @else
                                <x-status-badge :status="$evidence->status" />
                            @endif
                        </td>
                        <td class="table-cell text-right">
                            <x-icon-button icon="eye" label="Ver evidencia" :href="route('my-deliverables.show', $evidence)" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            <x-empty-state icon="users" title="No hay destinatarios" description="Este entregable no tiene docentes asignados todavía." />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
