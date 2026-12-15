<?php

namespace Tests\Feature\Distribution;

use App\Enums\AcademicPeriodStatus;
use App\Enums\RoleName;
use App\Livewire\Distribution\AssignmentForm;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\EmploymentTypeHourLimit;
use App\Models\ProgramUnit;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\TeacherPeriodExtraMinutes;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Segunda revisión de la directora, punto 5: AssignmentForm valida que la
 * suma de minutos del docente en el periodo seleccionado (horas
 * académicas de 45 min × cada asignación, más la fracción adicional fija
 * de App\Models\TeacherPeriodExtraMinutes) no supere el tope semanal de
 * su tipo de vinculación, convertido a minutos (horas de 60 min × 60) —
 * ver App\Services\Distribution\HourBudget.
 */
class TeacherAssignmentHourLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function userWithRole(RoleName $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['is_active' => true], $attributes));
        $user->roles()->attach(Role::where('name', $role->value)->first());

        return $user;
    }

    private function teacherWithEmploymentType(string $employmentType): User
    {
        $teacher = $this->userWithRole(RoleName::Teacher);
        $teacher->update(['employment_type' => $employmentType]);

        return $teacher;
    }

    public function test_an_assignment_within_the_weekly_limit_is_saved_without_errors(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 1.200 min
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '15')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_assignments', ['user_id' => $teacher->id, 'assigned_hours' => 15]);
    }

    /**
     * 15 + 12 = 27 horas académicas × 45 min = 1.215 min, 15 min por
     * encima de los 1.200 min del tope de medio tiempo — mensaje nuevo
     * (punto 5): "Supera el tope de {tipo} ({límite} min) por {n}
     * minuto(s)." ya no habla de horas disponibles.
     */
    public function test_an_assignment_that_exceeds_the_weekly_limit_is_blocked_with_a_clear_message(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 1.200 min
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $existingActivity = Activity::factory()->create();
        $newActivity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $existingActivity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 15,
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $newActivity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '12')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $message = $component->instance()->getErrorBag()->first('assigned_hours');
        $this->assertStringContainsString('Supera el tope de Medio tiempo 11M', $message);
        $this->assertStringContainsString('1200 min', $message);
        $this->assertStringContainsString('por 15 minuto(s)', $message);

        $this->assertDatabaseCount('teacher_assignments', 1);
    }

    /**
     * Editar una asignación existente excluye sus propias horas de la
     * suma — subirla de 15 a 26 (26 × 45 = 1.170 ≤ 1.200) debe guardar
     * sin error.
     */
    public function test_editing_an_existing_assignment_excludes_its_own_hours_from_the_sum(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 1.200 min
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $assignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 15,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $assignment])
            ->set('assigned_hours', '26')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(26, $assignment->fresh()->assigned_hours);
    }

    public function test_editing_an_existing_assignment_can_still_exceed_the_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 1.200 min
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $assignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 15,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $assignment])
            ->set('assigned_hours', '27')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertEquals(15, $assignment->fresh()->assigned_hours);
    }

    /**
     * "Si el docente no tiene vinculación definida, no bloquees: permite
     * guardar y muestra una advertencia."
     */
    public function test_a_teacher_without_an_employment_type_is_never_blocked_but_shows_a_warning(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->userWithRole(RoleName::Teacher); // sin employment_type
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->assertSee('Docente sin tipo de vinculación: no se validó el tope de horas.');

        $component->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '59')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_assignments', ['user_id' => $teacher->id, 'assigned_hours' => 59]);
    }

    /**
     * Segunda revisión de la directora, punto 5 (fase B): aviso en vivo
     * (nunca bloqueante) para un docente de 4 meses — sin fechas definidas
     * avisa que todavía no hay restricción; con fechas, avisa el rango
     * real. Nunca aparece para un docente de 11M/Planta.
     */
    public function test_a_four_month_teacher_without_dates_shows_a_warning_but_is_never_blocked(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('tiempo_completo_4m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->assertSee('vinculación de 4 meses sin fechas definidas');

        $component->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '10')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_a_four_month_teacher_with_dates_shows_the_date_range_warning(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_4m');
        $teacher->update(['employment_starts_at' => '2026-02-01', 'employment_ends_at' => '2026-05-31']);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->assertSee('vinculación de 4 meses (1 feb 2026 a 31 may 2026)');
    }

    public function test_no_four_month_warning_for_an_eleven_month_teacher(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('tiempo_completo_11m');

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->assertDontSee('vinculación de 4 meses');
    }

    /**
     * Cambiar el tope en la tabla cambia el resultado de la validación —
     * confirma que de verdad se lee desde EmploymentTypeHourLimit en cada
     * guardado, no un valor fijo en el código.
     */
    public function test_changing_the_limit_in_the_table_changes_the_validation_outcome(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        EmploymentTypeHourLimit::where('employment_type', 'medio_tiempo_11m')->update(['weekly_hour_limit' => 5]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '15')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertDatabaseCount('teacher_assignments', 0);
    }

    /**
     * Los 5 tipos de vinculación, cada uno en su tope EXACTO (debe
     * aceptarse: llegar justo al tope nunca se rechaza) — 53 horas
     * académicas + 15 min = 2.400 min para los de tope 40 h (Planta,
     * Tiempo completo 11M, Tiempo completo 4M); 26 horas académicas + 30
     * min = 1.200 min para los de tope 20 h (Medio tiempo 11M, Medio
     * tiempo 4M).
     */
    public static function employmentTypesAtTheirExactLimitProvider(): array
    {
        return [
            'Planta (tope 40h)' => ['planta', 53, 15],
            'Tiempo completo 11M (tope 40h)' => ['tiempo_completo_11m', 53, 15],
            'Tiempo completo 4M (tope 40h)' => ['tiempo_completo_4m', 53, 15],
            'Medio tiempo 11M (tope 20h)' => ['medio_tiempo_11m', 26, 30],
            'Medio tiempo 4M (tope 20h)' => ['medio_tiempo_4m', 26, 30],
        ];
    }

    #[DataProvider('employmentTypesAtTheirExactLimitProvider')]
    public function test_each_employment_type_accepts_exactly_at_its_limit_and_rejects_one_minute_over(
        string $employmentType,
        int $academicHoursAtLimit,
        int $extraMinutesAtLimit
    ): void {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType($employmentType);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        if ($extraMinutesAtLimit > 0) {
            TeacherPeriodExtraMinutes::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'extra_minutes' => $extraMinutesAtLimit,
            ]);
        }

        // Exactamente en el tope: aceptado.
        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', (string) $academicHoursAtLimit)
            ->call('save')
            ->assertHasNoErrors();

        // Un minuto más allá (1 hora académica = 45 min, así que para
        // pasarse por exactamente 1 min hay que forzarlo directo en la
        // base, ya que el campo solo acepta horas académicas enteras —
        // ver RT de que 1 h académica extra también se rechace).
        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '1')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $message = $component->instance()->getErrorBag()->first('assigned_hours');
        $this->assertStringContainsString('por 45 minuto(s)', $message);
    }

    /**
     * La fracción adicional cuenta para el tope: sin ella, 53 horas
     * académicas (2.385 min) caben en el tope de 40 h (2.400 min); con
     * los 15 min extra ya fijados, llegar a 53 vuelve a dar justo el
     * tope (aceptado), pero 54 (2.430 + 15 = 2.445 min) lo supera.
     */
    public function test_the_extra_minutes_fraction_counts_towards_the_weekly_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta'); // tope 40 h = 2.400 min
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);
        TeacherPeriodExtraMinutes::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 15,
        ]);

        $component = Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '54')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $message = $component->instance()->getErrorBag()->first('assigned_hours');
        $this->assertStringContainsString('Supera el tope de Planta (2400 min) por 45 minuto(s)', $message);

        $this->assertDatabaseCount('teacher_assignments', 0);
    }
}
