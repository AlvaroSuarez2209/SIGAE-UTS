<div class="mx-auto max-w-xl">
    <h1 class="mb-6 page-title">
        {{ $assignment ? 'Editar asignación' : 'Nueva asignación' }}
    </h1>

    @if ($periodLocked)
        <div class="mb-4 flex items-center gap-2 rounded-md bg-status-warning-subtle p-4 text-sm text-status-warning">
            <x-icon name="alert-triangle" class="h-4 w-4 shrink-0" />
            Este periodo está cerrado o archivado. La asignación se muestra en modo de solo consulta.
        </div>
    @endif

    @if ($this->coordinatorHasNoProgramUnit())
        <div class="card space-y-4 p-6">
            <div class="flex items-center gap-2 rounded-md bg-status-error-subtle p-4 text-sm text-status-error">
                <x-icon name="alert-circle" class="h-4 w-4 shrink-0" />
                Tu usuario no tiene un programa asignado; contacta al administrador.
            </div>
            <a href="{{ $this->distributionIndexUrl() }}" class="btn-text text-text-secondary">Volver</a>
        </div>
    @else
    <form wire:submit="save" class="card space-y-4 p-6">
        <div>
            <label class="field-label">Docente</label>
            <select wire:model.live="user_id" class="field-input" @if ($periodLocked) disabled @endif>
                <option value="">Selecciona un docente</option>
                @foreach ($teachers as $teacher)
                    <option value="{{ $teacher->id }}">{{ $teacher->name }}</option>
                @endforeach
            </select>
            @error('user_id') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Periodo académico</label>
            <select wire:model.live="academic_period_id" class="field-input" @if ($periodLocked) disabled @endif>
                <option value="">Selecciona un periodo</option>
                @foreach ($periods as $period)
                    <option value="{{ $period->id }}">{{ $period->name }} ({{ $period->status->label() }})</option>
                @endforeach
            </select>
            @error('academic_period_id') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Actividad</label>
            <select wire:model="activity_id" class="field-input" @if ($periodLocked) disabled @endif>
                <option value="">Selecciona una actividad</option>
                <x-activity-select-options :activities="$activities" />
            </select>
            @error('activity_id') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Programa / Unidad académica</label>
            @if (auth()->user()->isRestrictedToOwnProgramUnit())
                <input type="text" class="field-input" value="{{ $programUnits->first()?->name }}" disabled readonly>
            @else
                <select wire:model="program_unit_id" class="field-input" @if ($periodLocked) disabled @endif>
                    <option value="">Selecciona un programa</option>
                    @foreach ($programUnits as $unit)
                        <option value="{{ $unit->id }}">{{ $unit->name }}</option>
                    @endforeach
                </select>
            @endif
            @error('program_unit_id') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Horas académicas <span class="font-normal text-text-secondary">(de 45 min)</span></label>
            <input type="text" inputmode="decimal" wire:model.live="assigned_hours" class="field-input" @if ($periodLocked) disabled @endif>
            <p class="field-help">
                Horas académicas de 45 minutos. Admite decimales, con coma o con punto (ej. 5,33).
            </p>
            @php($summary = $this->selectedTeacherHasNoEmploymentType() ? null : $this->weeklySummary())
            @if ($this->selectedTeacherHasNoEmploymentType())
                <p class="field-help flex items-center gap-1.5 text-status-warning">
                    <x-icon name="alert-circle" class="h-3.5 w-3.5 shrink-0" />
                    Docente sin tipo de vinculación: no se validó el tope de horas.
                </p>
            @elseif ($summary)
                <div class="field-help space-y-1">
                    <div class="flex items-center justify-between {{ $summary['overLimit'] ? 'text-status-error' : '' }}">
                        <span>Total semanal: {{ $summary['totalLabel'] }} horas académicas</span>
                        <span>Tope: {{ $summary['limitLabel'] }}</span>
                    </div>
                    <x-progress-bar :percentage="$summary['percentage']" class="h-1.5 w-full" />
                    <p>Disponibles: {{ $summary['availableLabel'] }} horas académicas.</p>
                    <p>Acumulado del semestre (17 semanas): {{ $summary['semesterLabel'] }} horas académicas.</p>
                </div>
                {{-- RF1 (Cátedra): aviso no bloqueante al pasar del umbral usual
                     (ver EmploymentTypeHourLimit::warning_hour_limit) — nunca
                     impide guardar, a diferencia de overLimit. --}}
                @if ($summary['warningExceeded'] && ! $summary['overLimit'])
                    <p class="field-help flex items-center gap-1.5 text-status-warning">
                        <x-icon name="alert-circle" class="h-3.5 w-3.5 shrink-0" />
                        Esta asignación supera las horas académicas usuales de Cátedra. Puedes guardarla igual; solo se bloquea al llegar al tope máximo.
                    </p>
                @endif
            @endif
            @if ($this->fourMonthEmploymentWarning())
                <p class="field-help flex items-center gap-1.5 text-status-warning">
                    <x-icon name="alert-circle" class="h-3.5 w-3.5 shrink-0" />
                    {{ $this->fourMonthEmploymentWarning() }}
                </p>
            @endif
            @error('assigned_hours') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">Notas <span class="font-normal text-text-secondary">(opcional)</span></label>
            <textarea wire:model="notes" rows="3" class="field-input" @if ($periodLocked) disabled @endif></textarea>
            @error('notes') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div class="flex items-center gap-3 pt-2">
            @unless ($periodLocked)
                <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">Guardar</span>
                    <span wire:loading wire:target="save">Guardando...</span>
                </button>
            @endunless
            <a href="{{ $this->distributionIndexUrl() }}" class="btn-text text-text-secondary">
                {{ $periodLocked ? 'Volver' : 'Cancelar' }}
            </a>
        </div>
    </form>
    @endif

    @if ($user_id && $academic_period_id)
        {{--
            Prompt 1, RF4: fracción adicional sobre el total del docente en
            el periodo — independiente del guardado de arriba. Ya no se
            fija una sola vez: se puede editar o dejar en "Sin fracción"
            mientras el periodo no esté cerrado (ver
            AssignmentForm::saveExtraMinutes()), siempre con confirmación.
        --}}
        <div class="card mt-6 space-y-3 p-6">
            <h2 class="form-section-title">Fracción adicional del periodo</h2>
            <p class="field-help">
                Al final de la distribución semanal de este docente en este periodo, puedes agregar una fracción sobre el total: 0,33 (15 min) o 0,66 (30 min). Se puede editar o quitar mientras el periodo esté abierto.
            </p>
            <div class="flex items-end gap-3">
                <div>
                    <label class="field-label" for="extraMinutes">Fracción</label>
                    <select id="extraMinutes" wire:model="extraMinutes" class="field-input" @if ($periodLocked) disabled @endif>
                        <option value="0">Sin fracción</option>
                        <option value="15">0,33 (15 min)</option>
                        <option value="30">0,66 (30 min)</option>
                    </select>
                    @error('extraMinutes') <p class="field-error">{{ $message }}</p> @enderror
                </div>
                @unless ($periodLocked)
                    <button
                        type="button"
                        @click="$dispatch('confirm-modal', {
                            title: 'Actualizar fracción adicional',
                            body: '¿Guardar esta fracción adicional para este docente en este periodo? Reemplazará la fracción actual.',
                            confirmLabel: 'Guardar fracción',
                            variant: 'warning',
                            action: () => $wire.saveExtraMinutes(),
                        })"
                        wire:loading.attr="disabled"
                        wire:target="saveExtraMinutes"
                        class="btn-secondary"
                    >
                        <span wire:loading.remove wire:target="saveExtraMinutes">{{ $extraMinutesAlreadySet ? 'Guardar cambios' : 'Fijar fracción' }}</span>
                        <span wire:loading wire:target="saveExtraMinutes">Guardando...</span>
                    </button>
                @endunless
            </div>
            @if ($extraMinutesAlreadySet)
                <p class="field-help flex items-center gap-1.5">
                    <x-icon name="check-circle" class="h-3.5 w-3.5 shrink-0" />
                    Ya fijada para este docente en este periodo.
                </p>
            @endif
        </div>
    @endif
</div>
