<div class="mx-auto max-w-xl">
    <h1 class="mb-6 page-title">
        {{ $user ? 'Editar usuario' : 'Nuevo usuario' }}
    </h1>

    <form wire:submit="save" class="card space-y-4 p-6">
        <div>
            <label class="field-label">Nombre completo</label>
            <input type="text" wire:model="name" class="field-input">
            @error('name') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <label class="field-label">
                    Tipo de documento
                    @if (! $this->requiresProgramInfo()) <span class="font-normal text-text-secondary">(opcional)</span> @endif
                </label>
                <select wire:model="document_type" class="field-input">
                    <option value="">Seleccionar...</option>
                    @foreach ($documentTypeOptions as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
                @error('document_type') <p class="field-error">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="field-label">Número de documento</label>
                <input type="text" wire:model="document_number" class="field-input">
                @error('document_number') <p class="field-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div>
            <label class="field-label">Correo electrónico</label>
            <input type="email" wire:model="email" class="field-input">
            @error('email') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <label class="field-label">
                Contraseña
                @if ($user) <span class="font-normal text-text-secondary">(dejar en blanco para no cambiarla)</span> @endif
            </label>
            <x-password-input wire:model="password" autocomplete="new-password" />
            @error('password') <p class="field-error">{{ $message }}</p> @enderror
        </div>

        <div>
            <span class="field-label">Roles</span>
            <div class="mt-2 space-y-1">
                @foreach ($roles as $role)
                    <label class="flex items-center gap-2 text-sm text-text-secondary">
                        <input type="checkbox" wire:model.live="selectedRoles" value="{{ $role->name }}" class="field-checkbox">
                        {{ $role->label }}
                    </label>
                @endforeach
            </div>
            @error('selectedRoles') <p class="field-error">{{ $message }}</p> @enderror
            @if ($this->lockedRoleLabels()->isNotEmpty())
                <p class="field-help">
                    Este usuario también tiene el rol {{ $this->lockedRoleLabels()->join(' y ') }}, que no se puede modificar desde aquí.
                </p>
            @endif
            @if (in_array(\App\Enums\RoleName::Leader->value, $selectedRoles, true))
                <p class="field-help">
                    Este rol no define qué lidera. Asigna su misional o proceso en Líderes, o con la columna es_lider de la plantilla de importación.
                </p>
            @endif
        </div>

        <div>
            <label class="field-label">
                Programa de adscripción
                @if (! $this->requiresProgramInfo()) <span class="font-normal text-text-secondary">(opcional)</span> @endif
            </label>
            @if ($this->coordinatorHasNoProgramUnit() && $this->requiresProgramInfo())
                <div class="flex items-center gap-2 rounded-md bg-status-error-subtle p-4 text-sm text-status-error">
                    <x-icon name="alert-circle" class="h-4 w-4 shrink-0" />
                    Tu usuario no tiene un programa asignado; contacta al administrador.
                </div>
            @elseif (auth()->user()->isRestrictedToOwnProgramUnit())
                <input type="text" class="field-input" value="{{ $programUnits->first()?->name }}" disabled readonly>
            @else
                <select wire:model="program_unit_id" class="field-input">
                    <option value="">Seleccionar...</option>
                    @foreach ($programUnits as $programUnit)
                        <option value="{{ $programUnit->id }}">{{ $programUnit->name }}</option>
                    @endforeach
                </select>
            @endif
            @error('program_unit_id') <p class="field-error">{{ $message }}</p> @enderror
            @if ($this->hasVigenteAssignmentsOrLeaderships())
                <p class="field-help">
                    Este cambio solo afecta los filtros de Coordinación e Informes; no modifica su distribución ni sus liderazgos actuales.
                </p>
            @endif
        </div>

        @if ($this->showsEmploymentType())
            <div>
                <label class="field-label">
                    Tipo de vinculación <span class="font-normal text-text-secondary">(opcional)</span>
                </label>
                <select wire:model="employment_type" class="field-input">
                    <option value="">Sin definir</option>
                    @foreach ($employmentTypeOptions as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
                <p class="field-help">11M = 11 meses (febrero a diciembre), 4M = 4 meses por semestre. Los de 11M también reciben entregas del intersemestral.</p>
                @error('employment_type') <p class="field-error">{{ $message }}</p> @enderror
                @if ($employment_type === '')
                    <p class="field-help flex items-center gap-1.5 text-status-warning">
                        <x-icon name="alert-circle" class="h-3.5 w-3.5 shrink-0" />
                        Sin definir — no se validará ningún tope de horas para este docente hasta que se defina.
                    </p>
                @endif
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label class="field-label">
                        Fecha inicio vinculación
                        @if ($this->employmentTypeRequiresDates()) <span class="text-status-error">*</span> @else <span class="font-normal text-text-secondary">(opcional)</span> @endif
                    </label>
                    <input type="date" wire:model="employment_starts_at" class="field-input">
                    @error('employment_starts_at') <p class="field-error">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="field-label">
                        Fecha fin vinculación
                        @if ($this->employmentTypeRequiresDates()) <span class="text-status-error">*</span> @else <span class="font-normal text-text-secondary">(opcional)</span> @endif
                    </label>
                    <input type="date" wire:model="employment_ends_at" class="field-input">
                    @error('employment_ends_at') <p class="field-error">{{ $message }}</p> @enderror
                </div>
            </div>
            @if ($this->employmentTypeRequiresDates())
                <p class="field-help">
                    Las fechas son obligatorias para vinculaciones de 4 meses y Cátedra: determinan qué entregables puede recibir este docente (ver distribución).
                </p>
            @endif
        @endif

        <div class="flex items-center gap-2">
            <input type="checkbox" wire:model="is_active" id="is_active" class="field-checkbox">
            <label for="is_active" class="text-sm text-text-secondary">Cuenta activa</label>
        </div>

        <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">Guardar</span>
                <span wire:loading wire:target="save">Guardando...</span>
            </button>
            <a href="{{ $this->usersIndexUrl() }}" class="btn-text text-text-secondary">Cancelar</a>
        </div>
    </form>
</div>
