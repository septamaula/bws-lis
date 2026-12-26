<?php

use App\Http\Controllers\Api\ApprovalSettingApiController;
use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\BiCategoryApiController;
use App\Http\Controllers\Api\CategoryApiController;
use App\Http\Controllers\Api\ClassApiController;
use App\Http\Controllers\Api\CompetencyApiController;
use App\Http\Controllers\Api\DashboardApiController;
use App\Http\Controllers\Api\EvaluationMasterApiController;
use App\Http\Controllers\Api\FacilitatorApiController;
use App\Http\Controllers\Api\FiscalYearApiController;
use App\Http\Controllers\Api\MemoApiController;
use App\Http\Controllers\Api\OperationApiController;
use App\Http\Controllers\Api\PaymentFlowApiController;
use App\Http\Controllers\Api\ProgramApiController;
use App\Http\Controllers\Api\TnaApiController;
use App\Http\Controllers\Api\TnaBudgetTransferApiController;
use App\Http\Controllers\Api\TnaMonitoringApiController;
use App\Http\Controllers\Api\TrainingLocationApiController;
use App\Http\Controllers\Api\TrainingMaterialApiController;
use App\Http\Controllers\Api\UserRbacApiController;
use Illuminate\Support\Facades\Route;

// Public Health & Demo Auth Discovery Endpoints
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'system' => 'BWS Learning Integrated System API',
        'php_version' => PHP_VERSION,
        'timestamp' => now()->toIso8601String(),
    ]);
});

Route::get('/demo-users', [AuthApiController::class, 'demoUsers']);
Route::post('/auth/login', [AuthApiController::class, 'login']);

