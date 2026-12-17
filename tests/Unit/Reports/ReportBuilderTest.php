<?php

namespace Tests\Unit\Reports;

use App\Enums\EvidenceStatus;
use App\Models\AcademicPeriod;
use App\Models\Activity;
use App\Models\CrossCuttingCommitment;
use App\Models\Deliverable;
use App\Models\Evidence;
use App\Models\Leadership;
use App\Models\ProgramUnit;
use App\Models\TeacherAssignment;
use App\Models\User;
use App\Services\Reports\ReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_report_lists_assignment_hours_only_as_information_and_computes_compliance(): void
    {
        $teacher = User::factory()->create(['name' => 'Ana Docente']);
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Clases teóricas']);
        $programUnit = ProgramUnit::factory()->create();

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
            'assigned_hours' => 5,
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'is_mandatory' => true,
        ]);

        Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $deliverable->id,
            'status' => EvidenceStatus::Approved,
        ]);

        $report = ReportBuilder::teacher($teacher, $period);

        $assignmentRow = $report['sections'][0]['rows'][0];
        $this->assertEquals('5', $assignmentRow[3]);

        $this->assertEquals('100%', $report['summary']['value']);
        $this->assertStringContainsString('1 de 1', $report['summary']['detail']);

        // El título (para pantalla/documento) sí lleva el nombre; el
        // identificador de archivo usa el ID en su lugar — dato personal
        // fuera del nombre del archivo descargable.
        $this->assertStringContainsString('Ana Docente', $report['title']);
        $this->assertStringContainsString((string) $teacher->id, $report['file_identifier']);
        $this->assertStringNotContainsString('Ana', $report['file_identifier']);
        $this->assertStringNotContainsString('Docente', $report['file_identifier']);
    }

    public function test_activity_report_computes_per_teacher_compliance_scoped_to_that_activity(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $teacherA = User::factory()->create(['name' => 'Teacher A']);
        $teacherB = User::factory()->create(['name' => 'Teacher B']);

        foreach ([$teacherA, $teacherB] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'is_mandatory' => true,
        ]);
        $deliverable->recipients()->attach([$teacherA->id, $teacherB->id]);

        Evidence::factory()->create(['user_id' => $teacherA->id, 'deliverable_id' => $deliverable->id, 'status' => EvidenceStatus::Approved]);
        Evidence::factory()->create(['user_id' => $teacherB->id, 'deliverable_id' => $deliverable->id, 'status' => EvidenceStatus::Pending]);

        $report = ReportBuilder::activity($activity->load('component'), $period);

        $complianceRows = collect($report['sections'][1]['rows'])->keyBy(0);

        $this->assertEquals('100%', $complianceRows['Teacher A'][3]);
        $this->assertEquals('0%', $complianceRows['Teacher B'][3]);
    }

    /**
     * Cuadro de seguimiento, punto 11: mismo hallazgo que
     * DashboardTest::test_leader_panel_compliance_never_counts_a_specific_mode_deliverable_against_a_non_recipient() —
     * este informe le pasaba a ComplianceCalculator TODOS los entregables
     * publicados de la actividad, sin filtrar por recipients(). Un
     * entregable en modo "específicos" del que un docente asignado a la
     * actividad NO es destinatario no debe contar en su denominador.
     */
    public function test_activity_report_never_counts_a_specific_mode_deliverable_against_a_non_recipient(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $recipientTeacher = User::factory()->create(['name' => 'Teacher A']);
        $nonRecipientTeacher = User::factory()->create(['name' => 'Teacher B']);

        foreach ([$recipientTeacher, $nonRecipientTeacher] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'is_mandatory' => true,
            'recipient_mode' => 'specific',
        ]);
        $deliverable->recipients()->attach($recipientTeacher->id);
        Evidence::factory()->create(['user_id' => $recipientTeacher->id, 'deliverable_id' => $deliverable->id, 'status' => EvidenceStatus::Approved]);

        $report = ReportBuilder::activity($activity->load('component'), $period);

        $complianceRows = collect($report['sections'][1]['rows'])->keyBy(0);

        $this->assertEquals('100%', $complianceRows['Teacher A'][3]);
        // Sin entregables obligatorios propios en esta actividad -> "Sin
        // entregables obligatorios", nunca "0%" (percentage = null, no 0).
        $this->assertEquals(0, $complianceRows['Teacher B'][1]);
        $this->assertEquals('Sin entregables obligatorios', $complianceRows['Teacher B'][3]);
    }

    public function test_cross_cutting_report_only_includes_deliverables_without_an_activity(): void
    {
        $period = AcademicPeriod::factory()->create();
        $commitment = CrossCuttingCommitment::factory()->create(['name' => 'Bienestar']);

        Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => null,
            'cross_cutting_commitment_id' => $commitment->id,
            'name' => 'Encuesta transversal',
        ]);

        // Un entregable normal de actividad en el mismo periodo no debe aparecer aquí.
        Deliverable::factory()->create(['academic_period_id' => $period->id]);

        $report = ReportBuilder::crossCutting($period);

        $names = collect($report['sections'][0]['rows'])->pluck(1);
        $this->assertTrue($names->contains('Encuesta transversal'));
        $this->assertCount(1, $report['sections'][0]['rows']);
    }

    /**
     * A diferencia de teacher(), estos 3 informes no identifican a ninguna
     * persona en su título (actividad/componente, compromiso transversal,
     * o solo el periodo — información institucional) — así que
     * file_identifier no necesita anonimizar nada, y describe lo mismo
     * que title.
     */
    public function test_activity_cross_cutting_and_consolidated_reports_have_no_personal_data_to_anonymize_in_the_file_name(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create(['name' => 'Clases teóricas'])->load('component');
        $commitment = CrossCuttingCommitment::factory()->create(['name' => 'Bienestar']);

        $activityReport = ReportBuilder::activity($activity, $period);
        $crossCuttingReport = ReportBuilder::crossCutting($period, $commitment);
        $consolidatedReport = ReportBuilder::consolidated($period);

        $this->assertArrayHasKey('file_identifier', $activityReport);
        $this->assertStringContainsString('Clases teóricas', $activityReport['file_identifier']);

        $this->assertArrayHasKey('file_identifier', $crossCuttingReport);
        $this->assertStringContainsString('Bienestar', $crossCuttingReport['file_identifier']);

        $this->assertArrayHasKey('file_identifier', $consolidatedReport);
        $this->assertEquals($consolidatedReport['title'], $consolidatedReport['file_identifier']);
    }

    public function test_consolidated_report_includes_the_leader_covering_each_activity(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $teacher = User::factory()->create();
        $leader = User::factory()->create(['name' => 'El Líder']);

        TeacherAssignment::factory()->create([
            'user_id' => $teacher->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $leader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $deliverable->id]);

        $report = ReportBuilder::consolidated($period);

        $row = $report['sections'][0]['rows'][0];
        $this->assertEquals('El Líder', $row[3]);
    }

    /**
     * Prompt 2 (líderes por actividad y orden de revisión), RF16: la
     * columna Líder(es) muestra a quien DE VERDAD revisaría la evidencia
     * ahora mismo (App\Services\Reviews\ReviewerResolver), no a cualquier
     * liderazgo nominal sobre la actividad — si el propio autor es su
     * único "líder" (RF9 lo excluye siempre), la columna debe mostrar al
     * siguiente nivel, aquí el líder de todo el programa.
     */
    public function test_consolidated_report_leader_column_excludes_the_author_and_falls_through(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $teacherLeader = User::factory()->create(['name' => 'Docente y Líder de su Propia Actividad']);
        $programLeader = User::factory()->create(['name' => 'Líder de Todo el Programa']);

        TeacherAssignment::factory()->create([
            'user_id' => $teacherLeader->id,
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
            'program_unit_id' => $programUnit->id,
        ]);

        Leadership::factory()->create([
            'user_id' => $teacherLeader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => $activity->id,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);
        Leadership::factory()->create([
            'user_id' => $programLeader->id,
            'academic_period_id' => $period->id,
            'program_unit_id' => $programUnit->id,
            'activity_id' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ]);

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        Evidence::factory()->create(['user_id' => $teacherLeader->id, 'deliverable_id' => $deliverable->id]);

        $report = ReportBuilder::consolidated($period);

        $row = $report['sections'][0]['rows'][0];
        $this->assertEquals('Líder de Todo el Programa', $row[3]);
    }

    public function test_consolidated_report_shows_dash_for_leader_on_cross_cutting_rows(): void
    {
        $period = AcademicPeriod::factory()->create();
        $teacher = User::factory()->create();
        $commitment = CrossCuttingCommitment::factory()->create();

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => null,
            'cross_cutting_commitment_id' => $commitment->id,
        ]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $deliverable->id]);

        $report = ReportBuilder::consolidated($period);

        $row = $report['sections'][0]['rows'][0];
        $this->assertEquals('—', $row[3]);
        $this->assertEquals('Transversal', $row[1]);
    }

    /**
     * Revisión del estado Exento: teacher(), crossCutting() y
     * consolidated() son los 3 informes con una fila por evidencia
     * individual — cada uno agrega una columna "Motivo (si Exento)" al
     * final, con guion para cualquier fila que no esté Exenta.
     */
    public function test_teacher_report_shows_the_exemption_reason_only_for_exempt_rows(): void
    {
        $teacher = User::factory()->create();
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $exemptDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
        $pendingDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);

        Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $exemptDeliverable->id,
            'status' => EvidenceStatus::Exempt,
            'exemption_reason' => 'Carga académica adicional.',
        ]);
        Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $pendingDeliverable->id,
            'status' => EvidenceStatus::Pending,
        ]);

        $report = ReportBuilder::teacher($teacher, $period);

        $rows = collect($report['sections'][1]['rows'])->keyBy(0);
        $this->assertEquals('Carga académica adicional.', $rows[$exemptDeliverable->name][6]);
        $this->assertEquals('—', $rows[$pendingDeliverable->name][6]);
        $this->assertEquals('Motivo (si Exento)', $report['sections'][1]['headings'][6]);
    }

    public function test_cross_cutting_report_shows_the_exemption_reason_only_for_exempt_rows(): void
    {
        $period = AcademicPeriod::factory()->create();
        $commitment = CrossCuttingCommitment::factory()->create();
        $teacher = User::factory()->create();

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => null,
            'cross_cutting_commitment_id' => $commitment->id,
        ]);
        Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $deliverable->id,
            'status' => EvidenceStatus::Exempt,
            'exemption_reason' => 'Un percance familiar.',
        ]);

        $report = ReportBuilder::crossCutting($period);

        $row = $report['sections'][1]['rows'][0];
        $this->assertEquals('Un percance familiar.', $row[5]);
        $this->assertEquals('Motivo (si Exento)', $report['sections'][1]['headings'][5]);
    }

    public function test_consolidated_report_shows_the_exemption_reason_only_for_exempt_rows(): void
    {
        $period = AcademicPeriod::factory()->create();
        $teacher = User::factory()->create();
        $activity = Activity::factory()->create();

        $deliverable = Deliverable::factory()->create([
            'academic_period_id' => $period->id,
            'activity_id' => $activity->id,
        ]);
        Evidence::factory()->create([
            'user_id' => $teacher->id,
            'deliverable_id' => $deliverable->id,
            'status' => EvidenceStatus::Exempt,
            'exemption_reason' => 'Reasignación administrativa.',
        ]);

        $report = ReportBuilder::consolidated($period);

        $row = $report['sections'][0]['rows'][0];
        $this->assertEquals('Reasignación administrativa.', $row[8]);
        $this->assertEquals('Motivo (si Exento)', $report['sections'][0]['headings'][8]);
    }

    /**
     * Cuadro de seguimiento, punto 20: las filas deben ir en orden
     * alfabético insensible a tildes, igual que el resto de listados del
     * proyecto. 'Zeta' se crea antes que 'Álvaro'/'Ábaco' a propósito,
     * para que una prueba que solo confirmara "el orden de creación" no
     * pase por casualidad.
     */
    public function test_teacher_report_rows_are_sorted_alphabetically_insensitive_to_accents(): void
    {
        $teacher = User::factory()->create();
        $period = AcademicPeriod::factory()->create();

        $zeta = Activity::factory()->create(['name' => 'Zeta actividad']);
        $alvaro = Activity::factory()->create(['name' => 'Álvaro actividad']);

        foreach ([$zeta, $alvaro] as $activity) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        $zDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $zeta->id, 'name' => 'Zeta entregable']);
        $aDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $alvaro->id, 'name' => 'Ábaco entregable']);

        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $zDeliverable->id]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $aDeliverable->id]);

        $report = ReportBuilder::teacher($teacher, $period);

        $this->assertEquals(['Álvaro actividad', 'Zeta actividad'], collect($report['sections'][0]['rows'])->pluck(1)->all());
        $this->assertEquals(['Ábaco entregable', 'Zeta entregable'], collect($report['sections'][1]['rows'])->pluck(0)->all());
    }

    public function test_activity_report_rows_are_sorted_alphabetically_by_teacher_and_by_deliverable(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $zoe = User::factory()->create(['name' => 'Zoe Ramírez']);
        $ana = User::factory()->create(['name' => 'Ana Torres']);

        foreach ([$zoe, $ana] as $teacher) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
            ]);
        }

        Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id, 'name' => 'Zeta entregable']);
        Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id, 'name' => 'Ábaco entregable']);

        $report = ReportBuilder::activity($activity->load('component'), $period);

        $this->assertEquals(['Ana Torres', 'Zoe Ramírez'], collect($report['sections'][0]['rows'])->pluck(0)->all());
        $this->assertEquals(['Ana Torres', 'Zoe Ramírez'], collect($report['sections'][1]['rows'])->pluck(0)->all());
        $this->assertEquals(['Ábaco entregable', 'Zeta entregable'], collect($report['sections'][2]['rows'])->pluck(0)->all());
    }

    public function test_cross_cutting_report_rows_are_grouped_by_commitment_and_sorted_alphabetically(): void
    {
        $period = AcademicPeriod::factory()->create();
        $zetaCommitment = CrossCuttingCommitment::factory()->create(['name' => 'Zeta compromiso']);
        $alvaroCommitment = CrossCuttingCommitment::factory()->create(['name' => 'Álvaro compromiso']);

        $teacher = User::factory()->create();

        $zDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => null, 'cross_cutting_commitment_id' => $zetaCommitment->id, 'name' => 'Zeta entregable']);
        $aDeliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => null, 'cross_cutting_commitment_id' => $alvaroCommitment->id, 'name' => 'Ábaco entregable']);

        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $zDeliverable->id]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $aDeliverable->id]);

        $report = ReportBuilder::crossCutting($period);

        $this->assertEquals(['Álvaro compromiso', 'Zeta compromiso'], collect($report['sections'][0]['rows'])->pluck(0)->all());
    }

    public function test_consolidated_report_rows_are_sorted_alphabetically_by_teacher(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activity = Activity::factory()->create();

        $zoe = User::factory()->create(['name' => 'Zoe Ramírez']);
        $ana = User::factory()->create(['name' => 'Ana Torres']);

        foreach ([$zoe, $ana] as $teacher) {
            $deliverable = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activity->id]);
            Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $deliverable->id]);
        }

        $report = ReportBuilder::consolidated($period);

        $this->assertEquals(['Ana Torres', 'Zoe Ramírez'], collect($report['sections'][0]['rows'])->pluck(0)->all());
        $this->assertEquals(['Ana Torres', 'Zoe Ramírez'], collect($report['sections'][2]['rows'])->pluck(0)->all());
    }

    /**
     * Ajuste tras la revisión de la directora (punto 1): con el filtro de
     * actividad, "Resumen por docente" debe usar el mismo universo que el
     * consolidado y el panel (2 obligatorios / 50 %), no todos los
     * entregables del docente en el periodo (3 / 33,3 %).
     */
    public function test_consolidated_teacher_summary_respects_the_activity_filter(): void
    {
        $period = AcademicPeriod::factory()->create();
        $activityA = Activity::factory()->create();
        $activityB = Activity::factory()->create();
        $programUnit = ProgramUnit::factory()->create();
        $teacher = User::factory()->create();

        foreach ([$activityA, $activityB] as $activity) {
            TeacherAssignment::factory()->create([
                'user_id' => $teacher->id,
                'academic_period_id' => $period->id,
                'activity_id' => $activity->id,
                'program_unit_id' => $programUnit->id,
            ]);
        }

        $approved = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activityA->id, 'is_mandatory' => true]);
        $submitted = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activityA->id, 'is_mandatory' => true]);
        $other = Deliverable::factory()->create(['academic_period_id' => $period->id, 'activity_id' => $activityB->id, 'is_mandatory' => true]);

        foreach ([$approved, $submitted, $other] as $deliverable) {
            $deliverable->recipients()->attach($teacher->id);
        }

        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $approved->id, 'status' => EvidenceStatus::Approved]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $submitted->id, 'status' => EvidenceStatus::Submitted]);
        Evidence::factory()->create(['user_id' => $teacher->id, 'deliverable_id' => $other->id, 'status' => EvidenceStatus::Pending]);

        $filtered = ReportBuilder::consolidated($period, activity: $activityA);
        $summary = collect($filtered['sections'])->firstWhere('title', 'Resumen por docente');
        $this->assertSame([$teacher->name, 1, 2, '50%'], $summary['rows'][0]);

        $unfiltered = ReportBuilder::consolidated($period);
        $summary = collect($unfiltered['sections'])->firstWhere('title', 'Resumen por docente');
        $this->assertSame(3, $summary['rows'][0][2]);
    }
}
