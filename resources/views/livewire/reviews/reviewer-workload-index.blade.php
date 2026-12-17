<div>
    <h1 class="mb-6 page-title">Carga de revisores</h1>

    <p class="section-subtitle">
        Solo docentes con al menos un revisor asignado aparecen aquí — sin ninguno, todo sigue el orden normal: líder, coordinación, administrador.
    </p>

    <div class="table-shell">
        <table class="min-w-full divide-y divide-border-subtle">
            <thead>
                <tr>
                    <th class="table-header-cell">Revisor</th>
                    <th class="table-header-cell text-right">Asignadas</th>
                    <th class="table-header-cell text-right">Pendientes</th>
                    <th class="table-header-cell text-right">Decididas</th>
                    <th class="table-header-cell">Pendiente más antigua</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border-subtle">
                @forelse ($workload as $row)
                    <tr class="table-row">
                        <td class="table-cell">{{ $row['reviewer']->name }}</td>
                        <td class="table-cell text-right">{{ $row['assigned'] }}</td>
                        <td class="table-cell text-right">{{ $row['pending'] }}</td>
                        <td class="table-cell text-right">{{ $row['decided'] }}</td>
                        <td class="table-cell text-text-secondary">
                            {{ $row['oldest_pending_submitted_at'] ? \Illuminate\Support\Carbon::parse($row['oldest_pending_submitted_at'])->toReadable() : '—' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5">
                            <x-empty-state icon="users" title="Sin revisores asignados" description="Todavía no hay ningún entregable con un revisor asignado." />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
