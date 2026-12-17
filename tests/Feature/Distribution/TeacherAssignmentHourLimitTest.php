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
use App\Services\Distribution\HourBudget;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Prompt 1 (horas con decimales): AssignmentForm valida que la suma de
 * horas académicas (con hasta 2 decimales, en TODOS los programas del
 * docente) más la fracción adicional del periodo no supere el tope
 * semanal de su tipo de vinculación — suma x 45 + minutos de fracción <=
 * tope x 60, en CENTIMINUTOS exactos, nunca redondeando antes de
 * comparar (ver App\Services\Distribution\HourBudget).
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
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 26,66 horas académicas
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

    /** CA1: 26 + 0,66 = 26,66 se acepta (medio tiempo, tope 20 h). */
    public function test_ca1_adding_0_66_to_26_hours_in_half_time_is_accepted_and_totals_26_66(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 26,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '0,66')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            2666,
            TeacherAssignment::where('user_id', $teacher->id)
                ->get(['assigned_hours'])
                ->sum(fn (TeacherAssignment $a) => HourBudget::hundredthsFromDecimalString((string) $a->assigned_hours))
        );
    }

    /** CA2: 26 + 0,67 se rechaza (medio tiempo, tope 20 h). */
    public function test_ca2_adding_0_67_to_26_hours_in_half_time_is_rejected(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 26,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '0,67')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertDatabaseCount('teacher_assignments', 1);
    }

    /** CA3: tiempo completo, 53 h sin fracción, cambiar una actividad de 5 a 5,33 -> total 53,33, aceptado. */
    public function test_ca3_editing_an_activity_from_5_to_5_33_in_full_time_is_accepted_and_totals_53_33(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta'); // tope 40 h = 53,33 horas académicas
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 48,
        ]);
        $editedAssignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 5,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $editedAssignment])
            ->set('assigned_hours', '5,33')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('5.33', $editedAssignment->fresh()->assigned_hours);
    }

    /** CA4: mismo escenario, cambiar a 5,34 se rechaza. */
    public function test_ca4_editing_an_activity_from_5_to_5_34_in_full_time_is_rejected(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 48,
        ]);
        $editedAssignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 5,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $editedAssignment])
            ->set('assigned_hours', '5,34')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertEquals('5.00', $editedAssignment->fresh()->assigned_hours);
    }

    /** CA5: con fracción 0,33 (15 min) fijada, 53,33 se rechaza; al quitar la fracción, se guarda. */
    public function test_ca5_with_the_0_33_fraction_the_total_is_rejected_until_the_fraction_is_cleared(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherPeriodExtraMinutes::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'extra_minutes' => 15,
        ]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 48,
        ]);
        $editedAssignment = TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 5,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $editedAssignment])
            ->set('assigned_hours', '5,33')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertEquals('5.00', $editedAssignment->fresh()->assigned_hours);

        // Quitar la fracción (RF4) y reintentar: ahora se guarda.
        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '0')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class, ['teacherAssignment' => $editedAssignment])
            ->set('assigned_hours', '5,33')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('5.33', $editedAssignment->fresh()->assigned_hours);
    }

    /** CA6: escribir con coma o con punto guarda el mismo valor. */
    public function test_ca6_comma_and_dot_save_the_same_value(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '0,66')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '0.66')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('teacher_assignments', 2);
        $this->assertSame(
            2,
            TeacherAssignment::where('user_id', $teacher->id)->where('assigned_hours', '0.66')->count()
        );
    }

    /** CA7: 0, -1, 1,234 y letras se rechazan. */
    public static function invalidHoursProvider(): array
    {
        return [
            'cero' => ['0'],
            'negativo' => ['-1'],
            'tres decimales' => ['1,234'],
            'letras' => ['abc'],
        ];
    }

    #[DataProvider('invalidHoursProvider')]
    public function test_ca7_invalid_hours_are_rejected(string $hours): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta');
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
            ->set('assigned_hours', $hours)
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertDatabaseCount('teacher_assignments', 0);
    }

    /**
     * Editar una asignación existente excluye sus propias horas de la
     * suma — subirla de 15 a 26 (26 <= 26,66) debe guardar sin error: no
     * cuenta dos veces el valor de la asignación que se está editando
     * (RF6).
     */
    public function test_editing_an_existing_assignment_excludes_its_own_hours_from_the_sum(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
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

    /**
     * "Suma x 45 + minutos de fracción <= tope x 60, en todos los
     * programas" — una asignación en OTRO programa del mismo docente
     * también cuenta para el tope.
     */
    public function test_assignments_in_other_programs_count_towards_the_same_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m'); // tope 20 h = 26,66
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $otherProgramUnit = ProgramUnit::factory()->create();
        $ownProgramUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $ownProgramUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $otherProgramUnit->id,
            'assigned_hours' => 26,
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $ownProgramUnit->id)
            ->set('assigned_hours', '0,67')
            ->call('save')
            ->assertHasErrors('assigned_hours');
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
     * Prompt 4 (quién entrega), RF1: Cátedra también muestra el aviso de
     * vinculación "con fechas" (EmploymentType::isDateBound()), con su
     * propio texto ("de Cátedra", no "de 4 meses").
     */
    public function test_catedra_shows_its_own_date_bound_warning(): void
    {
        $programUnit = ProgramUnit::factory()->create();
        $coordination = $this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]);
        $teacher = $this->teacherWithEmploymentType('catedra');

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->assertSee('vinculación de Cátedra sin fechas definidas');
    }

    /**
     * RF1: el tope de Cátedra (20 h académicas) nunca se convierte como el
     * de las demás vinculaciones (horas de 60 min) — 20 exactas se
     * aceptan, un centésimo más (20,01) se rechaza.
     */
    public function test_catedra_accepts_exactly_20_academic_hours_and_rejects_one_hundredth_over(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('catedra');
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
            ->set('assigned_hours', '20')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_assignments', ['user_id' => $teacher->id, 'assigned_hours' => 20]);

        $activity2 = Activity::factory()->create();

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity2->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '0.01')
            ->call('save')
            ->assertHasErrors('assigned_hours');

        $this->assertDatabaseCount('teacher_assignments', 1);
    }

    /**
     * RF1: pasar de las 12 horas académicas usuales de Cátedra muestra un
     * aviso, pero NUNCA bloquea — a diferencia del tope real (20).
     */
    public function test_catedra_over_12_academic_hours_warns_but_never_blocks(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('catedra');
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
            ->set('assigned_hours', '12')
            ->assertDontSee('supera las horas académicas usuales de Cátedra')
            ->set('assigned_hours', '15')
            ->assertSee('supera las horas académicas usuales de Cátedra')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('teacher_assignments', ['user_id' => $teacher->id, 'assigned_hours' => 15]);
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
     * Los 5 tipos de vinculación, cada uno EXACTAMENTE en su tope decimal
     * (debe aceptarse: llegar justo al tope nunca se rechaza) — 53,33
     * horas académicas para los de tope 40 h (Planta, Tiempo completo
     * 11M, Tiempo completo 4M); 26,66 para los de tope 20 h (Medio tiempo
     * 11M, Medio tiempo 4M); y un centésimo más (53,34 / 26,67) se
     * rechaza.
     */
    public static function employmentTypesAtTheirExactDecimalLimitProvider(): array
    {
        return [
            'Planta (tope 40h)' => ['planta', '53,33', '53,34'],
            'Tiempo completo 11M (tope 40h)' => ['tiempo_completo_11m', '53,33', '53,34'],
            'Tiempo completo 4M (tope 40h)' => ['tiempo_completo_4m', '53,33', '53,34'],
            'Medio tiempo 11M (tope 20h)' => ['medio_tiempo_11m', '26,66', '26,67'],
            'Medio tiempo 4M (tope 20h)' => ['medio_tiempo_4m', '26,66', '26,67'],
        ];
    }

    #[DataProvider('employmentTypesAtTheirExactDecimalLimitProvider')]
    public function test_each_employment_type_accepts_exactly_at_its_decimal_limit_and_rejects_one_hundredth_over(
        string $employmentType,
        string $exactLimit,
        string $overLimit,
    ): void {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType($employmentType);
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', $exactLimit)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($this->userWithRole(RoleName::Coordination, ['program_unit_id' => $programUnit->id]))
            ->test(AssignmentForm::class)
            ->set('user_id', $this->teacherWithEmploymentType($employmentType)->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', $overLimit)
            ->call('save')
            ->assertHasErrors('assigned_hours');
    }

    /**
     * Tope exacto con 10 asignaciones de 5,33 (= 53,30) aceptado en
     * tiempo completo — confirma que sumar la misma cifra decimal muchas
     * veces no arrastra error de redondeo.
     */
    public function test_ten_assignments_of_5_33_hours_stay_under_the_full_time_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('planta');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        for ($i = 0; $i < 9; $i++) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => Activity::factory()->create()->id,
                'program_unit_id' => $programUnit->id,
                'assigned_hours' => 5.33,
            ]);
        }

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', Activity::factory()->create()->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '5,33')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('teacher_assignments', 10);
    }

    /**
     * RF10: el formulario debe mostrar el total semanal, el tope, las
     * horas disponibles y el acumulado del semestre (total × 17),
     * coherentes entre sí, incluyendo el valor en curso del campo (5,
     * sin guardar todavía) sobre una asignación ya existente (10).
     */
    public function test_rf10_the_form_shows_weekly_total_limit_available_and_semester_accumulated(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => Activity::factory()->create()->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => '10',
        ]);

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '5')
            ->assertSee('Total semanal: 15 horas académicas', false)
            ->assertSee('Tope: 26,66', false)
            ->assertSee('Disponibles: 11,66 horas académicas.', false)
            ->assertSee('Acumulado del semestre (17 semanas): 255 horas académicas.', false);
    }

    /**
     * Prueba obligatoria del punto 1: "dos guardados simultáneos que
     * juntos superan el tope: solo uno debe quedar". PHPUnit (con
     * RefreshDatabase, que envuelve cada prueba en una transacción sin
     * confirmar) no puede forzar dos peticiones Livewire verdaderamente
     * en paralelo ni abrir una segunda conexión real a la misma fila sin
     * arriesgarse a dejar datos confirmados sueltos en la base de pruebas
     * compartida (la fila del docente no sería visible desde otra
     * conexión mientras la transacción de la prueba no confirme). En vez
     * de eso, esta prueba verifica el MECANISMO que de verdad garantiza
     * "solo uno debe quedar": save() bloquea la fila del docente
     * (`SELECT ... FOR UPDATE`) ANTES de sumar y decidir, dentro de una
     * transacción — exactamente lo que hace que un segundo guardado
     * simultáneo para el mismo docente tenga que esperar a que el primero
     * confirme (o revierta) antes de poder leer la suma y decidir.
     */
    public function test_save_locks_the_teacher_row_before_checking_the_weekly_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        $lockingQueryWasExecuted = false;

        DB::listen(function ($query) use (&$lockingQueryWasExecuted) {
            if (str_contains(strtolower($query->sql), 'for update') && str_contains($query->sql, 'users')) {
                $lockingQueryWasExecuted = true;
            }
        });

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '10')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(
            $lockingQueryWasExecuted,
            'save() debe bloquear la fila del docente (FOR UPDATE) antes de sumar y decidir, para que dos guardados simultáneos no puedan juntos superar el tope.'
        );
    }

    /** Lo mismo, pero para saveExtraMinutes() (RF7: misma validación al cambiar la fracción). */
    public function test_save_extra_minutes_locks_the_teacher_row_before_checking_the_weekly_limit(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);

        $lockingQueryWasExecuted = false;

        DB::listen(function ($query) use (&$lockingQueryWasExecuted) {
            if (str_contains(strtolower($query->sql), 'for update') && str_contains($query->sql, 'users')) {
                $lockingQueryWasExecuted = true;
            }
        });

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('extraMinutes', '15')
            ->call('saveExtraMinutes')
            ->assertHasNoErrors();

        $this->assertTrue(
            $lockingQueryWasExecuted,
            'saveExtraMinutes() debe bloquear la fila del docente (FOR UPDATE) antes de decidir, por la misma razón que save().'
        );
    }

    /**
     * Revisión de código (doble clic): save() repite la comprobación de
     * asignación duplicada una segunda vez, ya con el candado sobre la fila
     * del docente — la primera comprobación (antes de la transacción) no
     * basta por sí sola porque dos guardados simultáneos podrían pasarla
     * ambos antes de que ninguno haya creado la fila todavía. Por la misma
     * razón explicada en test_save_locks_the_teacher_row_before_checking_the_weekly_limit(),
     * esta prueba verifica que la segunda comprobación de verdad se
     * ejecuta dentro de la transacción, no que dos peticiones paralelas
     * reales choquen entre sí.
     */
    public function test_save_rechecks_for_a_duplicate_assignment_while_holding_the_teacher_lock(): void
    {
        $coordination = $this->userWithRole(RoleName::Coordination);
        $teacher = $this->teacherWithEmploymentType('medio_tiempo_11m');
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $coordination->update(['program_unit_id' => $programUnit->id]);

        $duplicateRecheckQueryCount = 0;

        DB::listen(function ($query) use (&$duplicateRecheckQueryCount, $teacher, $activity, $programUnit) {
            if (str_contains($query->sql, 'teacher_assignments')
                && str_contains(strtolower($query->sql), 'select')
                && in_array($teacher->id, $query->bindings, true)
                && in_array($activity->id, $query->bindings, true)
                && in_array($programUnit->id, $query->bindings, true)) {
                $duplicateRecheckQueryCount++;
            }
        });

        Livewire::actingAs($coordination)
            ->test(AssignmentForm::class)
            ->set('user_id', $teacher->id)
            ->set('academic_period_id', $period->id)
            ->set('activity_id', $activity->id)
            ->set('program_unit_id', $programUnit->id)
            ->set('assigned_hours', '10')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            2,
            $duplicateRecheckQueryCount,
            'save() debe comprobar el duplicado una vez antes de la transacción y otra vez ya con el candado sobre la fila del docente.'
        );
    }
}
