<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="page-title">Usuarios</h1>
        <div class="flex items-center gap-3">
            @can('importTeacherAccounts', \App\Models\User::class)
                <a href="{{ route('admin.users.import', ['search' => $search, 'roleFilter' => $roleFilter]) }}" class="btn-secondary">
                    Importar docentes
                </a>
            @endcan
            @can('importAdministratorAccounts', \App\Models\User::class)
                <a href="{{ route('admin.users.import-admins', ['search' => $search, 'roleFilter' => $roleFilter]) }}" class="btn-secondary">
                    Importar administradores/coordinadores
                </a>
            @endcan
            <a href="{{ route('admin.users.create', ['search' => $search, 'roleFilter' => $roleFilter]) }}" class="btn-primary">
                Nuevo usuario
            </a>
        </div>
    </div>

    <x-setup-step-notice route="admin.users.index" />

    <div class="mb-4 flex flex-wrap gap-4">
        <x-search-input
            wire:model.live.debounce.300ms="search"
            placeholder="Buscar por nombre o correo..."
            class="w-full max-w-xs"
        />

        <select wire:model.live="roleFilter" class="field-input mt-0 w-full md:w-auto">
            <option value="">Todos los roles</option>
            @foreach ($roles as $role)
                <option value="{{ $role->name }}">{{ $role->label }}</option>
            @endforeach
        </select>
    </div>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Nombre</th>
                    <th class="table-header-cell">Correo</th>
                    <th class="table-header-cell">Roles</th>
                    <th class="table-header-cell">Vinculación</th>
                    <th class="table-header-cell">Estado</th>
                    <th class="table-header-cell text-right">Acciones</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($users as $user)
                    <tr wire:key="user-{{ $user->id }}" class="table-row">
                        <td class="table-cell">{{ $user->name }}</td>
                        <td class="table-cell text-text-secondary">{{ $user->email }}</td>
                        <td class="table-cell text-text-secondary">
                            {{ $user->roles->pluck('label')->join(', ') ?: '—' }}
                        </td>
                        <td class="table-cell">
                            @php $needsEmploymentType = $user->hasRole(\App\Enums\RoleName::Teacher) || $user->hasRole(\App\Enums\RoleName::Leader); @endphp
                            @if ($user->employment_type)
                                <span class="text-text-secondary">{{ \App\Enums\EmploymentType::from($user->employment_type)->label() }}</span>
                                @if ($user->employment_starts_at || $user->employment_ends_at)
                                    <br>
                                    <span class="text-xs text-text-secondary">
                                        {{ $user->employment_starts_at?->toReadable() ?? '—' }} a {{ $user->employment_ends_at?->toReadable() ?? '—' }}
                                    </span>
                                @endif
                            @elseif ($needsEmploymentType)
                                <span class="inline-flex items-center gap-1 text-status-warning">
                                    <x-icon name="alert-circle" class="h-4 w-4 shrink-0" /> Sin definir
                                </span>
                            @else
                                <span class="text-text-secondary">—</span>
                            @endif
                        </td>
                        <td class="table-cell">
                            <x-active-badge :active="$user->is_active" />
                        </td>
                        <td class="table-cell text-right">
                            <a href="{{ route('admin.users.edit', [$user, 'search' => $search, 'roleFilter' => $roleFilter]) }}" class="btn-text">Editar</a>

                            @if (! auth()->user()->is($user))
                                @if ($user->is_active)
                                    <button
                                        type="button"
                                        class="btn-text ml-4 text-text-secondary"
                                        @click="$dispatch('confirm-modal', {
                                            title: 'Desactivar usuario',
                                            body: '¿Desactivar a <strong>{{ e($user->name) }}</strong>? No podrá iniciar sesión mientras esté desactivado.',
                                            confirmLabel: 'Desactivar',
                                            variant: 'warning',
                                            action: () => $wire.toggleActive({{ $user->id }}),
                                        })"
                                    >
                                        Desactivar
                                    </button>
                                @else
                                    <button type="button" wire:click="toggleActive({{ $user->id }})" class="btn-text ml-4 text-text-secondary">
                                        Activar
                                    </button>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">
                            <x-empty-state icon="document" title="No hay usuarios registrados" description='Usa el botón "Nuevo usuario" para crear el primero.' />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $users->links() }}
    </div>
</div>
