<?php

use App\Http\Controllers\Admin\AdminImportTemplateController;
use App\Http\Controllers\Admin\TeacherImportTemplateController;
use App\Http\Controllers\Audit\AuditLogExportController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Cron\MarkOverdueEvidencesController;
use App\Http\Controllers\Cron\ProcessQueueController;
use App\Http\Controllers\Deliverable\DeliverableReferenceFileDownloadController;
use App\Http\Controllers\Evidence\EvidenceFileDownloadController;
use App\Http\Controllers\Exemption\ExemptionRequestSupportDownloadController;
use App\Http\Controllers\Reports\ReportExportController;
use App\Livewire\Admin\EmploymentTypeHourLimitIndex;
use App\Livewire\Admin\InstitutionSettingsForm;
use App\Livewire\Admin\Users\AdminImportWizard;
use App\Livewire\Admin\Users\TeacherImportWizard;
use App\Livewire\Admin\Users\UserForm;
use App\Livewire\Admin\Users\UserIndex;
use App\Livewire\Audit\AuditLogIndex;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Catalogs\ActivityIndex;
use App\Livewire\Catalogs\CatalogHierarchy;
use App\Livewire\Catalogs\ComponentIndex;
use App\Livewire\Catalogs\CrossCuttingCommitmentIndex;
use App\Livewire\Catalogs\ProgramUnitIndex;
use App\Livewire\Catalogs\SubcomponentIndex;
use App\Livewire\Dashboard;
use App\Livewire\Deliverables\DeliverableForm;
use App\Livewire\Deliverables\DeliverableIndex;
use App\Livewire\Deliverables\DeliverableRecipients;
use App\Livewire\Deliverables\DeliverableReviewers;
use App\Livewire\Deliverables\DeliverableReviewersBulk;
use App\Livewire\Deliverables\TemplateForm;
use App\Livewire\Deliverables\TemplateIndex;
use App\Livewire\Distribution\AssignmentForm;
use App\Livewire\Distribution\AssignmentIndex;
use App\Livewire\Evidence\EvidenceWorkspace;
use App\Livewire\Evidence\MyDeliverables;
use App\Livewire\Leaderships\LeadershipForm;
use App\Livewire\Leaderships\LeadershipIndex;
use App\Livewire\Leaderships\MyLeadership;
use App\Livewire\Periods\PeriodIndex;
use App\Livewire\Profile;
use App\Livewire\Reports\ActivityReport;
use App\Livewire\Reports\ConsolidatedReport;
use App\Livewire\Reports\CrossCuttingReport;
use App\Livewire\Reports\TeacherReport;
use App\Livewire\Reviews\ExemptEvidenceIndex;
use App\Livewire\Reviews\ExemptionRequestIndex;
use App\Livewire\Reviews\ReviewerWorkloadIndex;
use App\Livewire\Reviews\ReviewInbox;
use App\Livewire\Reviews\ReviewShow;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check() ? redirect()->route('dashboard') : redirect()->route('login');
});

// Endpoint de sistema para un cron externo (cron-job.org), no para
// personas — protegido solo por CRON_SECRET (config/cron.php), nunca por
// auth/role. Ver App\Http\Controllers\Cron\ProcessQueueController y
// "Despliegue en entorno de pruebas" en docs/manual-tecnico.md.
Route::get('/cron/process-queue', ProcessQueueController::class)
    ->middleware('throttle:10,1')
    ->name('cron.process-queue');

// Mismo criterio y mismo secreto que la ruta de arriba — ver
// App\Http\Controllers\Cron\MarkOverdueEvidencesController.
Route::get('/cron/mark-overdue-evidences', MarkOverdueEvidencesController::class)
    ->middleware('throttle:10,1')
    ->name('cron.mark-overdue-evidences');

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
    Route::get('/forgot-password', ForgotPassword::class)->name('password.request');
    Route::get('/reset-password/{token}', ResetPassword::class)->name('password.reset');
});

