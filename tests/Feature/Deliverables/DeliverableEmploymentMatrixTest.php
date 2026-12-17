<?php

namespace Tests\Feature\Deliverables;

use App\Enums\AcademicPeriodStatus;
use App\Enums\EvidenceStatus;
use App\Enums\RoleName;
use App\Livewire\Deliverables\DeliverableForm;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Role;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\ComplianceCalculator;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt 4 (quién entrega): un test por cada criterio de aceptación CA1-CA7
 * del prompt, usando los mismos números que docs/reglas-sigae.md donde el
 * criterio los menciona explícitamente (CA1/CA2/CA3), y una población más
 * chica donde el criterio solo describe el mecanismo (CA4-CA7) — nunca el
 * dataset real del director (nombres/cuentas reales nunca se tocan).
 */
class DeliverableEmploymentMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->roles()->attach(Role::where('name', RoleName::Administrator->value)->first());

        return $user;
    }

    private function teacher(string $employmentType): User
    {
        $user = User::factory()->create(['is_active' => true, 'employment_type' => $employmentType]);
        $user->roles()->attach(Role::where('name', RoleName::Teacher->value)->first());

        return $user;
    }

    /**
     * @return Collection<int, User>
     */
    private function teachersWithAssignment(int $count, string $employmentType, Activity $activity, AcademicPeriod $period): Collection
    {
        $teachers = new Collection();

        for ($i = 0; $i < $count; $i++) {
            $teacher = $this->teacher($employmentType);
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'activity_id' => $activity->id,
                'academic_period_id' => $period->id,
            ]);
            $teachers->push($teacher);
        }

        return $teachers;
    }

    private function baseFormState(string $name): array
    {
        return [
            'name' => $name,
            'periodicity_type' => 'single',
            'opens_at' => now()->toDateTimeString(),
            'due_at' => now()->addWeek()->toDateTimeString(),
            'allowed_evidence_types' => ['file'],
        ];
    }

    /**
     * CA1: Capacitación docente 2027-1 — la tabla OBLIGATORIEDAD de
     * reglas-sigae.md dice Planta=O, T.completo=O, M.tiempo=P, Cátedra=P;
     * con el headcount real (29 TC11M + 7 MT11M + 28 MT4M = 64), eso da
     * 29 obligatorios (TC11M, el único "T.completo" presente) y 35
     * opcionales (MT11M+MT4M, ambos "M.tiempo").
     */
    public function test_ca1_capacitacion_2027_1_splits_29_mandatory_and_35_optional_by_employment_type(): void
    {
        $admin = $this->admin();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active, 'name' => '2027-1']);
        $activity = Activity::factory()->create(['name' => 'Capacitación docente']);

        $tc11m = $this->teachersWithAssignment(29, 'tiempo_completo_11m', $activity, $period);
        $mt11m = $this->teachersWithAssignment(7, 'medio_tiempo_11m', $activity, $period);
        $mt4m = $this->teachersWithAssignment(28, 'medio_tiempo_4m', $activity, $period);

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set(array_merge($this->baseFormState('Capacitación docente 2027-1'), [
                'academic_period_id' => $period->id,
                'scope_type' => 'activity',
                'activity_id' => $activity->id,
                'recipient_mode' => 'activity_hours',
            ]))
            ->set('employmentRules', [
                'planta' => 'mandatory',
                'tiempo_completo_11m' => 'mandatory',
                'medio_tiempo_11m' => 'optional',
                'tiempo_completo_4m' => 'mandatory',
                'medio_tiempo_4m' => 'optional',
                'catedra' => 'optional',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Capacitación docente 2027-1')->firstOrFail();

        $this->assertEquals(64, $deliverable->recipients()->count());
        $this->assertEquals(29, $deliverable->recipients()->wherePivot('is_mandatory', true)->count());
        $this->assertEquals(35, $deliverable->recipients()->wherePivot('is_mandatory', false)->count());

        foreach ($tc11m as $teacher) {
            $this->assertTrue($deliverable->recipientIsMandatory($teacher->id));
        }
        foreach ($mt11m->merge($mt4m) as $teacher) {
            $this->assertFalse($deliverable->recipientIsMandatory($teacher->id));
        }
    }

    /**
     * CA2: Comité Curricular (participación) — Cátedra=N ("No aplica") en
     * la tabla de reglas-sigae.md, a diferencia de los otros 3 tipos. El
     * docente de Cátedra queda excluido en silencio (RF3), no como
     * "opcional".
     */
    public function test_ca2_comite_curricular_excludes_the_catedra_teacher_as_not_applicable(): void
    {
        $admin = $this->admin();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create(['name' => 'Comité Curricular']);

        $regular = $this->teachersWithAssignment(3, 'tiempo_completo_11m', $activity, $period);
        $catedraTeacher = $this->teachersWithAssignment(1, 'catedra', $activity, $period)->first();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set(array_merge($this->baseFormState('Comité Curricular (participación)'), [
                'academic_period_id' => $period->id,
                'scope_type' => 'activity',
                'activity_id' => $activity->id,
                'recipient_mode' => 'activity_hours',
            ]))
            ->set('employmentRules', [
                'planta' => 'mandatory',
                'tiempo_completo_11m' => 'mandatory',
                'medio_tiempo_11m' => 'mandatory',
                'tiempo_completo_4m' => 'mandatory',
                'medio_tiempo_4m' => 'mandatory',
                'catedra' => 'not_applicable',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Comité Curricular (participación)')->firstOrFail();

        $this->assertEquals(3, $deliverable->recipients()->count());
        $this->assertFalse($deliverable->recipients()->whereKey($catedraTeacher->id)->exists());
        foreach ($regular as $teacher) {
            $this->assertTrue($deliverable->recipientIsMandatory($teacher->id));
        }
    }

    /**
     * CA3: Informe PIERA — Cátedra=O en la tabla (a diferencia de Comité
     * Curricular), así que el mismo docente de Cátedra del test anterior
     * sí queda incluido, y obligatorio, aquí.
     */
    public function test_ca3_piera_includes_the_catedra_teacher_as_mandatory(): void
    {
        $admin = $this->admin();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create(['name' => 'Informe PIERA']);

        $regular = $this->teachersWithAssignment(3, 'tiempo_completo_11m', $activity, $period);
        $catedraTeacher = $this->teachersWithAssignment(1, 'catedra', $activity, $period)->first();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set(array_merge($this->baseFormState('Informe PIERA'), [
                'academic_period_id' => $period->id,
                'scope_type' => 'activity',
                'activity_id' => $activity->id,
                'recipient_mode' => 'activity_hours',
            ]))
            ->set('employmentRules', [
                'planta' => 'mandatory',
                'tiempo_completo_11m' => 'mandatory',
                'medio_tiempo_11m' => 'mandatory',
                'tiempo_completo_4m' => 'mandatory',
                'medio_tiempo_4m' => 'mandatory',
                'catedra' => 'mandatory',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Informe PIERA')->firstOrFail();

        $this->assertEquals(4, $deliverable->recipients()->count());
        $this->assertTrue($deliverable->recipients()->whereKey($catedraTeacher->id)->exists());
        $this->assertTrue($deliverable->recipientIsMandatory($catedraTeacher->id));
    }

    /**
     * CA4: un entregable (F-DC-26) dirigido a "todos los docentes activos"
     * (RF2-b, recipient_mode='all_active') llega también a un docente sin
     * ninguna hora asignada en la actividad "Orientación de curso" — a
     * diferencia de 'activity_hours', esta base nunca depende de
     * TeacherAssignment.
     */
    public function test_ca4_all_active_mode_reaches_a_teacher_without_hours_in_orientacion_de_curso(): void
    {
        $admin = $this->admin();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $activity = Activity::factory()->create(['name' => 'Orientación de curso']);

        $teacherWithHours = $this->teachersWithAssignment(1, 'tiempo_completo_11m', $activity, $period)->first();
        $teacherWithoutHours = $this->teacher('tiempo_completo_11m');

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set(array_merge($this->baseFormState('F-DC-26'), [
                'academic_period_id' => $period->id,
                'scope_type' => 'activity',
                'activity_id' => $activity->id,
                'recipient_mode' => 'all_active',
            ]))
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'F-DC-26')->firstOrFail();

        $this->assertTrue($deliverable->recipients()->whereKey($teacherWithHours->id)->exists());
        $this->assertTrue($deliverable->recipients()->whereKey($teacherWithoutHours->id)->exists());
    }

    /**
     * CA5 (RF9): 3 de 4 entregables obligatorios no exentos aprobados ->
     * 75%. Un quinto obligatorio Exento y dos opcionales sin entregar no
     * alteran ese número (ver ComplianceCalculator, denominador =
     * obligatorios no exentos).
     */
    public function test_ca5_three_of_four_approved_mandatory_plus_one_exempt_and_two_optional_undelivered_shows_75_percent(): void
    {
        $teacher = $this->teacher('tiempo_completo_11m');

        $m1 = Deliverable::factory()->create(['is_mandatory' => true, 'weight_percentage' => null]);
        $m2 = Deliverable::factory()->create(['is_mandatory' => true, 'weight_percentage' => null]);
        $m3 = Deliverable::factory()->create(['is_mandatory' => true, 'weight_percentage' => null]);
        $m4 = Deliverable::factory()->create(['is_mandatory' => true, 'weight_percentage' => null]);
        $exempt = Deliverable::factory()->create(['is_mandatory' => true, 'weight_percentage' => null]);
        $opt1 = Deliverable::factory()->create(['is_mandatory' => false, 'weight_percentage' => null]);
        $opt2 = Deliverable::factory()->create(['is_mandatory' => false, 'weight_percentage' => null]);

        foreach ([$m1, $m2, $m3, $m4, $exempt] as $deliverable) {
            $deliverable->recipients()->attach($teacher->id, ['is_mandatory' => true]);
        }
        foreach ([$opt1, $opt2] as $deliverable) {
            $deliverable->recipients()->attach($teacher->id, ['is_mandatory' => false]);
        }

        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $m1->id, 'status' => EvidenceStatus::Approved]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $m2->id, 'status' => EvidenceStatus::Approved]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $m3->id, 'status' => EvidenceStatus::Approved]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $m4->id, 'status' => EvidenceStatus::Pending]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $exempt->id, 'status' => EvidenceStatus::Exempt]);
        // $opt1/$opt2 quedan sin ninguna evidencia: "no entregado (opcional)", nunca cuentan.

        $result = ComplianceCalculator::forUser(
            $teacher,
            collect([$m1, $m2, $m3, $m4, $exempt, $opt1, $opt2]),
            $teacher->evidences()->get()
        );

        $this->assertEquals(75.0, $result['percentage']);
        $this->assertEquals(3, $result['approved']);
        $this->assertEquals(4, $result['total']);
    }

    /**
     * CA6: un entregable dirigido a "docentes con horas en Emprendimiento"
     * (RF2-a, recipient_mode='activity_hours') llega solo a ellos — un
     * docente con horas en OTRA actividad, con la misma vinculación, no lo
     * recibe.
     */
    public function test_ca6_activity_hours_mode_reaches_only_teachers_with_hours_in_emprendimiento(): void
    {
        $admin = $this->admin();
        $period = AcademicPeriod::factory()->create(['status' => AcademicPeriodStatus::Active]);
        $emprendimiento = Activity::factory()->create(['name' => 'Emprendimiento']);
        $otherActivity = Activity::factory()->create();

        $inScope = $this->teachersWithAssignment(1, 'tiempo_completo_11m', $emprendimiento, $period)->first();
        $outOfScope = $this->teachersWithAssignment(1, 'tiempo_completo_11m', $otherActivity, $period)->first();

        Livewire::actingAs($admin)
            ->test(DeliverableForm::class)
            ->set(array_merge($this->baseFormState('Entregable de Emprendimiento'), [
                'academic_period_id' => $period->id,
                'scope_type' => 'activity',
                'activity_id' => $emprendimiento->id,
                'recipient_mode' => 'activity_hours',
            ]))
            ->call('save')
            ->assertHasNoErrors();

        $deliverable = Deliverable::where('name', 'Entregable de Emprendimiento')->firstOrFail();

        $this->assertTrue($deliverable->recipients()->whereKey($inScope->id)->exists());
        $this->assertFalse($deliverable->recipients()->whereKey($outOfScope->id)->exists());
    }

    /**
     * CA7: la migración de datos 2026_12_17_000005 no debe recalcular ni
     * perder destinatarios ya existentes — simula el estado "antes" de
     * F-DC-26 (recipient_mode='all', 64 destinatarios, is_mandatory=true,
     * sin filas de employment_rules) y confirma que, tras up(), sigue
     * teniendo 64 destinatarios obligatorios.
     */
    private function migration(): object
    {
        return require database_path('migrations/2026_12_17_000005_widen_recipient_mode_and_backfill_employment_rules.php');
    }

    public function test_ca7_migration_backfill_keeps_f_dc_26s_64_mandatory_recipients(): void
    {
        $commitment = CrossCuttingCommitment::factory()->create();
        $deliverable = Deliverable::factory()->create([
            'name' => 'F-DC-26',
            'activity_id' => null,
            'cross_cutting_commitment_id' => $commitment->id,
            'is_mandatory' => true,
        ]);

        $teachers = [];
        for ($i = 0; $i < 64; $i++) {
            $teachers[] = $this->teacher('tiempo_completo_11m');
        }
        foreach ($teachers as $teacher) {
            $deliverable->recipients()->attach($teacher->id, ['is_mandatory' => true]);
        }

        // RefreshDatabase ya corrió esta misma migración de datos sobre un
        // esquema vacío al crear $deliverable (vía DeliverableFactory) — se
        // simula aquí el estado "antes" solo para ESTE entregable, antes de
        // volver a invocar up() con los 64 destinatarios ya puestos.
        DB::table('deliverable_employment_rules')->where('deliverable_id', $deliverable->id)->delete();
        DB::table('deliverables')->where('id', $deliverable->id)->update(['recipient_mode' => 'all']);

        $this->migration()->up();

        $deliverable->refresh();
        $this->assertEquals('all_active', $deliverable->recipient_mode);
        $this->assertEquals(64, $deliverable->recipients()->count());
        $this->assertEquals(64, $deliverable->recipients()->wherePivot('is_mandatory', true)->count());

        $rules = DB::table('deliverable_employment_rules')->where('deliverable_id', $deliverable->id)->pluck('rule', 'employment_type');
        $this->assertCount(6, $rules);
        $this->assertTrue($rules->every(fn (string $rule) => $rule === 'mandatory'));
    }
}
