<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApprovalModule;
use App\Models\AuditLog;
use App\Models\ClassAttendance;
use App\Models\ClassEnrollment;
use App\Models\ClassEvaluation;
use App\Models\FinancialTransaction;
use App\Models\FiscalYear;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\TrainingTask;
use App\Services\ParticipantScoringService;
use App\Services\PaymentWorkflowService;
use App\Support\PrivateStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardApiController extends Controller
{
    public function __construct(private readonly ParticipantScoringService $scoring) {}

    public function index(Request $request): JsonResponse
    {
        $summaryOnly = $request->boolean('summary');

        $totalBudgetApproved = TnaProposal::where('status', 'APPROVED')->sum('total_budget_approved');
        $totalBudgetDisbursed = FinancialTransaction::whereIn('status', ['APPROVED', 'DISBURSED'])->sum('amount');
        $budgetUtilizationPct = $totalBudgetApproved > 0 ? round(($totalBudgetDisbursed / $totalBudgetApproved) * 100, 1) : 0;

        $activeClassesCount = TrainingClass::whereIn('dual_control_status', ['APPROVED', 'ONGOING'])->count();
        $totalParticipants = ClassEnrollment::count();
        $passedParticipants = ClassEnrollment::where('completion_status', 'PASSED')->count();
        $passRatePct = $totalParticipants > 0 ? round(($passedParticipants / $totalParticipants) * 100, 1) : 0;

        $pendingClassesCount = TrainingClass::where('dual_control_status', 'PENDING_CHECKER')->count();
        $pendingFinancialsCount = FinancialTransaction::where('status', 'PENDING_APPROVAL')->count();
        $pendingTnaCount = TnaProposal::whereIn('status', ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW'])->count();
        $pendingCheckerApprovals = $pendingClassesCount + $pendingFinancialsCount + $pendingTnaCount;

        if ($summaryOnly) {
            $tnaProposals = TnaProposal::whereIn('status', ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW', 'REVISION'])
                ->get(['id', 'proposal_code', 'year', 'status'])
                ->each->setAppends([]);

            $trainingClasses = TrainingClass::where('dual_control_status', 'PENDING_CHECKER')
                ->get(['id', 'class_code', 'dual_control_status'])
                ->each->setAppends([]);

            $financials = FinancialTransaction::where('status', 'PENDING_APPROVAL')
                ->get(['id', 'trx_number', 'status']);

            $trainingPrograms = [];
            $enrollments = [];
            $tasks = [];
            $transactionFlowSteps = [];
            $auditLogs = [];
        } else {
            $tnaProposals = TnaProposal::with(['items', 'proposer', 'approver', 'approvalHistories'])
                ->orderByDesc('year')
                ->get();

            $trainingPrograms = TrainingProgram::with('creator')
                ->withCount('classes')
                ->orderBy('title')
                ->get();

            $trainingClasses = TrainingClass::with(['program', 'facilitator', 'maker', 'checker'])
                ->withCount('enrollments')
                ->orderByDesc('id')
                ->get()
                ->each->setAppends([]);

            $enrollments = ClassEnrollment::with(['trainingClass.program', 'user'])
                ->orderByDesc('id')
                ->get();

            $tasks = TrainingTask::with(['trainingClass.program', 'enrollment', 'karyawan', 'creator', 'grader'])
                ->orderByDesc('id')
                ->get();

            $financials = FinancialTransaction::with(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker', 'checker', 'approvalHistories.approver'])
                ->orderByDesc('id')
                ->get();

            $trxMod = ApprovalModule::where('module_code', 'transaction')->first();
            $transactionFlowSteps = $trxMod
                ? $trxMod->flowSteps()->where('is_active', true)->orderBy('step_order')->get()
                : collect();

            $auditLogs = AuditLog::with('user')
                ->orderByDesc('id')
                ->limit(50)
                ->get();
        }

        $programsCol = collect($trainingPrograms);
        $classesCol = collect($trainingClasses);
        $enrollmentsCol = collect($enrollments);
        $financialsCol = collect($financials);

        $totalProgramsCount = $programsCol->count();

        $totalTrainingHours = (int) round(
            $enrollmentsCol
                ->where('completion_status', 'PASSED')
                ->sum(fn ($e) => $e->trainingClass?->duration_hours ?? $e->trainingClass?->program?->duration_hours ?? 0)
        );

        $mandatoryEnrollments = $enrollmentsCol->filter(fn ($e) => (bool) ($e->trainingClass?->program?->is_mandatory ?? false));
        $mandatoryTotalCount = $mandatoryEnrollments->count();
        $mandatoryPassedCount = $mandatoryEnrollments->where('completion_status', 'PASSED')->count();
        $ojkComplianceScore = $mandatoryTotalCount > 0
            ? round(($mandatoryPassedCount / $mandatoryTotalCount) * 100, 1)
            : ($totalParticipants > 0 ? $passRatePct : 0);

        $currentYear = (int) date('Y');
        $monthNames = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
        $monthlyRealization = [];
        for ($m = 1; $m <= 12; $m++) {
            $classesInMonth = $classesCol->filter(function ($c) use ($currentYear, $m) {
                $dateStr = $c->start_date ? substr((string) $c->start_date, 0, 10) : null;
                if (! $dateStr) {
                    return false;
                }
                $ts = strtotime($dateStr);

                return $ts !== false && (int) date('Y', $ts) === $currentYear && (int) date('n', $ts) === $m;
            })->count();

            $disbursedInMonth = (float) $financialsCol->filter(function ($f) use ($currentYear, $m) {
                if (! in_array($f->status, ['APPROVED', 'DISBURSED'], true)) {
                    return false;
                }
                $dateStr = $f->transaction_date ? substr((string) $f->transaction_date, 0, 10) : substr((string) $f->created_at, 0, 10);
                if (! $dateStr) {
                    return false;
                }
                $ts = strtotime($dateStr);

                return $ts !== false && (int) date('Y', $ts) === $currentYear && (int) date('n', $ts) === $m;
            })->sum('amount');

            $monthlyRealization[] = [
                'month' => $monthNames[$m - 1],
                'month_num' => $m,
                'classes_count' => $classesInMonth,
                'disbursed_amount' => $disbursedInMonth,
            ];
        }

        $upcomingAgenda = $classesCol
            ->sortBy('start_date')
            ->take(4)
            ->values()
            ->map(fn ($c) => [
                'id' => $c->id,
                'class_code' => $c->class_code,
                'category' => $c->program?->category ?? 'Training',
                'title' => $c->program?->title ? "{$c->program->title} — {$c->batch_name}" : $c->batch_name,
                'start_date' => $c->start_date ? substr((string) $c->start_date, 0, 10) : null,
                'end_date' => $c->end_date ? substr((string) $c->end_date, 0, 10) : null,
                'location' => $c->location_or_url ?? '-',
                'status' => $c->dual_control_status ?? 'PENDING_CHECKER',
            ])
            ->all();

        $availableRoles = [
            'Super Admin',
            'Dept Head',
            'HCBP',
            'HC Training (Maker)',
            'HC Learning Head (Checker)',
            'Facilitator / Trainer',
            'Employee / Participant',
            'Executive',
        ];

        $activeYear = FiscalYear::where('is_active', true)->value('year');

        return response()->json([
            'active_year' => $activeYear,
            'summary_only' => $summaryOnly,
            'kpis' => [
                'total_budget_approved' => (float) $totalBudgetApproved,
                'total_budget_disbursed' => (float) $totalBudgetDisbursed,
                'budget_utilization_pct' => $budgetUtilizationPct,
                'total_programs_count' => $totalProgramsCount,
                'active_classes_count' => $activeClassesCount,
                'total_participants' => $totalParticipants,
                'pass_rate_pct' => $passRatePct,
                'total_training_hours' => $totalTrainingHours,
                'mandatory_passed_count' => $mandatoryPassedCount,
                'mandatory_total_count' => $mandatoryTotalCount,
                'pending_checker_approvals' => $pendingCheckerApprovals,
                'pending_tna_approvals' => $pendingTnaCount,
                'pending_class_approvals' => $pendingClassesCount,
                'pending_trx_approvals' => $pendingFinancialsCount,
                'ojk_compliance_score' => $ojkComplianceScore,
                'monthly_realization' => $monthlyRealization,
                'upcoming_agenda' => $upcomingAgenda,
            ],
            'tnaProposals' => $tnaProposals,
            'trainingPrograms' => $trainingPrograms,
            'trainingClasses' => $trainingClasses,
            'enrollments' => $enrollments,
            'tasks' => $tasks,
            'financials' => $financials,
            'transactionFlowSteps' => $transactionFlowSteps,
            'auditLogs' => $auditLogs,
            'availableRoles' => $availableRoles,
        ]);
    }

    public function learnerPortal(Request $request): JsonResponse
    {
        $user = $request->user();
        $activeYear = (int) (FiscalYear::where('is_active', true)->value('year') ?? (int) date('Y'));
        $rawYear = $request->query('year');
        if (is_string($rawYear) && strtolower(trim($rawYear)) === 'all') {
            $selectedYear = null;
        } elseif ($rawYear !== null && is_numeric($rawYear)) {
            $selectedYear = (int) $rawYear;
        } else {
            $selectedYear = $activeYear;
        }

        $allUserEnrollments = ClassEnrollment::with([
            'trainingClass.program',
            'trainingClass.facilitator',
            'trainingClass.sessions',
            'evaluation',
        ])
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (! empty($user->nik)) {
                    $q->orWhere('nik', $user->nik);
                }
            })
            ->orderByDesc('id')
            ->get();

        $allEnrollmentIds = $allUserEnrollments->pluck('id')->all();

        $allUserTransactions = FinancialTransaction::with(['trainingClass.program', 'trainingProgram'])
            ->where(function ($q) use ($user, $allEnrollmentIds) {
                $q->where('maker_id', $user->id);
                if ($allEnrollmentIds !== []) {
                    $q->orWhereIn('class_enrollment_id', $allEnrollmentIds);
                }
            })
            ->orderByDesc('id')
            ->get();

        $availableYears = collect([$activeYear])
            ->merge(FiscalYear::orderByDesc('year')->pluck('year'))
            ->merge($allUserEnrollments->map(function (ClassEnrollment $e): ?int {
                $dateStr = $e->trainingClass?->start_date
                    ? substr((string) $e->trainingClass->start_date, 0, 4)
                    : ($e->trainingClass?->end_date ? substr((string) $e->trainingClass->end_date, 0, 4) : null);

                return ($dateStr !== null && ctype_digit($dateStr)) ? (int) $dateStr : null;
            }))
            ->merge($allUserTransactions->map(function (FinancialTransaction $trx): ?int {
                $year = $trx->trainingProgram?->year
                    ?? ($trx->trainingClass?->start_date ? (int) substr((string) $trx->trainingClass->start_date, 0, 4) : null)
                    ?? ($trx->submitted_at ? (int) $trx->submitted_at->format('Y') : null)
                    ?? ($trx->created_at ? (int) $trx->created_at->format('Y') : null);

                return $year !== null ? (int) $year : null;
            }))
            ->filter()
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $enrollments = $selectedYear === null
            ? $allUserEnrollments
            : $allUserEnrollments->filter(function (ClassEnrollment $e) use ($selectedYear): bool {
                $startYear = $e->trainingClass?->start_date
                    ? (int) substr((string) $e->trainingClass->start_date, 0, 4)
                    : null;
                $endYear = $e->trainingClass?->end_date
                    ? (int) substr((string) $e->trainingClass->end_date, 0, 4)
                    : null;

                if ($startYear !== null || $endYear !== null) {
                    return $startYear === $selectedYear || $endYear === $selectedYear;
                }

                return (int) ($e->created_at?->format('Y') ?? $selectedYear) === $selectedYear;
            })->values();

        $isPreviewMode = false;
        $today = date('Y-m-d');

        $enrolledClasses = $enrollments->map(function (ClassEnrollment $e) use ($today): array {
            $class = $e->trainingClass;
            $rawInstructors = is_array($class?->instructors) && $class->instructors !== []
                ? $class->instructors
                : array_values(array_filter([$class?->trainer_name ?? $class?->facilitator?->name]));

            if ($rawInstructors === []) {
                $rawInstructors = ['Facilitator BWS'];
            }

            $instructors = [];
            foreach ($rawInstructors as $idx => $name) {
                $instructors[] = [
                    'slot' => 'P'.($idx + 1),
                    'name' => is_array($name) ? (string) ($name['name'] ?? 'Instructor') : (string) $name,
                ];
            }

            $materials = [];
            if (is_array($class?->documents)) {
                foreach ($class->documents as $doc) {
                    $rawDocPath = (string) ($doc['file_path'] ?? '');
                    $rawDocUrl = (string) ($doc['url'] ?? '');
                    if ($rawDocPath !== '' || $rawDocUrl !== '') {
                        $normalizedUrl = $rawDocUrl !== ''
                            ? $rawDocUrl
                            : (str_starts_with($rawDocPath, 'http') || str_starts_with($rawDocPath, '/storage/')
                                ? $rawDocPath
                                : '/storage/'.ltrim($rawDocPath, '/'));
                        $materials[] = [
                            'title' => (string) ($doc['name'] ?? $doc['title'] ?? 'Module Document'),
                            'url' => $normalizedUrl,
                            'file_path' => $rawDocPath !== '' ? $rawDocPath : null,
                            'type' => (string) ($doc['type'] ?? 'Module'),
                        ];
                    }
                }
            }
            foreach ($class?->sessions ?? [] as $sess) {
                if (! empty($sess->location_or_url) && str_starts_with((string) $sess->location_or_url, 'http')) {
                    $materials[] = [
                        'title' => (string) ($sess->session_name ?? 'Session Resource'),
                        'url' => (string) $sess->location_or_url,
                        'file_path' => null,
                        'type' => 'Session Link',
                    ];
                }
            }

            $documentationPhotos = [];
            if (is_array($class?->documentation_photos)) {
                foreach ($class->documentation_photos as $pIdx => $photo) {
                    $filePath = is_array($photo) ? (string) ($photo['url'] ?? $photo['file_path'] ?? '') : (string) $photo;
                    if ($filePath !== '') {
                        $normalizedUrl = str_starts_with($filePath, 'http') || str_starts_with($filePath, '/storage/')
                            ? $filePath
                            : '/storage/'.ltrim($filePath, '/');
                        $rawRelativePath = ltrim(str_replace('\\', '/', $filePath), '/');
                        if (str_starts_with($rawRelativePath, 'storage/')) {
                            $rawRelativePath = substr($rawRelativePath, strlen('storage/'));
                        }
                        $documentationPhotos[] = [
                            'photo_index' => (int) $pIdx,
                            'title' => (is_array($photo) ? ($photo['file_name'] ?? $photo['caption'] ?? null) : null)
                                ?? ('Photo '.($pIdx + 1)),
                            'file_path' => $rawRelativePath,
                            'url' => $normalizedUrl,
                            'stream_url' => $class ? "/portal/classes/{$class->id}/photos/{$pIdx}" : $normalizedUrl,
                        ];
                    }
                }
            }

            $startDateStr = $class?->start_date ? substr((string) $class->start_date, 0, 10) : null;
            $endDateStr = $class?->end_date ? substr((string) $class->end_date, 0, 10) : null;
            $referenceDate = $endDateStr ?? $startDateStr;
            $completionStatus = $e->completion_status ?? 'ONGOING';
            $isUpcoming = $referenceDate !== null
                && $referenceDate >= $today
                && ! in_array($completionStatus, ['PASSED', 'FAILED', 'CANCELLED'], true);

            $attendancePct = $e->attendance_percentage !== null ? (float) $e->attendance_percentage : 0.0;
            $isExcusedAbsence = in_array($e->leave_status, ['Absent - Sick', 'Absent - Maternity', 'Absent - Business'], true)
                || ((int) ($e->invitation_point ?? 1) === 0 && ($e->attendance_status ?? '') !== 'PRESENT');
            $isAttended = ($attendancePct >= 80.0)
                || ((int) ($e->point_add ?? 0) > 0)
                || (($e->attendance_status ?? '') === 'PRESENT')
                || ($completionStatus === 'PASSED' && ! $isExcusedAbsence);

            return [
                'id' => $e->id,
                'training_class_id' => $e->training_class_id,
                'participant_code' => $e->participant_code,
                'program_title' => $class?->program?->title ?? 'Program Pelatihan Bank',
                'program_code' => $class?->program?->program_code ?? 'TRN-BWS',
                'category' => $class?->program?->category ?? 'General Banking',
                'batch_name' => $class?->batch_name ?? 'Batch I',
                'class_code' => $class?->class_code ?? 'CLS-BWS',
                'start_date' => $startDateStr,
                'end_date' => $endDateStr,
                'location' => $class?->location_or_url ?? 'BWS Learning Center',
                'pic_name' => $class?->pic_name ?? 'HC Training PIC',
                'description' => $class?->description,
                'notes' => $class?->notes,
                'facilitator_name' => $class?->facilitator?->name ?? ($instructors[0]['name'] ?? 'Facilitator BWS'),
                'instructors' => $instructors,
                'materials' => $materials,
                'documentation_photos' => $documentationPhotos,
                'is_upcoming' => $isUpcoming,
                'is_excused_absence' => $isExcusedAbsence,
                'is_attended' => $isAttended,
                'passing_grade' => $class ? $this->scoring->resolvePassingGrade($class) : ParticipantScoringService::DEFAULT_PASSING_GRADE,
                'elapse_progress_pct' => (int) ($e->elapse_progress_pct ?? 0),
                'completion_status' => $completionStatus,
                'grade' => $e->grade,
                'pre_test_score' => $e->pre_test_score !== null ? (float) $e->pre_test_score : null,
                'post_test_score' => $e->post_test_score !== null ? (float) $e->post_test_score : null,
                'final_score' => $e->final_score !== null ? (float) $e->final_score : null,
                'attendance_percentage' => $attendancePct,
                'attendance_status' => $e->attendance_status,
                'attendance_remark' => $e->attendance_remark,
                'invitation_point' => (int) ($e->invitation_point ?? 1),
                'point_add' => (int) ($e->point_add ?? 0),
                'leave_status' => $e->leave_status,
                'leave_notes' => $e->leave_notes,
                'leave_attachment_url' => $e->leave_attachment_url,
                'commitment_signed_at' => $e->commitment_signed_at?->toIso8601String(),
                'has_evaluated' => $e->evaluation !== null,
                'evaluation' => $e->evaluation ? [
                    'evaluation_code' => $e->evaluation->evaluation_code,
                    'material_scores' => $e->evaluation->material_scores,
                    'instructor_scores' => $e->evaluation->instructor_scores,
                    'committee_scores' => $e->evaluation->committee_scores,
                    'material_avg' => $e->evaluation->material_avg,
                    'instructor_avg' => $e->evaluation->instructor_avg,
                    'committee_avg' => $e->evaluation->committee_avg,
                    'overall_avg' => $e->evaluation->overall_avg,
                    'feedback_notes' => $e->evaluation->feedback_notes,
                ] : null,
                'certificate_number' => $e->certificate_number ?? $e->certificate_id,
            ];
        })->values()->all();

        $tasks = $enrollments->map(function (ClassEnrollment $e): array {
            return [
                'id' => $e->id,
                'title' => 'Action Learning Plan: '.($e->trainingClass?->program?->title ?? 'Kompetensi Perbankan'),
                'class_title' => $e->trainingClass?->batch_name ?? 'Batch Pelatihan',
                'deadline' => $e->trainingClass?->end_date ? substr((string) $e->trainingClass->end_date, 0, 10) : null,
                'submitted_file' => $e->task_submission_url,
                'status' => $e->task_score !== null ? 'GRADED' : ($e->task_submission_url ? 'SUBMITTED' : 'PENDING'),
                'grade' => $e->task_score !== null ? (float) $e->task_score : null,
                'feedback' => $e->task_feedback,
            ];
        })->values()->all();

        $completedHours = (int) $enrollments->where('completion_status', 'PASSED')
            ->sum(fn (ClassEnrollment $e) => $e->trainingClass?->program?->duration_hours ?? 0);

        $enrolledCol = collect($enrolledClasses);
        $excusedClassesCount = $enrolledCol->where('is_excused_absence', true)->count();
        $eligibleClasses = $enrolledCol->where('is_excused_absence', false);
        $eligibleCount = $eligibleClasses->count();
        $attendedClassesCount = $eligibleClasses->where('is_attended', true)->count();
        $overallAttendancePct = $eligibleCount > 0
            ? (int) round(($attendedClassesCount / $eligibleCount) * 100)
            : 0;

        $upcomingClasses = $enrolledCol
            ->where('is_upcoming', true)
            ->sortBy(fn (array $c): string => ($c['start_date'] ?? '9999-12-31').'-'.str_pad((string) $c['id'], 10, '0', STR_PAD_LEFT))
            ->values()
            ->all();

        $allDocumentationPhotos = $enrolledCol
            ->flatMap(function (array $c) {
                return collect($c['documentation_photos'] ?? [])->map(fn (array $photo) => [
                    'class_id' => $c['training_class_id'],
                    'photo_index' => $photo['photo_index'],
                    'class_code' => $c['class_code'],
                    'class_name' => $c['program_title'],
                    'title' => $photo['title'],
                    'file_path' => $photo['file_path'],
                    'url' => $photo['url'],
                    'stream_url' => $photo['stream_url'],
                ]);
            })
            ->values()
            ->all();

        $filteredTransactions = $selectedYear === null
            ? $allUserTransactions
            : $allUserTransactions->filter(function (FinancialTransaction $trx) use ($selectedYear): bool {
                $trxYear = $trx->trainingProgram?->year
                    ?? ($trx->trainingClass?->start_date ? (int) substr((string) $trx->trainingClass->start_date, 0, 4) : null)
                    ?? ($trx->submitted_at ? (int) $trx->submitted_at->format('Y') : null)
                    ?? ($trx->created_at ? (int) $trx->created_at->format('Y') : null);

                return $trxYear === null || (int) $trxYear === $selectedYear;
            })->values();

        $transactions = $filteredTransactions
            ->map(fn (FinancialTransaction $trx) => $this->formatPortalTransaction($trx, (int) $user->id))
            ->values()
            ->all();

        $ongoingTransactionsCount = collect($transactions)->where('is_ongoing', true)->count();

        $availableClasses = TrainingClass::with('program')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TrainingClass $c) => [
                'id' => $c->id,
                'class_code' => $c->class_code,
                'batch_name' => $c->batch_name,
                'program_title' => $c->program?->title ?? 'Program Pelatihan Bank',
                'start_date' => $c->start_date ? substr((string) $c->start_date, 0, 10) : null,
                'end_date' => $c->end_date ? substr((string) $c->end_date, 0, 10) : null,
                'location' => $c->location_or_url ?? 'BWS Learning Center',
                'is_unlimited' => (bool) ($c->is_unlimited || $c->program?->isOpenForAll()),
                'max_quota' => ($c->is_unlimited || $c->program?->isOpenForAll()) ? null : (int) ($c->max_quota ?? 25),
            ])
            ->values()
            ->all();

        return response()->json([
            'user' => $user->only(['id', 'nik', 'name', 'email', 'role_name', 'department', 'branch']),
            'is_preview_mode' => $isPreviewMode,
            'active_year' => $activeYear,
            'selected_year' => $selectedYear ?? 'all',
            'available_years' => $availableYears,
            'kpis' => [
                'completed_hours' => $completedHours,
                'target_hours' => 20,
                'enrolled_classes_count' => count($enrolledClasses),
                'attendance_classes_present' => $attendedClassesCount,
                'attendance_classes_eligible' => $eligibleCount,
                'attendance_classes_excused' => $excusedClassesCount,
                'attendance_overall_pct' => $overallAttendancePct,
                'ongoing_transactions_count' => $ongoingTransactionsCount,
                'active_certificates_count' => $enrolledCol->where('completion_status', 'PASSED')->whereNotNull('certificate_number')->count(),
                'pending_tasks_count' => collect($tasks)->where('status', 'PENDING')->count(),
            ],
            'enrolledClasses' => $enrolledClasses,
            'upcomingClasses' => $upcomingClasses,
            'tasks' => $tasks,
            'documentationPhotos' => $allDocumentationPhotos,
            'transactions' => $transactions,
            'availableClasses' => $availableClasses,
            'evaluation_catalog' => $this->scoring->evaluationQuestionCatalog(),
        ]);
    }

    /**
     * Stream a class documentation photo to an enrolled participant (or authorized admin).
     */
    public function learnerClassPhoto(Request $request, int $classId, int $photoIndex): BinaryFileResponse|JsonResponse
    {
        $user = $request->user();
        $class = TrainingClass::findOrFail($classId);

        if (! Gate::forUser($user)->allows('downloadAttachment', $class)) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke dokumentasi kelas ini.'], 403);
        }

        $photos = is_array($class->documentation_photos) ? $class->documentation_photos : [];
        if (! array_key_exists($photoIndex, $photos)) {
            return response()->json(['message' => 'Foto dokumentasi tidak ditemukan.'], 404);
        }

        $entry = $photos[$photoIndex];
        $filePath = is_array($entry) ? (string) ($entry['file_path'] ?? $entry['url'] ?? '') : (string) $entry;
        $rawPath = ltrim(str_replace('\\', '/', $filePath), '/');
        if (str_starts_with($rawPath, 'storage/')) {
            $rawPath = substr($rawPath, strlen('storage/'));
        }

        $hasAllowedPrefix = str_starts_with($rawPath, 'attachments/classes/')
            || str_starts_with($rawPath, 'documentation/');

        if ($rawPath === '' || str_contains($rawPath, '..') || str_contains($rawPath, "\0") || ! $hasAllowedPrefix) {
            return response()->json(['message' => 'Path dokumentasi tidak valid.'], 422);
        }

        $resolvedPath = PrivateStorage::resolvePath($rawPath);
        if (! $resolvedPath) {
            return response()->json(['message' => 'File foto dokumentasi tidak ditemukan di server.'], 404);
        }

        return response()->file($resolvedPath, [
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Allow employee/participant to self-enroll in a class batch using its Class ID / class_code.
     */
    public function learnerJoinClass(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'class_code' => 'required|string|max:100',
        ]);

        $code = strtoupper(trim($validated['class_code']));
        $class = TrainingClass::with('program')
            ->whereRaw('UPPER(class_code) = ?', [$code])
            ->first();

        if (! $class) {
            return response()->json([
                'message' => "Class ID \"{$validated['class_code']}\" tidak ditemukan. Periksa kembali kode kelas Anda.",
            ], 404);
        }

        if ($class->dual_control_status !== 'APPROVED') {
            return response()->json([
                'message' => "Kelas {$class->class_code} belum berstatus APPROVED ({$class->dual_control_status}) sehingga tidak dapat diikuti.",
            ], 422);
        }

        $user = $request->user();
        $alreadyEnrolled = ClassEnrollment::where('training_class_id', $class->id)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (! empty($user->nik)) {
                    $q->orWhere('nik', $user->nik);
                }
            })
            ->exists();

        if ($alreadyEnrolled) {
            return response()->json([
                'message' => "Anda sudah terdaftar pada kelas {$class->class_code} ({$class->batch_name}).",
            ], 422);
        }

        $currentCount = ClassEnrollment::where('training_class_id', $class->id)->count();
        if (! $class->is_unlimited && ! $class->program?->isOpenForAll() && $class->max_quota && $currentCount >= $class->max_quota) {
            return response()->json([
                'message' => "Kuota kelas {$class->class_code} ({$class->max_quota} peserta) sudah penuh.",
            ], 422);
        }

        $enrollment = ClassEnrollment::create([
            'participant_code' => $this->scoring->generateParticipantCode(),
            'training_class_id' => $class->id,
            'user_id' => $user->id,
            'nik' => $user->nik,
            'participant_name' => $user->name,
            'department' => $user->department ?? 'Operations',
            'branch' => $user->branch ?? 'Kantor Pusat',
            'position' => $user->role_name ?? 'Employee',
            'completion_status' => 'ONGOING',
            'attendance_status' => 'REGISTERED',
            'attendance_percentage' => 0,
            'invitation_point' => 1,
            'point_add' => 0,
        ]);

        $class->update(['enrolled_count' => $currentCount + 1]);

        AuditLog::record('LEARNER_JOIN_CLASS', $enrollment, null, [
            'class_code' => $class->class_code,
            'participant_code' => $enrollment->participant_code,
        ]);

        return response()->json([
            'message' => "Berhasil bergabung ke kelas {$class->class_code} ({$class->program?->title}).",
            'enrollment' => $enrollment,
        ], 201);
    }

    /**
     * Create a participant reimbursement/claim transaction (multi-file items: Meals, Internet, etc.).
     */
    public function learnerStoreTransaction(Request $request): JsonResponse
    {
        $request->validate([
            'class_code' => 'required|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.remarks' => 'required|string|max:100',
            'items.*.amount' => 'required|numeric|min:1000',
            'items.*.file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
        ]);

        $code = strtoupper(trim($request->input('class_code')));
        $class = TrainingClass::with('program')
            ->whereRaw('UPPER(class_code) = ?', [$code])
            ->first();

        if (! $class) {
            return response()->json([
                'message' => "Class ID \"{$request->input('class_code')}\" tidak ditemukan.",
            ], 404);
        }

        if ($class->dual_control_status !== 'APPROVED') {
            return response()->json([
                'message' => "Kelas {$class->class_code} belum berstatus APPROVED ({$class->dual_control_status}) sehingga pengajuan klaim tidak dapat diproses.",
            ], 422);
        }

        $user = $request->user();
        $isEnrolled = ClassEnrollment::where('training_class_id', $class->id)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (! empty($user->nik)) {
                    $q->orWhere('nik', $user->nik);
                }
            })
            ->exists();

        if (! $isEnrolled) {
            return response()->json([
                'message' => "Anda belum terdaftar sebagai peserta pada kelas {$class->class_code}.",
            ], 422);
        }

        [$items, $totalAmount, $categorySummary, $descriptionSummary, $primaryReceiptUrl] = $this->extractTransactionItemsFromRequest($request);

        $trxNumber = FinancialTransaction::generateNextTrxNumber();
        $attributes = [
            'trx_number' => $trxNumber,
            'training_class_id' => $class->id,
            'category' => $categorySummary,
            'description' => $descriptionSummary,
            'amount' => $totalAmount,
            'maker_id' => $request->user()->id,
            'checker_id' => null,
            'status' => 'PENDING_APPROVAL',
            'receipt_attachment_url' => $primaryReceiptUrl,
        ];
        if (Schema::hasColumn('financial_transactions', 'items')) {
            $attributes['items'] = $items;
        }

        $trx = FinancialTransaction::create($attributes);
        app(PaymentWorkflowService::class)->syncTransactionToPaymentDetails($trx);

        AuditLog::record('LEARNER_SUBMIT_TRANSACTION', $trx, null, [
            'trx_number' => $trxNumber,
            'class_code' => $class->class_code,
            'amount' => $totalAmount,
            'items_count' => count($items),
        ]);

        return response()->json([
            'message' => "Pengajuan transaksi {$trxNumber} berhasil dikirim untuk verifikasi.",
            'transaction' => $this->formatPortalTransaction($trx->load(['trainingClass.program', 'trainingProgram']), (int) $request->user()->id),
        ], 201);
    }

    /**
     * Update a participant's pending or rejected transaction.
     */
    public function learnerUpdateTransaction(Request $request, int $id): JsonResponse
    {
        $trx = $this->authorizeLearnerTransaction($request, $id);

        if (in_array($trx->status, ['APPROVED', 'DISBURSED'], true)) {
            return response()->json([
                'message' => 'Transaksi yang sudah disetujui/dicairkan tidak dapat diubah lagi.',
            ], 422);
        }

        $request->validate([
            'class_code' => 'nullable|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.remarks' => 'required|string|max:100',
            'items.*.amount' => 'required|numeric|min:1000',
            'items.*.existing_file_url' => 'nullable|string|max:255',
            'items.*.existing_file_name' => 'nullable|string|max:255',
            'items.*.file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
        ]);

        $classId = $trx->training_class_id;
        if ($request->filled('class_code')) {
            $code = strtoupper(trim((string) $request->input('class_code')));
            $foundClass = TrainingClass::whereRaw('UPPER(class_code) = ?', [$code])->first();
            if (! $foundClass) {
                return response()->json([
                    'message' => "Class ID \"{$request->input('class_code')}\" tidak ditemukan.",
                ], 404);
            }
            $classId = $foundClass->id;
        }

        [$items, $totalAmount, $categorySummary, $descriptionSummary, $primaryReceiptUrl] = $this->extractTransactionItemsFromRequest($request);

        $updateData = [
            'training_class_id' => $classId,
            'category' => $categorySummary,
            'description' => $descriptionSummary,
            'amount' => $totalAmount,
            'status' => 'PENDING_APPROVAL',
            'checker_id' => null,
            'checker_notes' => null,
            'approved_at' => null,
            'receipt_attachment_url' => $primaryReceiptUrl ?? $trx->receipt_attachment_url,
        ];
        if (Schema::hasColumn('financial_transactions', 'items')) {
            $updateData['items'] = $items;
        }

        $trx->update($updateData);
        app(PaymentWorkflowService::class)->syncTransactionToPaymentDetails($trx);

        AuditLog::record('LEARNER_UPDATE_TRANSACTION', $trx, null, [
            'trx_number' => $trx->trx_number,
            'amount' => $totalAmount,
        ]);

        return response()->json([
            'message' => "Transaksi {$trx->trx_number} berhasil diperbarui.",
            'transaction' => $this->formatPortalTransaction($trx->fresh(['trainingClass.program', 'trainingProgram']), (int) $request->user()->id),
        ]);
    }

    /**
     * Delete a participant's pending or rejected transaction.
     */
    public function learnerDeleteTransaction(Request $request, int $id): JsonResponse
    {
        $trx = $this->authorizeLearnerTransaction($request, $id);

        if (in_array($trx->status, ['APPROVED', 'DISBURSED'], true)) {
            return response()->json([
                'message' => 'Transaksi yang sudah disetujui/dicairkan tidak dapat dihapus.',
            ], 422);
        }

        $trxNumber = $trx->trx_number;
        AuditLog::record('LEARNER_DELETE_TRANSACTION', $trx, null, [
            'trx_number' => $trxNumber,
        ]);
        $trx->delete();

        return response()->json([
            'message' => "Transaksi {$trxNumber} berhasil dihapus.",
        ]);
    }

    /**
     * Allow participant to confirm absence and upload supporting document (Sick/Business/Maternity/Busy).
     */
    public function learnerSubmitLeave(Request $request, int $id): JsonResponse
    {
        $enrollment = $this->authorizeLearnerEnrollment($request, $id);

        $validated = $request->validate([
            'leave_status' => 'required|in:Absent - Sick,Absent - Maternity,Absent - Business,Absent - Busy',
            'leave_notes' => 'nullable|string|max:1000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120',
        ]);

        $mapping = $this->scoring->mapAttendanceRemark($validated['leave_status']);

        $attachmentUrl = $enrollment->leave_attachment_url;
        if ($request->hasFile('attachment')) {
            $path = PrivateStorage::store($request->file('attachment'), 'attachments/leave');
            $attachmentUrl = '/storage/'.$path;
        }

        $enrollment->update([
            'leave_status' => $mapping['remark'],
            'leave_notes' => $validated['leave_notes'] ?? null,
            'leave_attachment_url' => $attachmentUrl,
            'attendance_remark' => $mapping['remark'],
            'attendance_status' => $mapping['enrollment_status'],
            'invitation_point' => $mapping['invitation_point'],
            'point_add' => $mapping['point_add'],
        ]);

        // Sync first/open class session attendance record if sessions exist
        $session = $enrollment->trainingClass?->sessions()->first();
        if ($session) {
            ClassAttendance::updateOrCreate(
                [
                    'training_class_id' => $enrollment->training_class_id,
                    'class_session_id' => $session->id,
                    'class_enrollment_id' => $enrollment->id,
                ],
                [
                    'user_id' => $enrollment->user_id,
                    'attendance_date' => $session->session_date,
                    'status' => $mapping['attendance_status'],
                    'notes' => $mapping['remark'].($validated['leave_notes'] ? ': '.$validated['leave_notes'] : ''),
                    'recorded_by' => $request->user()->id,
                ]
            );
        }

        AuditLog::record('LEARNER_SUBMIT_LEAVE_CONFIRMATION', $enrollment, null, [
            'leave_status' => $mapping['remark'],
            'invitation_point' => $mapping['invitation_point'],
            'point_add' => $mapping['point_add'],
            'attachment' => $attachmentUrl,
        ]);

        return response()->json([
            'message' => 'Konfirmasi ketidakhadiran berhasil dikirim.',
            'enrollment' => $enrollment->fresh(),
        ]);
    }

    /**
     * Participant submits structured List Evl Level-1 evaluation (1-4 scale across Material, Instructors, Committee).
     */
    public function learnerSubmitEvaluation(Request $request, int $id): JsonResponse
    {
        $enrollment = $this->authorizeLearnerEnrollment($request, $id);

        $validated = $request->validate([
            'material_scores' => 'required|array|size:3',
            'material_scores.*' => 'required|integer|min:1|max:4',
            'instructor_scores' => 'required|array|min:1|max:15',
            'instructor_scores.*.slot' => 'nullable|string|max:10',
            'instructor_scores.*.name' => 'nullable|string|max:150',
            'instructor_scores.*.scores' => 'required|array|size:3',
            'instructor_scores.*.scores.*' => 'required|integer|min:1|max:4',
            'committee_scores' => 'required|array|size:3',
            'committee_scores.*' => 'required|integer|min:1|max:4',
            'feedback_notes' => 'nullable|string|max:2000',
        ]);

        $computed = $this->scoring->computeEvaluationAverages(
            $validated['material_scores'],
            $validated['instructor_scores'],
            $validated['committee_scores']
        );

        $existingEval = ClassEvaluation::where('class_enrollment_id', $enrollment->id)->first();
        $evalCode = $existingEval?->evaluation_code ?? $this->scoring->generateEvaluationCode();

        $evaluation = ClassEvaluation::updateOrCreate(
            ['class_enrollment_id' => $enrollment->id],
            [
                'evaluation_code' => $evalCode,
                'training_class_id' => $enrollment->training_class_id,
                'user_id' => $enrollment->user_id ?? $request->user()->id,
                'material_scores' => array_map('intval', $validated['material_scores']),
                'instructor_scores' => $computed['instructor_scores'],
                'committee_scores' => array_map('intval', $validated['committee_scores']),
                'material_avg' => $computed['material_avg'],
                'instructor_avg' => $computed['instructor_avg'],
                'committee_avg' => $computed['committee_avg'],
                'overall_avg' => $computed['overall_avg'],
                'material_rating' => $computed['material_avg'] ?? 4,
                'instructor_rating' => $computed['instructor_avg'] ?? 4,
                'committee_rating' => $computed['committee_avg'] ?? 4,
                'facility_rating' => $computed['committee_avg'] ?? 4,
                'recommendation_rating' => $computed['overall_avg'] ?? 4,
                'feedback_notes' => $validated['feedback_notes'] ?? null,
            ]
        );

        $enrollment->update([
            'eval_material_rating' => $computed['material_avg'],
            'eval_instructor_rating' => $computed['instructor_avg'],
            'eval_committee_rating' => $computed['committee_avg'],
            'eval_facility_rating' => $computed['committee_avg'],
            'eval_notes' => $validated['feedback_notes'] ?? $enrollment->eval_notes,
        ]);

        AuditLog::record('LEARNER_SUBMIT_EVALUATION', $evaluation, null, [
            'evaluation_code' => $evalCode,
            'overall_avg' => $computed['overall_avg'],
        ]);

        return response()->json([
            'message' => 'Evaluasi pelatihan berhasil disimpan.',
            'evaluation' => $evaluation->fresh(),
        ]);
    }

    /**
     * Participant digitally signs post-training E-Commitment Letter.
     */
    public function learnerSignCommitment(Request $request, int $id): JsonResponse
    {
        $enrollment = $this->authorizeLearnerEnrollment($request, $id);

        $request->validate([
            'agreed' => 'required|accepted',
        ]);

        if ($enrollment->commitment_signed_at === null) {
            $enrollment->update([
                'commitment_signed_at' => now(),
            ]);

            AuditLog::record('LEARNER_SIGN_COMMITMENT', $enrollment, null, [
                'class_id' => $enrollment->training_class_id,
                'signed_at' => $enrollment->commitment_signed_at?->toIso8601String(),
            ]);
        }

        return response()->json([
            'message' => 'Surat Komitmen Elektronik (E-Commitment Letter) berhasil ditandatangani.',
            'commitment_signed_at' => $enrollment->commitment_signed_at?->toIso8601String(),
        ]);
    }

    private function authorizeLearnerEnrollment(Request $request, int $enrollmentId): ClassEnrollment
    {
        $enrollment = ClassEnrollment::with(['trainingClass.program'])->findOrFail($enrollmentId);
        $user = $request->user();

        $isAdminRole = in_array(
            $user->role_name ?? '',
            ['Super Admin', 'HC Learning Head (Checker)', 'Staff HC Training (Maker)'],
            true
        );

        if ((int) $enrollment->user_id !== (int) $user->id && ! $isAdminRole) {
            abort(403, 'Anda tidak memiliki akses untuk mengubah data kepesertaan ini.');
        }

        return $enrollment;
    }

    private function authorizeLearnerTransaction(Request $request, int $transactionId): FinancialTransaction
    {
        $trx = FinancialTransaction::with(['trainingClass.program'])->findOrFail($transactionId);
        $user = $request->user();

        $isAdminRole = in_array(
            $user->role_name ?? '',
            ['Super Admin', 'HC Learning Head (Checker)', 'Staff HC Training (Maker)'],
            true
        );

        if ((int) $trx->maker_id !== (int) $user->id && ! $isAdminRole) {
            abort(403, 'Anda tidak memiliki akses untuk mengubah transaksi ini.');
        }

        return $trx;
    }

    /**
     * @return array{0: array<int, array{remarks: string, amount: float, file_name: ?string, file_url: ?string}>, 1: float, 2: string, 3: string, 4: ?string}
     */
    private function extractTransactionItemsFromRequest(Request $request): array
    {
        $savedItems = [];
        $totalAmount = 0.0;
        $remarksList = [];
        $descParts = [];
        $primaryReceiptUrl = null;

        foreach ($request->input('items', []) as $idx => $itemInput) {
            $remarks = trim((string) ($itemInput['remarks'] ?? 'Expense'));
            $amount = (float) ($itemInput['amount'] ?? 0);
            $fileUrl = $itemInput['existing_file_url'] ?? null;
            $fileName = $itemInput['existing_file_name'] ?? null;

            if ($request->hasFile("items.{$idx}.file")) {
                $uploaded = $request->file("items.{$idx}.file");
                $path = PrivateStorage::store($uploaded, 'attachments/transactions');
                $fileUrl = '/storage/'.$path;
                $fileName = $uploaded->getClientOriginalName();
            }

            if ($primaryReceiptUrl === null && ! empty($fileUrl)) {
                $primaryReceiptUrl = substr((string) $fileUrl, 0, 255);
            }

            $savedItems[] = [
                'remarks' => $remarks,
                'amount' => $amount,
                'file_name' => $fileName ?: ($fileUrl ? basename((string) $fileUrl) : null),
                'file_url' => $fileUrl,
            ];
            $totalAmount += $amount;
            $remarksList[] = $remarks;
            $descParts[] = $remarks.' (Rp '.number_format($amount, 0, ',', '.').')';
        }

        $uniqueRemarks = array_values(array_unique(array_filter($remarksList)));
        $categorySummary = substr(implode(', ', $uniqueRemarks) ?: 'Participant Claim', 0, 100);
        $descriptionSummary = implode(' • ', $descParts);

        return [$savedItems, $totalAmount, $categorySummary, $descriptionSummary, $primaryReceiptUrl];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPortalTransaction(FinancialTransaction $trx, ?int $currentUserId = null): array
    {
        $items = is_array($trx->items) && $trx->items !== []
            ? $trx->items
            : [[
                'remarks' => $trx->category,
                'amount' => (float) $trx->amount,
                'file_name' => $trx->receipt_attachment_url ? basename((string) $trx->receipt_attachment_url) : null,
                'file_url' => $trx->receipt_attachment_url,
            ]];

        $statusLabel = match ($trx->status) {
            'APPROVED' => 'Approved (Payment Processing)',
            'DISBURSED' => 'Disbursed',
            'REJECTED' => 'Rejected',
            'REVISED' => 'Needs Revision',
            'DRAFT' => 'Draft',
            default => 'Processed',
        };

        $programTitle = $trx->trainingClass?->program?->title
            ?? $trx->trainingProgram?->title
            ?? $trx->trainingClass?->batch_name
            ?? 'Training Program';

        $classCode = $trx->trainingClass?->class_code
            ?? $trx->trainingProgram?->program_code
            ?? '-';

        $isOngoing = ! in_array($trx->status, ['DISBURSED', 'REJECTED', 'DRAFT'], true);
        $canModify = $currentUserId !== null
            && (int) $trx->maker_id === $currentUserId
            && in_array($trx->status, ['PENDING_APPROVAL', 'REVISED', 'REJECTED', 'DRAFT'], true);

        return [
            'id' => $trx->id,
            'trx_number' => $trx->trx_number,
            'training_class_id' => $trx->training_class_id,
            'training_program_id' => $trx->training_program_id,
            'class_code' => $classCode,
            'program_code' => $trx->trainingClass?->program?->program_code ?? $trx->trainingProgram?->program_code,
            'program_title' => $trx->trainingClass?->program?->title ?? $trx->trainingProgram?->title,
            'class_name' => $programTitle,
            'batch_name' => $trx->trainingClass?->batch_name ?? '-',
            'remarks' => $trx->category,
            'description' => $trx->description,
            'amount' => (float) $trx->amount,
            'status' => $trx->status,
            'status_label' => $statusLabel,
            'approval_status_badge' => $trx->approval_status_badge,
            'is_ongoing' => $isOngoing,
            'can_modify' => $canModify,
            'checker_notes' => $trx->checker_notes,
            'receipt_attachment_url' => $trx->receipt_attachment_url,
            'items' => $items,
            'created_at' => $trx->created_at?->toIso8601String(),
        ];
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::with('user')->orderByDesc('id');

        if ($request->filled('entity_types')) {
            $types = array_filter(array_map('trim', explode(',', (string) $request->input('entity_types'))));
            if (! empty($types)) {
                $query->where(function ($q) use ($types) {
                    foreach ($types as $type) {
                        $fqcn = str_contains($type, '\\') ? $type : 'App\\Models\\'.$type;
                        $q->orWhere('entity_type', $fqcn)
                            ->orWhere('entity_type', $type);
                    }
                });
            }
        }

        if ($request->filled('entity_id')) {
            $query->where('entity_id', (int) $request->input('entity_id'));
        }

        $limit = min(max((int) $request->input('limit', 25), 1), 100);

        return response()->json([
            'logs' => $query->limit($limit)->get(),
        ]);
    }

    public function exportAuditLogs(): StreamedResponse
    {
        AuditLog::record('EXPORT_AUDIT_LOGS_CSV', null, null, [
            'exported_by' => Auth::user()?->nik,
            'timestamp' => now()->toIso8601String(),
        ]);

        $fileName = 'bws_audit_trail_'.date('Ymd_His').'.csv';
        $logs = AuditLog::with('user')->orderByDesc('id')->get();

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($logs): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['ID', 'Timestamp (UTC)', 'User NIK', 'User Name', 'Role', 'Banking Action', 'Entity Type', 'Entity ID', 'IP Address', 'SHA-256 Chain Hash']);

            foreach ($logs as $log) {
                fputcsv($handle, [
                    $log->id,
                    $this->escapeCsvCell($log->created_at?->toIso8601String()),
                    $this->escapeCsvCell($log->user?->nik ?? 'SYSTEM'),
                    $this->escapeCsvCell($log->user?->name ?? 'System Kernel'),
                    $this->escapeCsvCell($log->user?->role_name ?? '-'),
                    $this->escapeCsvCell($log->action),
                    $this->escapeCsvCell($log->entity_type ?? '-'),
                    $this->escapeCsvCell($log->entity_id ?? '-'),
                    $this->escapeCsvCell($log->ip_address ?? '-'),
                    $this->escapeCsvCell($log->chain_hash ?? '-'),
                ]);
            }

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Neutralize CSV formula injection (CWE-1236) by prefixing dangerous leading chars.
     */
    private function escapeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }
}