Route::post('/logout', LogoutController::class)->name('logout')->middleware('auth');

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/dashboard', Dashboard::class)->name('dashboard');
    Route::get('/profile', Profile::class)->name('profile');

    Route::prefix('my-deliverables')->name('my-deliverables.')->group(function () {
        // Solo el rol Docente (manual de usuario, sección "Docente") — a
        // diferencia de /my-deliverables/{evidence} justo abajo, que sigue
        // sin este middleware a propósito: EvidencePolicy::view() ya le da
        // a Administrador/Coordinación/Auditor (y a un Líder dentro de su
        // ámbito) acceso de solo consulta a CUALQUIER evidencia por su URL
        // directa, un caso de uso real y documentado que este cambio no
        // debe romper.
        Route::get('/', MyDeliverables::class)->name('index')->middleware('role:teacher');
        Route::get('/{evidence}', EvidenceWorkspace::class)->name('show');
    });

    Route::get('/evidence-files/{evidenceFile}/download', EvidenceFileDownloadController::class)->name('evidence-files.download');

    // RF-038: archivo(s) de referencia del entregable (plantilla/instructivo/
    // formato) — mismo patrón que la ruta de arriba, sin rol en la ruta: la
    // autorización real la decide DeliverableReferenceFilePolicy.
    Route::get('/deliverable-reference-files/{deliverableReferenceFile}/download', DeliverableReferenceFileDownloadController::class)->name('deliverable-reference-files.download');

    // RF22: la autorización real la decide ExemptionRequestPolicy::view()
    // — sin rol en la ruta, igual que el resto de descargas protegidas.
    Route::get('/exemption-requests/{exemptionRequest}/support', ExemptionRequestSupportDownloadController::class)->name('exemption-requests.support-download');

    // Prompt 5 (revisores asignados y reparto), RF2/RF17: "teacher" se
    // suma aquí porque ser revisor asignado nunca depende de ningún rol —
    // el acceso fino real sigue siendo el scope reviewableBy()/el Gate
    // 'review' de cada pantalla, nunca el middleware por sí solo (mismo
    // criterio que ya aplicaba "leader" desde el prompt 2).
    Route::middleware('role:administrator,coordination,leader,teacher')->prefix('reviews')->name('reviews.')->group(function () {
        Route::get('/', ReviewInbox::class)->name('index');
        Route::get('/exempt', ExemptEvidenceIndex::class)->name('exempt');
        // Antes de '/{evidence}': una ruta estática debe declararse antes
        // del wildcard, o Laravel la interpretaría como un intento de
        // mostrar la evidencia "exemption-requests".
        Route::get('/exemption-requests', ExemptionRequestIndex::class)->name('exemption-requests');
        // RF20, exclusiva de Coordinación/Administrador — restricción
        // extra sobre el grupo de arriba (que ya admite teacher/leader
        // para el resto de estas rutas). Antes de '/{evidence}', mismo
        // motivo que las dos rutas estáticas de arriba.
        Route::middleware('role:administrator,coordination')->get('/workload', ReviewerWorkloadIndex::class)->name('workload');
        Route::get('/{evidence}', ReviewShow::class)->name('show');
    });

    // "Mi ámbito": de solo lectura y exclusiva del rol Líder — a diferencia
    // de /leaderships (Administrador/Coordinación, ver más abajo), aquí
    // cada líder ve únicamente sus propios liderazgos.
    Route::middleware('role:leader')->prefix('my-leadership')->name('my-leadership.')->group(function () {
        Route::get('/', MyLeadership::class)->name('index');
    });

    // Revisión de la directora, puntos 7 y 8: Usuarios (listar/crear/editar)
    // ahora es de Administrador Y Coordinación — cada uno limitado a los
    // roles que gestiona (ver UserPolicy::managedRoleNames()). La
    // importación masiva, en cambio, SÍ es exclusiva de cada uno por
    // separado (ver los dos grupos de abajo): nunca comparten plantilla.
    Route::middleware('role:administrator,coordination')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/users', UserIndex::class)->name('users.index');
        Route::get('/users/create', UserForm::class)->name('users.create');
        Route::get('/users/{user}/edit', UserForm::class)->name('users.edit');
        Route::get('/employment-type-hour-limits', EmploymentTypeHourLimitIndex::class)->name('employment-type-hour-limits.index');
    });

    Route::middleware('role:administrator')->prefix('admin')->name('admin.')->group(function () {
        // Importación propia del Administrador (solo roles Administrador/
        // Coordinación).
        Route::get('/users/import-admins', AdminImportWizard::class)->name('users.import-admins');
        Route::get('/users/import-admins/template', AdminImportTemplateController::class)->name('users.import-admins.template');
        Route::get('/settings/institution', InstitutionSettingsForm::class)->name('settings.institution');
    });

    Route::middleware('role:coordination')->prefix('admin')->name('admin.')->group(function () {
        // Asistente de alta masiva de Docente/Líder/Auditor — pasó de ser
        // de Administrador a ser exclusivo de Coordinación.
        Route::get('/users/import', TeacherImportWizard::class)->name('users.import');
        Route::get('/users/import/template', TeacherImportTemplateController::class)->name('users.import.template');
    });

    // Prioridad 7, parte 2: a diferencia del resto de /admin (solo
    // Administrador), la bitácora es de solo lectura también para Auditor
    // — mismo criterio de acceso que ya tiene en Dashboard y Reportes. No
    // comparte grupo de middleware con el resto de /admin de arriba a
    // propósito, para no abrirle a Auditor ninguna otra pantalla (usuarios,
    // identidad institucional) que sigue siendo exclusiva de Administrador.
    Route::middleware('role:administrator,auditor')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/audit-logs', AuditLogIndex::class)->name('audit-logs.index');
        Route::get('/audit-logs/pdf', [AuditLogExportController::class, 'downloadPdf'])->name('audit-logs.pdf');
        Route::get('/audit-logs/excel', [AuditLogExportController::class, 'downloadExcel'])->name('audit-logs.excel');
    });

    Route::middleware('role:administrator,coordination')->group(function () {
        Route::get('/periods', PeriodIndex::class)->name('periods.index');

        Route::prefix('catalogs')->name('catalogs.')->group(function () {
            Route::get('/hierarchy', CatalogHierarchy::class)->name('hierarchy');
            Route::get('/program-units', ProgramUnitIndex::class)->name('program-units');
            Route::get('/components', ComponentIndex::class)->name('components');
            Route::get('/subcomponents', SubcomponentIndex::class)->name('subcomponents');
            Route::get('/activities', ActivityIndex::class)->name('activities');
            Route::get('/cross-cutting-commitments', CrossCuttingCommitmentIndex::class)->name('cross-cutting-commitments');
        });

        Route::prefix('distribution')->name('distribution.')->group(function () {
            Route::get('/', AssignmentIndex::class)->name('index');
            Route::get('/create', AssignmentForm::class)->name('create');
            Route::get('/{teacherAssignment}/edit', AssignmentForm::class)->name('edit');
        });

        Route::prefix('leaderships')->name('leaderships.')->group(function () {
            Route::get('/', LeadershipIndex::class)->name('index');
            Route::get('/create', LeadershipForm::class)->name('create');
            Route::get('/{leadership}/edit', LeadershipForm::class)->name('edit');
        });
    });

    // Ajuste de permisos (líder en Entregables/Plantillas): a diferencia del
    // resto de Gestión académica (grupo de arriba, solo
    // administrator/coordination), estas 2 rutas también las usa el líder
    // dentro de su ámbito vigente — el ámbito en sí lo exige
    // DeliverablePolicy/DeliverableTemplatePolicy (Gate::authorize en cada
    // componente), nunca el middleware de rol por sí solo.
    Route::middleware('role:administrator,coordination,leader')->group(function () {
        Route::prefix('deliverable-templates')->name('deliverable-templates.')->group(function () {
            Route::get('/', TemplateIndex::class)->name('index');
            Route::get('/create', TemplateForm::class)->name('create');
            Route::get('/{deliverableTemplate}/edit', TemplateForm::class)->name('edit');
        });

        Route::prefix('deliverables')->name('deliverables.')->group(function () {
            Route::get('/', DeliverableIndex::class)->name('index');
            Route::get('/create', DeliverableForm::class)->name('create');
            // Antes de '/{deliverable}/...': ruta estática, como ya hace
            // ReviewInbox con '/exemption-requests' antes de '/{evidence}'.
            Route::get('/reviewers/bulk', DeliverableReviewersBulk::class)->name('reviewers.bulk');
            Route::get('/{deliverable}/edit', DeliverableForm::class)->name('edit');
            Route::get('/{deliverable}/recipients', DeliverableRecipients::class)->name('recipients');
            Route::get('/{deliverable}/reviewers', DeliverableReviewers::class)->name('reviewers');
        });
    });

    Route::middleware('role:administrator,coordination,auditor')->prefix('reports')->name('reports.')->group(function () {
        Route::get('/teacher', TeacherReport::class)->name('teacher');
        Route::get('/teacher/pdf', [ReportExportController::class, 'teacherPdf'])->name('teacher.pdf');
        Route::get('/teacher/excel', [ReportExportController::class, 'teacherExcel'])->name('teacher.excel');

        Route::get('/activity', ActivityReport::class)->name('activity');
        Route::get('/activity/pdf', [ReportExportController::class, 'activityPdf'])->name('activity.pdf');
        Route::get('/activity/excel', [ReportExportController::class, 'activityExcel'])->name('activity.excel');

        Route::get('/cross-cutting', CrossCuttingReport::class)->name('cross-cutting');
        Route::get('/cross-cutting/pdf', [ReportExportController::class, 'crossCuttingPdf'])->name('cross-cutting.pdf');
        Route::get('/cross-cutting/excel', [ReportExportController::class, 'crossCuttingExcel'])->name('cross-cutting.excel');

        Route::get('/consolidated', ConsolidatedReport::class)->name('consolidated');
        Route::get('/consolidated/pdf', [ReportExportController::class, 'consolidatedPdf'])->name('consolidated.pdf');
        Route::get('/consolidated/excel', [ReportExportController::class, 'consolidatedExcel'])->name('consolidated.excel');
    });
});