// Authenticated Banking API Endpoints (Protected by Laravel Sanctum)
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    // Document & Attachment Stream Routes (IDOR policy hardened in Batch 3)
    Route::get('/tna/{id}/attachment', [TnaApiController::class, 'downloadAttachment']);
    Route::get('/programs/{id}/document', [ProgramApiController::class, 'downloadDocument']);
    Route::get('/memos/{id}/document', [MemoApiController::class, 'downloadDocument']);
    Route::get('/classes/attachment/download', [ClassApiController::class, 'downloadAttachment']);
    Route::get('/transactions/{id}/receipt', [OperationApiController::class, 'downloadReceipt'])->whereNumber('id');
    Route::get('/tasks/{id}/file', [OperationApiController::class, 'downloadTaskFile'])->whereNumber('id');

    Route::get('/auth/me', [AuthApiController::class, 'me']);
    Route::post('/auth/switch-role', [AuthApiController::class, 'switchRole']);
    Route::post('/auth/logout', [AuthApiController::class, 'logout']);

    // Mobile PWA Learner Portal Endpoints (accessible to authenticated Employees)
    Route::get('/portal/learner', [DashboardApiController::class, 'learnerPortal']);
    Route::get('/portal/classes/{classId}/photos/{photoIndex}', [DashboardApiController::class, 'learnerClassPhoto'])
        ->whereNumber(['classId', 'photoIndex']);
    Route::post('/portal/classes/join', [DashboardApiController::class, 'learnerJoinClass']);
    Route::post('/portal/transactions', [DashboardApiController::class, 'learnerStoreTransaction']);
    Route::post('/portal/transactions/{id}/update', [DashboardApiController::class, 'learnerUpdateTransaction']);
    Route::delete('/portal/transactions/{id}', [DashboardApiController::class, 'learnerDeleteTransaction']);
    Route::post('/portal/enrollments/{id}/leave-confirmation', [DashboardApiController::class, 'learnerSubmitLeave']);
    Route::post('/portal/enrollments/{id}/evaluation', [DashboardApiController::class, 'learnerSubmitEvaluation']);
    Route::post('/portal/enrollments/{id}/commitment', [DashboardApiController::class, 'learnerSignCommitment']);
    Route::post('/enrollments/{id}/submit-task', [OperationApiController::class, 'submitTask']);

    // Superapp Back-Office & Administrative Endpoints (Blocked for Employee-only accounts)
    Route::middleware('superapp')->group(function () {
        // Operational Dashboard & Audit Export
        Route::get('/dashboard', [DashboardApiController::class, 'index']);
        Route::get('/audit-logs', [DashboardApiController::class, 'auditLogs'])->middleware('rbac:reporting/view,reporting/export,audit/view');
        Route::get('/audit/export', [DashboardApiController::class, 'exportAuditLogs'])->middleware(['rbac:reporting/export,reporting/view,audit/export', 'throttle:heavy-io']);

        // TNA Proposals, Budget Transfers & Multi-Approval Engine
        Route::get('/tna/budget-transfers', [TnaBudgetTransferApiController::class, 'index']);
        Route::post('/tna/budget-transfers', [TnaBudgetTransferApiController::class, 'store']);
        Route::post('/tna/budget-transfers/{id}/workflow-action', [TnaBudgetTransferApiController::class, 'workflowAction']);
        Route::get('/tna/budget-transfers/{id}/memo', [TnaBudgetTransferApiController::class, 'downloadMemo']);
        Route::get('/tna/history-options', [TnaApiController::class, 'historyOptions']);
        Route::get('/tna/monitoring', [TnaMonitoringApiController::class, 'index']);
        Route::get('/tna/monitoring/export', [TnaMonitoringApiController::class, 'exportData'])->middleware('throttle:heavy-io');
        Route::get('/tna/monitoring/{tnaId}/drilldown', [TnaMonitoringApiController::class, 'drilldown']);
        Route::get('/tna', [TnaApiController::class, 'index']);
        Route::get('/tna/{id}/history', [TnaApiController::class, 'history']);
        Route::get('/tna/{id}', [TnaApiController::class, 'show']);
        Route::post('/tna', [TnaApiController::class, 'store']);
        Route::match(['put', 'post'], '/tna/{id}', [TnaApiController::class, 'update']);
        Route::post('/tna/{id}/status', [TnaApiController::class, 'updateStatus']);
        Route::post('/tna/{id}/workflow-action', [TnaApiController::class, 'workflowAction']);
        Route::post('/tna/{id}/approve', [TnaApiController::class, 'workflowAction']);
        Route::delete('/tna/{id}', [TnaApiController::class, 'destroy']);

        // Master Main Categories, Categories & Sub-Categories
        Route::get('/main-categories', [CategoryApiController::class, 'indexMainCategories']);
        Route::post('/main-categories', [CategoryApiController::class, 'storeMainCategory']);
        Route::put('/main-categories/{id}', [CategoryApiController::class, 'updateMainCategory']);
        Route::patch('/main-categories/{id}/toggle-status', [CategoryApiController::class, 'toggleMainCategoryStatus']);
        Route::delete('/main-categories/{id}', [CategoryApiController::class, 'destroyMainCategory']);

        Route::get('/categories', [CategoryApiController::class, 'indexCategories']);
        Route::post('/categories', [CategoryApiController::class, 'storeCategory']);
        Route::get('/categories/{id}', [CategoryApiController::class, 'showCategory']);
        Route::put('/categories/{id}', [CategoryApiController::class, 'updateCategory']);
        Route::patch('/categories/{id}/toggle-status', [CategoryApiController::class, 'toggleCategoryStatus']);
        Route::delete('/categories/{id}', [CategoryApiController::class, 'destroyCategory']);

        Route::get('/sub-categories', [CategoryApiController::class, 'indexSubCategories']);
        Route::post('/sub-categories', [CategoryApiController::class, 'storeSubCategory']);
        Route::get('/sub-categories/{id}', [CategoryApiController::class, 'showSubCategory']);
        Route::put('/sub-categories/{id}', [CategoryApiController::class, 'updateSubCategory']);
        Route::delete('/sub-categories/{id}', [CategoryApiController::class, 'destroySubCategory']);

        // Master Fiscal Years (Master Tahun Anggaran & Periode Diklat)
        Route::get('/fiscal-years', [FiscalYearApiController::class, 'index']);
        Route::post('/fiscal-years', [FiscalYearApiController::class, 'store'])->middleware('rbac:master/fiscal_years,system/manage');
        Route::get('/fiscal-years/{id}', [FiscalYearApiController::class, 'show']);
        Route::put('/fiscal-years/{id}', [FiscalYearApiController::class, 'update'])->middleware('rbac:master/fiscal_years,system/manage');
        Route::post('/fiscal-years/{id}/set-active', [FiscalYearApiController::class, 'setActive'])->middleware('rbac:master/fiscal_years,system/manage');
        Route::patch('/fiscal-years/{id}/toggle-status', [FiscalYearApiController::class, 'toggleStatus'])->middleware('rbac:master/fiscal_years,system/manage');
        Route::delete('/fiscal-years/{id}', [FiscalYearApiController::class, 'destroy'])->middleware('rbac:master/fiscal_years,system/manage');

        // Multi-Approval Module Settings
        Route::get('/approvals/settings', [ApprovalSettingApiController::class, 'index']);
        Route::post('/approvals/settings/{moduleCode}/steps', [ApprovalSettingApiController::class, 'storeStep'])->middleware('rbac:approvals/manage');
        Route::put('/approvals/settings/steps/{id}', [ApprovalSettingApiController::class, 'updateStep'])->middleware('rbac:approvals/manage');
        Route::delete('/approvals/settings/steps/{id}', [ApprovalSettingApiController::class, 'destroyStep'])->middleware('rbac:approvals/manage');

        // Training Programs & Work Plan (Terhubung TNA, RAB Komprehensif, Peserta, & Dual-Approval)
        Route::get('/programs', [ProgramApiController::class, 'index']);
        Route::get('/programs/next-code', [ProgramApiController::class, 'nextCode']);
        Route::get('/programs/form-options', [ProgramApiController::class, 'formOptions']);
        Route::get('/programs/{id}/employee-budgets', [ProgramApiController::class, 'getEmployeeBudgets']);
        Route::put('/programs/{id}/employee-budgets', [ProgramApiController::class, 'saveEmployeeBudgets']);
        Route::post('/programs/{id}/import-classes', [ProgramApiController::class, 'importClasses'])->middleware(['rbac:program/create,program/edit,class/create', 'throttle:heavy-io']);
        Route::post('/programs/{id}/import-budgets', [ProgramApiController::class, 'importBudgets'])->middleware(['rbac:program/create,program/edit', 'throttle:heavy-io']);
        Route::get('/programs/{id}', [ProgramApiController::class, 'show']);
        Route::post('/programs', [ProgramApiController::class, 'store']);
        Route::match(['put', 'post'], '/programs/{id}', [ProgramApiController::class, 'update']);
        Route::post('/programs/{id}/workflow-action', [ProgramApiController::class, 'workflowAction']);
        Route::delete('/programs/{id}', [ProgramApiController::class, 'destroy']);

        // Master Facilitators & Training Providers
        Route::get('/facilitators', [FacilitatorApiController::class, 'index']);
        Route::post('/facilitators', [FacilitatorApiController::class, 'store']);
        Route::get('/facilitators/{id}', [FacilitatorApiController::class, 'show']);
        Route::put('/facilitators/{id}', [FacilitatorApiController::class, 'update']);
        Route::delete('/facilitators/{id}', [FacilitatorApiController::class, 'destroy']);

        // Master BI Categories (Regulasi BI & OJK)
        Route::get('/bi-categories', [BiCategoryApiController::class, 'index']);
        Route::post('/bi-categories', [BiCategoryApiController::class, 'store']);
        Route::get('/bi-categories/{id}', [BiCategoryApiController::class, 'show']);
        Route::put('/bi-categories/{id}', [BiCategoryApiController::class, 'update']);
        Route::delete('/bi-categories/{id}', [BiCategoryApiController::class, 'destroy']);

        // Master Training Locations & Rooms (Master Ruang & Lokasi Diklat)
        Route::get('/training-locations', [TrainingLocationApiController::class, 'index']);
        Route::post('/training-locations', [TrainingLocationApiController::class, 'store']);
        Route::get('/training-locations/{id}', [TrainingLocationApiController::class, 'show']);
        Route::put('/training-locations/{id}', [TrainingLocationApiController::class, 'update']);
        Route::delete('/training-locations/{id}', [TrainingLocationApiController::class, 'destroy']);

        // Master Training Materials (Master Data Materi Pelatihan)
        Route::get('/training-materials', [TrainingMaterialApiController::class, 'index']);
        Route::post('/training-materials', [TrainingMaterialApiController::class, 'store']);
        Route::get('/training-materials/{id}', [TrainingMaterialApiController::class, 'show']);
        Route::put('/training-materials/{id}', [TrainingMaterialApiController::class, 'update']);
        Route::delete('/training-materials/{id}', [TrainingMaterialApiController::class, 'destroy']);

        // Master Competencies, Position Dictionary, Employee Competencies & Aggregation Dashboard
        Route::get('/competencies/dashboard', [CompetencyApiController::class, 'dashboard']);
        Route::get('/competencies/dictionary', [CompetencyApiController::class, 'dictionary']);
        Route::post('/competencies/dictionary', [CompetencyApiController::class, 'upsertDictionary']);
        Route::put('/competencies/dictionary/sync-position', [CompetencyApiController::class, 'syncPositionDictionary']);
        Route::delete('/competencies/dictionary/{id}', [CompetencyApiController::class, 'destroyDictionaryItem']);
        Route::get('/competencies/employees', [CompetencyApiController::class, 'employeeIndex']);
        Route::get('/competencies/employees/{karyawanId}', [CompetencyApiController::class, 'employeeShow']);
        Route::post('/competencies/employees/{karyawanId}', [CompetencyApiController::class, 'upsertEmployeeCompetency']);
        Route::delete('/competencies/employees/{karyawanId}/items/{id}', [CompetencyApiController::class, 'destroyEmployeeCompetency']);
        Route::post('/competencies/employees/{karyawanId}/sync-training', [CompetencyApiController::class, 'syncEmployeeTraining']);
        Route::post('/competencies/sync-all-passed', [CompetencyApiController::class, 'syncAllPassed']);

        Route::get('/competencies', [CompetencyApiController::class, 'index']);
        Route::post('/competencies', [CompetencyApiController::class, 'store']);
        Route::put('/competencies/{id}', [CompetencyApiController::class, 'update']);
        Route::patch('/competencies/{id}/toggle-status', [CompetencyApiController::class, 'toggleStatus']);
        Route::delete('/competencies/{id}', [CompetencyApiController::class, 'destroy']);

        // Class Batch Operations (1 Program to Many Classes), Attendance & Evaluation
        Route::get('/classes', [ClassApiController::class, 'index']);
        Route::get('/classes/{id}', [ClassApiController::class, 'show']);
        Route::post('/classes', [ClassApiController::class, 'store']);
        Route::put('/classes/{id}', [ClassApiController::class, 'update']);
        Route::delete('/classes/{id}', [ClassApiController::class, 'destroy']);
        Route::post('/classes/upload-attachment', [ClassApiController::class, 'uploadAttachment'])->middleware('throttle:heavy-io');
        Route::post('/classes/{id}/approve', [ClassApiController::class, 'approve'])->middleware('rbac:class/checker_approve');
        Route::post('/classes/{id}/enroll', [ClassApiController::class, 'enroll']);
        Route::delete('/classes/{id}/enroll/{enrollmentId}', [ClassApiController::class, 'removeEnrollment']);

        // Class Attendance Module
        Route::get('/classes/{id}/attendance', [ClassApiController::class, 'getAttendance']);
        Route::post('/classes/{id}/attendance', [ClassApiController::class, 'saveAttendance']);
        Route::post('/classes/{id}/attendance/quick-all', [ClassApiController::class, 'quickMarkAllPresent']);

        // Class Evaluation & Results Module
        Route::get('/classes/{id}/evaluation', [ClassApiController::class, 'getEvaluation']);
        Route::post('/classes/{id}/evaluation/scores', [ClassApiController::class, 'saveScores']);
        Route::post('/classes/{id}/evaluation/class-l1', [ClassApiController::class, 'saveClassL1Evaluation']);
        Route::post('/classes/{id}/import-participants', [ClassApiController::class, 'importParticipants'])->middleware(['rbac:participants/enroll,class/create,class/maker_submit', 'throttle:heavy-io']);
        Route::post('/classes/{id}/certificates/generate', [ClassApiController::class, 'generateCertificates']);

        // Bank-Wide Learning Evaluations Overview
        Route::get('/evaluations/overview', [ClassApiController::class, 'evaluationsOverview']);

        // Master Evaluasi & Master Kategori Evaluasi
        Route::get('/evaluation-categories', [EvaluationMasterApiController::class, 'indexCategories']);
        Route::post('/evaluation-categories', [EvaluationMasterApiController::class, 'storeCategory']);
        Route::put('/evaluation-categories/{id}', [EvaluationMasterApiController::class, 'updateCategory']);
        Route::delete('/evaluation-categories/{id}', [EvaluationMasterApiController::class, 'destroyCategory']);

        Route::get('/evaluation-questions', [EvaluationMasterApiController::class, 'indexQuestions']);
        Route::post('/evaluation-questions', [EvaluationMasterApiController::class, 'storeQuestion']);
        Route::put('/evaluation-questions/{id}', [EvaluationMasterApiController::class, 'updateQuestion']);
        Route::delete('/evaluation-questions/{id}', [EvaluationMasterApiController::class, 'destroyQuestion']);

        // Financial Vouchers & Multi-Approval Control
        Route::get('/transactions/monitoring', [PaymentFlowApiController::class, 'monitoring']);
        Route::get('/transactions/claimable', [OperationApiController::class, 'claimableBudgets']);
        Route::get('/transactions/{id}', [OperationApiController::class, 'showTransaction'])->whereNumber('id');
        Route::post('/transactions', [OperationApiController::class, 'storeTransaction']);
        Route::put('/transactions/{id}', [OperationApiController::class, 'updateTransaction'])->whereNumber('id');
        Route::post('/transactions/{id}/submit', [OperationApiController::class, 'submitTransaction'])->whereNumber('id');
        Route::post('/transactions/{id}/workflow-action', [OperationApiController::class, 'workflowAction'])->whereNumber('id');
        Route::post('/transactions/{id}/approve', [OperationApiController::class, 'approveTransaction'])->whereNumber('id');

        // Granular Payment Details (CF) & Final Payment Form (PF) Workflow
        Route::get('/payment-details', [PaymentFlowApiController::class, 'indexDetails']);
        Route::put('/payment-details/{id}', [PaymentFlowApiController::class, 'updateDetail'])->whereNumber('id');
        Route::post('/payment-details/{id}/validate', [PaymentFlowApiController::class, 'validateDetail'])->whereNumber('id');
        Route::post('/payment-details/bulk-validate', [PaymentFlowApiController::class, 'bulkValidateDetails']);
        Route::post('/payment-details/import', [PaymentFlowApiController::class, 'importDetails'])->middleware(['rbac:transaction/claim,transaction/checker_approve,approvals/payment_l1', 'throttle:heavy-io']);

        Route::get('/payment-forms', [PaymentFlowApiController::class, 'indexForms']);
        Route::post('/payment-forms', [PaymentFlowApiController::class, 'storeForm'])->middleware('rbac:transaction/claim,transaction/checker_approve,approvals/payment_l1,approvals/payment_final');
        Route::get('/payment-forms/{id}', [PaymentFlowApiController::class, 'showForm'])->whereNumber('id');
        Route::post('/payment-forms/{id}/final-approve', [PaymentFlowApiController::class, 'finalApproveForm'])->whereNumber('id')->middleware('rbac:approvals/payment_final,transaction/checker_approve');

        // Participant Tasks & Facilitator Grading
        Route::get('/tasks', [OperationApiController::class, 'indexTasks']);
        Route::post('/tasks', [OperationApiController::class, 'storeTask']);
        Route::post('/tasks/{id}/grade', [OperationApiController::class, 'gradeTask'])->whereNumber('id');
        Route::post('/enrollments/{id}/grade', [OperationApiController::class, 'gradeParticipant']);

        // User Management & RBAC Matrix Endpoints (LDMS Architecture)
        Route::get('/users', [UserRbacApiController::class, 'indexUsers'])->middleware('rbac:users/manage,rbac/manage');
        Route::post('/users', [UserRbacApiController::class, 'storeUser'])->middleware('rbac:users/manage,rbac/manage');
        Route::put('/users/{id}', [UserRbacApiController::class, 'updateUser'])->middleware('rbac:users/manage,rbac/manage');
        Route::delete('/users/{id}', [UserRbacApiController::class, 'destroyUser'])->middleware('rbac:users/manage,rbac/manage');

        // Master Karyawan Endpoints (Bank Woori Saudara HR Core)
        Route::get('/karyawan', [UserRbacApiController::class, 'indexKaryawan']);
        Route::post('/karyawan/import', [UserRbacApiController::class, 'importKaryawan'])->middleware('throttle:heavy-io');
        Route::post('/karyawan', [UserRbacApiController::class, 'storeKaryawan'])->middleware('rbac:karyawan/manage,users/manage');
        Route::put('/karyawan/{id}', [UserRbacApiController::class, 'updateKaryawan'])->middleware('rbac:karyawan/manage,users/manage');
        Route::delete('/karyawan/{id}', [UserRbacApiController::class, 'destroyKaryawan'])->middleware('rbac:karyawan/manage,users/manage');

        // RBAC Roles & Matrix
        Route::get('/rbac/levels', [UserRbacApiController::class, 'indexLevels'])->middleware('rbac:rbac/manage,users/manage');
        Route::post('/rbac/levels', [UserRbacApiController::class, 'storeLevel'])->middleware('rbac:rbac/manage,users/manage');
        Route::put('/rbac/levels/{id}', [UserRbacApiController::class, 'updateLevel'])->middleware('rbac:rbac/manage,users/manage');
        Route::delete('/rbac/levels/{id}', [UserRbacApiController::class, 'destroyLevel'])->middleware('rbac:rbac/manage,users/manage');
        Route::get('/rbac/levels/{id}/access', [UserRbacApiController::class, 'getLevelAccess'])->middleware('rbac:rbac/manage,users/manage');
        Route::post('/rbac/levels/{id}/access', [UserRbacApiController::class, 'updateLevelAccess'])->middleware('rbac:rbac/manage,users/manage');

        // Memo Management (Internal & Eksternal) - SS2
        Route::get('/memos', [MemoApiController::class, 'index']);
        Route::get('/memos/{id}', [MemoApiController::class, 'show']);
        Route::post('/memos', [MemoApiController::class, 'store']);
        Route::match(['put', 'post'], '/memos/{id}', [MemoApiController::class, 'update']);
        Route::delete('/memos/{id}', [MemoApiController::class, 'destroy']);
    });
});
