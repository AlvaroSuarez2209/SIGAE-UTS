<?php

namespace App\Livewire\Admin;

use App\Enums\EmploymentType;
use App\Models\EmploymentTypeHourLimit;
use App\Services\Distribution\HourBudget;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Pantalla sencilla para editar los topes semanales de horas por tipo de
 * vinculación — accesible a Administrador y Coordinación. Los 5 tipos de
 * vinculación son un conjunto fijo (ver migración
 * 2026_11_06_000003_create_employment_type_hour_limits_table, ampliada en
 * 2026_12_08_000002 con Tiempo completo 4M), así que esta pantalla solo
 * edita filas existentes: nunca crea ni borra ninguna.
 */
#[Layout('layouts.app')]
#[Title('Topes de horas por vinculación')]
class EmploymentTypeHourLimitIndex extends Component
{
    /** @var array<int, string> */
    public array $weeklyHourLimits = [];

    /**
     * Prompt 4 (quién entrega), RF1: aviso previo no bloqueante — hoy solo
     * Cátedra trae un valor por defecto, pero el campo es editable para
     * cualquier vinculación (ver AssignmentForm::weeklySummary(), que no
     * distingue por tipo, solo por si warning_hour_limit es null). '' es
     * "sin aviso configurado".
     *
     * @var array<int, string>
     */
    public array $warningHourLimits = [];

    public function mount(): void
    {
        Gate::authorize('viewAny', EmploymentTypeHourLimit::class);

        $this->weeklyHourLimits = EmploymentTypeHourLimit::query()
            ->pluck('weekly_hour_limit', 'id')
            ->map(fn ($value) => (string) $value)
            ->all();

        $this->warningHourLimits = EmploymentTypeHourLimit::query()
            ->pluck('warning_hour_limit', 'id')
            ->map(fn ($value) => $value === null ? '' : (string) $value)
            ->all();
    }

    public function save(int $limitId): void
    {
        $limit = EmploymentTypeHourLimit::findOrFail($limitId);

        Gate::authorize('update', $limit);

        $this->validate([
            "weeklyHourLimits.{$limitId}" => ['required', 'integer', 'min:1'],
            "warningHourLimits.{$limitId}" => ['nullable', 'integer', 'min:1', "lt:weeklyHourLimits.{$limitId}"],
        ], [
            "weeklyHourLimits.{$limitId}.required" => 'El tope semanal de horas es obligatorio.',
            "weeklyHourLimits.{$limitId}.integer" => 'El tope semanal de horas debe ser un número entero.',
            "weeklyHourLimits.{$limitId}.min" => 'El tope semanal de horas debe ser mayor que cero.',
            "warningHourLimits.{$limitId}.integer" => 'El aviso previo debe ser un número entero.',
            "warningHourLimits.{$limitId}.min" => 'El aviso previo debe ser mayor que cero.',
            "warningHourLimits.{$limitId}.lt" => 'El aviso previo debe ser menor que el tope semanal.',
        ]);

        $limit->update([
            'weekly_hour_limit' => (int) $this->weeklyHourLimits[$limitId],
            'warning_hour_limit' => $this->warningHourLimits[$limitId] === '' ? null : (int) $this->warningHourLimits[$limitId],
        ]);

        session()->flash('status', 'Tope de horas actualizado correctamente.');
    }

    /**
     * "= 53,33 h académicas = 2.400 min = 40 h" a partir del valor que hay
     * hoy en el campo (aunque no se haya guardado todavía) — null si ese
     * valor no pasaría la validación de save() (no es un entero positivo),
     * para no mostrar una equivalencia sin sentido. El tope semanal sigue
     * siendo un entero de horas de 60 min (ver save()); solo cambia cómo
     * se muestra su equivalencia en horas académicas con decimales
     * (prompt 1, RF8).
     */
    public function equivalenceFor(int $limitId): ?string
    {
        $value = $this->weeklyHourLimits[$limitId] ?? null;

        if (! is_numeric($value) || (int) $value != $value || (int) $value <= 0) {
            return null;
        }

        $weeklyHourLimit = (int) $value;
        $employmentType = EmploymentType::from(EmploymentTypeHourLimit::find($limitId)->employment_type);

        // RF1: Cátedra no convierte de horas de 60 min — el valor guardado
        // ya son horas académicas, así que su "equivalencia" es solo la
        // misma cifra en minutos (x45), sin una segunda cifra en "h" de 60
        // min (no aplica a esta vinculación).
        if ($employmentType->hasAcademicHourLimit()) {
            $minutes = $weeklyHourLimit * HourBudget::ACADEMIC_HOUR_MINUTES;

            return "= ".number_format($minutes, 0, ',', '.')." min (horas académicas de 45 min, nunca convertidas a horas de 60 min)";
        }

        $minutes = intdiv(HourBudget::weeklyLimitCentiminutes($weeklyHourLimit), 100);
        $academicHoursLabel = HourBudget::formatHundredthsAsDecimal(HourBudget::weeklyLimitHundredths($weeklyHourLimit));

        return "= {$academicHoursLabel} h académicas = ".number_format($minutes, 0, ',', '.')." min = {$weeklyHourLimit} h";
    }

    public function render()
    {
        $order = array_map(fn (EmploymentType $c) => $c->value, EmploymentType::cases());

        $limits = EmploymentTypeHourLimit::get()
            ->sortBy(fn (EmploymentTypeHourLimit $limit) => array_search($limit->employment_type, $order, true))
            ->values();

        return view('livewire.admin.employment-type-hour-limit-index', [
            'limits' => $limits,
            'labels' => collect(EmploymentType::cases())->mapWithKeys(fn (EmploymentType $c) => [$c->value => $c->label()]),
        ]);
    }
}
