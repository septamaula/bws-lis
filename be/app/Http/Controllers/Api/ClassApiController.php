<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ClassAttendance;
use App\Models\ClassEnrollment;
use App\Models\ClassEvaluation;
use App\Models\ClassSession;
use App\Models\Karyawan;
use App\Models\ProgramEmployeeBudget;
use App\Models\ProgramParticipant;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\CompetencyAggregationService;
use App\Services\ParticipantScoringService;
use App\Services\ProgramBudgetSyncService;
use App\Services\ProgramMaterialSyncService;
use App\Support\PrivateStorage;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ClassApiController extends Controller
{
    public function __construct(
        private readonly ParticipantScoringService $scoring,
        private readonly CompetencyAggregationService $competencySync,
        private readonly ProgramBudgetSyncService $budgetSync,
        private readonly ProgramMaterialSyncService $materialSync,
    ) {}

    /**
     * List all classes with filtering & summary statistics.
     */
    public function index(Request $request): JsonResponse
    {
        $query = TrainingClass::with(['program.tnaProposal', 'tnaProposal', 'facilitator', 'maker', 'checker'])
            ->withCount(['enrollments', 'sessions']);

        if ($request->filled('year') && $request->year !== 'ALL') {
            $year = (int) $request->year;
            $query->where(function ($q) use ($year) {
                $q->whereHas('tnaProposal', fn ($tq) => $tq->where('year', $year))
                    ->orWhereHas('program', fn ($pq) => $pq->where('year', $year))
                    ->orWhereYear('start_date', $year);
            });
        }

        if ($request->filled('tna_id') && $request->tna_id !== 'ALL') {
            $tnaId = (int) $request->tna_id;
            $query->where(function ($q) use ($tnaId) {
                $q->where('tna_proposal_id', $tnaId)
                    ->orWhereHas('program', fn ($pq) => $pq->where('tna_proposal_id', $tnaId));
            });
        }

        if ($request->filled('program_id')) {
            $query->where('program_id', $request->program_id);
        }

        if ($request->filled('dual_control_status')) {
            $query->where('dual_control_status', $request->dual_control_status);
        }

        if ($request->filled('method')) {
            $method = (string) $request->input('method');
            $query->where('method', 'like', "%{$method}%");
        }

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('class_code', 'like', "%{$s}%")
                    ->orWhere('batch_name', 'like', "%{$s}%")
                    ->orWhere('location_or_url', 'like', "%{$s}%")
                    ->orWhere('trainer_name', 'like', "%{$s}%")
                    ->orWhereHas('program', function ($pq) use ($s) {
                        $pq->where('title', 'like', "%{$s}%")
                            ->orWhere('program_code', 'like', "%{$s}%");
                    });
            });
        }

        $classes = $query->orderByDesc('id')->get();

        // Calculate summary statistics
        $allClasses = TrainingClass::all();
        $totalClasses = $allClasses->count();
        $activeClasses = $allClasses->whereIn('dual_control_status', ['APPROVED', 'ONGOING'])->count();
        $pendingChecker = $allClasses->where('dual_control_status', 'PENDING_CHECKER')->count();
        $completedClasses = $allClasses->where('dual_control_status', 'COMPLETED')->count();
        $totalEnrolled = ClassEnrollment::count();

        return response()->json([
            'classes' => $classes,
            'stats' => [
                'total_classes' => $totalClasses,
                'active_classes' => $activeClasses,
                'pending_checker' => $pendingChecker,
                'completed_classes' => $completedClasses,
                'total_enrolled' => $totalEnrolled,
            ],
        ]);
    }

    /**
     * Get class detail with sessions, enrollments, attendance, and evaluation data.
     */
    public function show(int $id): JsonResponse
    {
        $class = TrainingClass::with([
            'program.tnaProposal',
            'facilitator',
            'maker',
            'checker',
            'sessions' => function ($q) {
                $q->orderBy('session_number');
            },
            'enrollments.user',
            'enrollments.attendances',
            'enrollments.evaluation',
        ])->findOrFail($id);

        // Fetch program nominated participants that are not yet enrolled in this class or another batch of the same program
        $enrolledNiks = $class->enrollments->pluck('nik')->filter()->toArray();

        // For BATCH programs, prevent cross-batch duplicates; for OPEN_FOR_ALL, participants are unlocked across classes.
        $isOpenForAllProgram = (bool) ($class->program && $class->program->isOpenForAll());
        $otherBatchEnrollments = ($class->program_id && ! $isOpenForAllProgram)
            ? ClassEnrollment::with([
                'trainingClass:id,program_id,batch_name,class_code',
                'attendances.session:id,session_number,day,training_material_id,session_name,topic,session_date',
                'evaluation:id,class_enrollment_id',
            ])
                ->whereHas('trainingClass', fn ($q) => $q->where('program_id', $class->program_id)->where('id', '!=', $class->id))
                ->get(['id', 'training_class_id', 'nik', 'participant_name', 'user_id', 'department', 'position', 'pre_test_score', 'post_test_score', 'final_score', 'certificate_number'])
            : collect();

        $otherEnrolledNiks = $otherBatchEnrollments->pluck('nik')->filter()->toArray();
        $excludedNominationNiks = array_values(array_unique(array_merge($enrolledNiks, $otherEnrolledNiks)));

        $availableProgramParticipants = $class->program_id
            ? ProgramParticipant::where('training_program_id', $class->program_id)
                ->whereNotIn('nik', $excludedNominationNiks)
                ->get()
            : collect();

        // Attendance Stats
        $totalSessions = $class->sessions->count();
        $totalEnrollments = $class->enrollments->count();
        $avgAttendancePct = $totalEnrollments > 0 ? round($class->enrollments->avg('attendance_percentage'), 1) : 0;
        $eligibleForCertCount = $class->enrollments->where('attendance_percentage', '>=', 80)->count();

        // Evaluation Stats
        $scoredEnrollments = $class->enrollments->whereNotNull('post_test_score');
        $avgPre = $class->enrollments->whereNotNull('pre_test_score')->avg('pre_test_score') ?? 0;
        $avgPost = $scoredEnrollments->avg('post_test_score') ?? 0;
        $gainPct = $avgPre > 0 ? round((($avgPost - $avgPre) / $avgPre) * 100, 1) : 0;
        $passedCount = $class->enrollments->where('completion_status', 'PASSED')->count();
        $failedCount = $class->enrollments->where('completion_status', 'FAILED')->count();

        // Kirkpatrick Evaluation Stats (Scale 1-4; single query computed in memory)
        $evaluations = $class->evaluations()->orderByDesc('id')->get();
        $avgMaterialRating = $evaluations->whereNotNull('material_avg')->avg('material_avg')
            ?? $evaluations->whereNotNull('material_rating')->avg('material_rating')
            ?? $class->enrollments->whereNotNull('eval_material_rating')->avg('eval_material_rating');
        $avgInstructorRating = $evaluations->whereNotNull('instructor_avg')->avg('instructor_avg')
            ?? $evaluations->whereNotNull('instructor_rating')->avg('instructor_rating')
            ?? $class->enrollments->whereNotNull('eval_instructor_rating')->avg('eval_instructor_rating');
        $avgCommitteeRating = $evaluations->whereNotNull('committee_avg')->avg('committee_avg')
            ?? $evaluations->whereNotNull('committee_rating')->avg('committee_rating')
            ?? $class->enrollments->whereNotNull('eval_committee_rating')->avg('eval_committee_rating');
        $avgOverallRating = $evaluations->whereNotNull('overall_avg')->avg('overall_avg');

        $totalInvitationPoints = (int) $class->enrollments->sum(fn ($e) => (int) ($e->invitation_point ?? 1));
        $totalPointAdd = (int) $class->enrollments->sum(fn ($e) => (int) ($e->point_add ?? 0));

        $classL1Evaluation = $evaluations->firstWhere('class_enrollment_id', null);

        return response()->json([
            'class' => $class,
            'class_l1_evaluation' => $classL1Evaluation ? [
                'instructor_rating' => $classL1Evaluation->instructor_rating,
                'material_rating' => $classL1Evaluation->material_rating,
                'committee_rating' => $classL1Evaluation->committee_rating,
                'material_scores' => $classL1Evaluation->material_scores,
                'instructor_scores' => $classL1Evaluation->instructor_scores,
                'committee_scores' => $classL1Evaluation->committee_scores,
                'overall_avg' => $classL1Evaluation->overall_avg,
                'feedback_notes' => $classL1Evaluation->feedback_notes,
            ] : null,
            'stats' => [
                'total_sessions' => $totalSessions,
                'total_enrolled' => $totalEnrollments,
                'avg_attendance_pct' => $avgAttendancePct,
                'eligible_for_cert_count' => $eligibleForCertCount,
                'total_invitation_points' => $totalInvitationPoints,
                'total_point_add' => $totalPointAdd,
                'avg_pre_test' => round($avgPre, 1),
                'avg_post_test' => round($avgPost, 1),
                'competency_gain_pct' => $gainPct,
                'passed_count' => $passedCount,
                'failed_count' => $failedCount,
                'pass_rate_pct' => $totalEnrollments > 0 ? round(($passedCount / $totalEnrollments) * 100, 1) : 0,
                'avg_material_rating' => $avgMaterialRating !== null ? round((float) $avgMaterialRating, 2) : null,
                'avg_instructor_rating' => $avgInstructorRating !== null ? round((float) $avgInstructorRating, 2) : null,
                'avg_committee_rating' => $avgCommitteeRating !== null ? round((float) $avgCommitteeRating, 2) : null,
                'avg_overall_rating' => $avgOverallRating !== null ? round((float) $avgOverallRating, 2) : null,
            ],
            'available_program_participants' => $availableProgramParticipants,
            'other_batch_enrollments' => $otherBatchEnrollments->map(fn ($e) => [
                'id' => $e->id,
                'training_class_id' => $e->training_class_id,
                'nik' => $e->nik,
                'participant_name' => $e->participant_name,
                'user_id' => $e->user_id,
                'department' => $e->department,
                'position' => $e->position,
                'batch_name' => $e->trainingClass?->batch_name,
                'class_code' => $e->trainingClass?->class_code,
                'has_scores_or_cert' => $e->pre_test_score !== null
                    || $e->post_test_score !== null
                    || $e->final_score !== null
                    || ! empty($e->certificate_number)
                    || $e->evaluation !== null,
                'recorded_sessions' => $e->attendances->map(fn ($a) => [
                    'session_number' => (int) ($a->session?->session_number ?? 1),
                    'day' => (int) ($a->session?->day ?? 1),
                    'training_material_id' => $a->session?->training_material_id,
                    'topic' => $a->session?->topic ?: ($a->session?->session_name ?? 'Sesi '.($a->session?->session_number ?? 1)),
                    'status' => $a->status,
                ])->values(),
            ])->values(),
        ]);
    }

    /**
     * Store a new Training Class Batch linked to a Program.
     * Supports: "1 program bisa beberapa class".
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'program_id' => 'required|exists:training_programs,id',
            'tna_proposal_id' => 'nullable|exists:tna_proposals,id',
            'class_code' => 'nullable|string|max:50',
            'pic_name' => 'nullable|string|max:150',
            'pic_user_ids' => 'nullable|array|max:20',
            'pic_user_ids.*' => 'integer|exists:users,id',
            'batch_name' => 'required|string|max:255',
            'method' => 'required|string|max:100',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'daily_schedule' => 'nullable|string|max:100',
            'duration_hours' => 'nullable|numeric|min:0.5|max:1000',
            'duration_days' => 'nullable|integer|min:1|max:365',
            'location_or_url' => 'required|string',
            'max_quota' => 'nullable|integer|min:1|max:5000',
            'is_unlimited' => 'nullable|boolean',
            'facilitator_id' => 'nullable|exists:users,id',
            'trainer_name' => 'nullable|string|max:150',
            'instructors' => 'nullable|array|max:15',
            'instructors.*' => 'nullable|string|max:150',
            'passing_grade' => 'nullable|integer|min:0|max:100',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'sessions' => 'nullable|array',
            'documents' => 'nullable|array',
            'documentation_photos' => 'nullable|array',
            'evaluation_config' => 'nullable|array',
            'enrolled_participants' => 'nullable|array',
            'auto_approve' => 'nullable|boolean',
        ]);

        $program = TrainingProgram::findOrFail($validated['program_id']);

        $isUnlimited = $program->isOpenForAll() || $request->boolean('is_unlimited', false);
        if (! $isUnlimited && empty($validated['max_quota'])) {
            return response()->json([
                'message' => 'Kapasitas kuota kelas wajib diisi minimal 1 peserta untuk program tipe Batch.',
            ], 422);
        }
        $maxQuota = $isUnlimited ? null : (int) $validated['max_quota'];

        $this->validateClassDatesWithinProgram($program, $validated['start_date'], $validated['end_date']);

        if (! $program->isOpenForAll() && ! empty($validated['enrolled_participants']) && is_array($validated['enrolled_participants'])) {
            $this->assertNoDuplicateProgramEnrollments($program->id, $validated['enrolled_participants']);
        }
        // Class Code: use provided or auto generate
        if (! empty($validated['class_code'])) {
            $classCode = $validated['class_code'];
        } else {
            $existingClassesCount = TrainingClass::where('program_id', $program->id)->count();
            $batchNumber = $existingClassesCount + 1;
            $progCodeClean = preg_replace('/[^A-Za-z0-9]/', '', $program->program_code);
            $suffix = $program->isOpenForAll()
                ? ($batchNumber === 1 ? 'ALL' : 'C'.$batchNumber)
                : 'B'.$batchNumber;
            $classCode = 'CLS-'.date('Y').'-'.substr($progCodeClean, -6).'-'.$suffix;
            while (TrainingClass::where('class_code', $classCode)->exists()) {
                $batchNumber++;
                $nextSuffix = $program->isOpenForAll() ? 'C'.$batchNumber : 'B'.$batchNumber;
                $classCode = 'CLS-'.date('Y').'-'.substr($progCodeClean, -6).'-'.$nextSuffix;
            }
        }

        $user = $request->user();
        $isApproverRole = in_array($user->role_name ?? '', ['Super Admin', 'HC Learning Head (Checker)', 'Executive', 'Dept Head']);
        $autoApprove = $request->boolean('auto_approve', false) && $isApproverRole;

        $dualControlStatus = $autoApprove ? 'APPROVED' : 'PENDING_CHECKER';

        $defaultDays = max(1, Carbon::parse($validated['start_date'])->diffInDays(Carbon::parse($validated['end_date'])) + 1);
        $durationDays = isset($validated['duration_days']) && $validated['duration_days'] !== null
            ? (int) $validated['duration_days']
            : $defaultDays;
        $durationHours = isset($validated['duration_hours']) && $validated['duration_hours'] !== null
            ? (float) $validated['duration_hours']
            : (float) ($program->duration_hours ?? ($durationDays * 8));

        $picUserIds = ! empty($validated['pic_user_ids'])
            ? array_values(array_unique(array_map('intval', $validated['pic_user_ids'])))
            : [];
        $picNamesFromUsers = ! empty($picUserIds)
            ? User::whereIn('id', $picUserIds)->orderBy('name')->pluck('name')->all()
            : [];
        $resolvedPicName = ! empty($picNamesFromUsers)
            ? mb_substr(implode(', ', $picNamesFromUsers), 0, 150)
            : ($validated['pic_name'] ?? ($user->name ?? 'Staff HC Training'));

        $class = TrainingClass::create([
            'program_id' => $program->id,
            'tna_proposal_id' => $validated['tna_proposal_id'] ?? $program->tna_proposal_id,
            'class_code' => $classCode,
            'pic_name' => $resolvedPicName,
            'pic_user_ids' => ! empty($picUserIds) ? $picUserIds : null,
            'batch_name' => $validated['batch_name'],
            'method' => $validated['method'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'daily_schedule' => $validated['daily_schedule'] ?? '08:30 - 16:30 WIB',
            'duration_hours' => $durationHours,
            'duration_days' => $durationDays,
            'location_or_url' => $validated['location_or_url'],
            'max_quota' => $maxQuota,
            'is_unlimited' => $isUnlimited,
            'enrolled_count' => 0,
            'facilitator_id' => $validated['facilitator_id'] ?? null,
            'trainer_name' => $validated['trainer_name'] ?? ($program->trainer_name ?? ($program->facilitator ?? 'Tim Fasilitator BWS')),
            'instructors' => ! empty($validated['instructors']) ? array_values(array_filter($validated['instructors'])) : null,
            'passing_grade' => $validated['passing_grade'] ?? ($program->passing_grade ?? ParticipantScoringService::DEFAULT_PASSING_GRADE),
            'description' => $validated['description'] ?? "Batch pelaksanaan untuk program {$program->title}",
            'notes' => $validated['notes'] ?? null,
            'documents' => $validated['documents'] ?? [],
            'documentation_photos' => $validated['documentation_photos'] ?? [],
            'evaluation_config' => $validated['evaluation_config'] ?? [],
            'dual_control_status' => $dualControlStatus,
            'maker_id' => $user->id,
            'checker_id' => $autoApprove ? $user->id : null,
            'checker_notes' => $autoApprove ? 'Disetujui otomatis saat pembuatan oleh otoritas pembina.' : null,
            'approved_at' => $autoApprove ? now() : null,
            'is_attendance_open' => true,
        ]);

        // Create Sessions from submitted payload, or inherit from parent Program materials
        if (! empty($validated['sessions']) && is_array($validated['sessions'])) {
            foreach ($validated['sessions'] as $idx => $s) {
                $moduleLoc = ! empty($s['location_or_url']) ? trim((string) $s['location_or_url']) : null;
                ClassSession::create([
                    'training_class_id' => $class->id,
                    'training_material_id' => $s['training_material_id'] ?? null,
                    'material_code' => $s['material_code'] ?? ('MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT)),
                    'session_number' => $idx + 1,
                    'session_name' => $s['session_name'] ?? ($s['topic'] ?? 'Sesi '.($idx + 1)),
                    'session_date' => $s['session_date'] ?? $class->start_date,
                    'start_time' => $s['start_time'] ?? '08:30',
                    'end_time' => $s['end_time'] ?? '16:30',
                    'duration_hours' => isset($s['duration_hours']) ? (float) $s['duration_hours'] : 2,
                    'topic' => $s['topic'] ?? null,
                    'day' => ! empty($s['day']) ? (int) $s['day'] : null,
                    'trainer_name' => $s['trainer_name'] ?? $class->trainer_name,
                    'location_or_url' => $moduleLoc ?? $class->location_or_url,
                    'material_file_name' => $s['material_file_name'] ?? ($this->materialSync->isModuleLocation($moduleLoc) ? basename($moduleLoc) : null),
                ]);
            }
            $this->materialSync->syncFromClass($class, $validated['sessions']);
        } elseif (! empty($program->materials) && is_array($program->materials)) {
            $normalized = $this->materialSync->normalizeProgramMaterials($program->materials);
            $this->materialSync->syncClassSessionsToMaterials($class, $normalized);
        }

        // Enroll Initial Participants
        $enrolledCount = 0;
        if (! empty($validated['enrolled_participants']) && is_array($validated['enrolled_participants'])) {
            foreach ($validated['enrolled_participants'] as $p) {
                ClassEnrollment::create([
                    'participant_code' => $p['participant_code'] ?? $this->scoring->generateParticipantCode(),
                    'training_class_id' => $class->id,
                    'user_id' => $p['user_id'] ?? null,
                    'nik' => $p['nik'] ?? null,
                    'participant_name' => $p['name'] ?? $p['participant_name'] ?? 'Peserta BWS',
                    'department' => $p['department'] ?? 'Operations',
                    'branch' => $p['branch'] ?? 'Kantor Pusat',
                    'position' => $p['position'] ?? 'Staff',
                    'attendance_status' => 'REGISTERED',
                    'completion_status' => 'NOT_STARTED',
                    'attendance_percentage' => 0,
                ]);
                $enrolledCount++;
            }
        }

        $class->update(['enrolled_count' => $enrolledCount]);

        AuditLog::record('CREATE_TRAINING_CLASS', $class, null, [
            'class_code' => $classCode,
            'batch_name' => $class->batch_name,
            'program' => $program->title,
            'enrolled_count' => $enrolledCount,
        ]);

        return response()->json([
            'message' => "Batch Kelas {$classCode} ({$class->batch_name}) berhasil dibuat untuk program {$program->title}.",
            'class' => $class->load(['program.tnaProposal', 'tnaProposal', 'sessions', 'enrollments']),
        ], 201);
    }

    /**
     * Update class details.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);
        $oldClass = $class->toArray();

        $validated = $request->validate([
            'program_id' => 'sometimes|required|exists:training_programs,id',
            'tna_proposal_id' => 'nullable|exists:tna_proposals,id',
            'class_code' => 'nullable|string|max:50',
            'pic_name' => 'nullable|string|max:150',
            'pic_user_ids' => 'nullable|array|max:20',
            'pic_user_ids.*' => 'integer|exists:users,id',
            'batch_name' => 'sometimes|required|string|max:255',
            'method' => 'sometimes|required|string|max:100',
            'start_date' => 'sometimes|required|date',
            'end_date' => 'sometimes|required|date|after_or_equal:start_date',
            'daily_schedule' => 'nullable|string|max:100',
            'duration_hours' => 'nullable|numeric|min:0.5|max:1000',
            'duration_days' => 'nullable|integer|min:1|max:365',
            'location_or_url' => 'sometimes|required|string',
            'max_quota' => 'nullable|integer|min:1|max:5000',
            'is_unlimited' => 'nullable|boolean',
            'facilitator_id' => 'nullable|exists:users,id',
            'trainer_name' => 'nullable|string|max:150',
            'instructors' => 'nullable|array|max:15',
            'instructors.*' => 'nullable|string|max:150',
            'passing_grade' => 'nullable|integer|min:0|max:100',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'is_attendance_open' => 'nullable|boolean',
            'dual_control_status' => 'nullable|string',
            'sessions' => 'nullable|array',
            'documents' => 'nullable|array',
            'documentation_photos' => 'nullable|array',
            'evaluation_config' => 'nullable|array',
            'enrolled_participants' => 'nullable|array',
        ]);

        if (array_key_exists('pic_user_ids', $validated)) {
            $picUserIds = array_values(array_unique(array_map('intval', $validated['pic_user_ids'] ?? [])));
            $validated['pic_user_ids'] = ! empty($picUserIds) ? $picUserIds : null;
            if (! empty($picUserIds)) {
                $picNames = User::whereIn('id', $picUserIds)->orderBy('name')->pluck('name')->all();
                $validated['pic_name'] = mb_substr(implode(', ', $picNames), 0, 150);
            } elseif (! array_key_exists('pic_name', $validated)) {
                $validated['pic_name'] = null;
            }
        }

        $targetProgram = isset($validated['program_id'])
            ? TrainingProgram::findOrFail($validated['program_id'])
            : $class->program;
        $effectiveStart = $validated['start_date'] ?? $class->start_date?->toDateString();
        $effectiveEnd = $validated['end_date'] ?? $class->end_date?->toDateString();
        if ($targetProgram && $effectiveStart && $effectiveEnd) {
            $this->validateClassDatesWithinProgram($targetProgram, $effectiveStart, $effectiveEnd);
        }

        if ($targetProgram && isset($validated['enrolled_participants']) && is_array($validated['enrolled_participants'])) {
            $this->assertNoDuplicateProgramEnrollments($targetProgram->id, $validated['enrolled_participants'], $class->id);
        }

        if (($targetProgram && $targetProgram->isOpenForAll()) || $request->boolean('is_unlimited', false)) {
            $validated['is_unlimited'] = true;
            $validated['max_quota'] = null;
        }

        $class->update($validated);

        // Sync sessions in-place when possible so attendance foreign keys (class_session_id) are preserved
        if (isset($validated['sessions']) && is_array($validated['sessions'])) {
            $existingSessions = $class->sessions()->orderBy('session_number')->get()->values();
            $keptSessionIds = [];
            foreach ($validated['sessions'] as $idx => $s) {
                $moduleLoc = ! empty($s['location_or_url']) ? trim((string) $s['location_or_url']) : null;
                $payloadSession = [
                    'training_material_id' => $s['training_material_id'] ?? null,
                    'material_code' => $s['material_code'] ?? ('MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT)),
                    'session_number' => $idx + 1,
                    'session_name' => $s['session_name'] ?? ($s['topic'] ?? 'Sesi '.($idx + 1)),
                    'session_date' => $s['session_date'] ?? $class->start_date,
                    'start_time' => $s['start_time'] ?? '08:30',
                    'end_time' => $s['end_time'] ?? '16:30',
                    'duration_hours' => isset($s['duration_hours']) ? (float) $s['duration_hours'] : 2,
                    'topic' => $s['topic'] ?? null,
                    'day' => ! empty($s['day']) ? (int) $s['day'] : null,
                    'trainer_name' => $s['trainer_name'] ?? $class->trainer_name,
                    'location_or_url' => $moduleLoc ?? $class->location_or_url,
                    'material_file_name' => $s['material_file_name'] ?? ($this->materialSync->isModuleLocation($moduleLoc) ? basename($moduleLoc) : null),
                ];
                $existingSess = ! empty($s['id'])
                    ? $existingSessions->firstWhere('id', (int) $s['id'])
                    : $existingSessions->get($idx);
                if ($existingSess) {
                    $existingSess->update($payloadSession);
                    $keptSessionIds[] = $existingSess->id;
                } else {
                    $createdSess = ClassSession::create(array_merge(['training_class_id' => $class->id], $payloadSession));
                    $keptSessionIds[] = $createdSess->id;
                }
            }
            if (empty($keptSessionIds)) {
                $class->sessions()->delete();
            } else {
                $class->sessions()->whereNotIn('id', $keptSessionIds)->delete();
            }
            $this->materialSync->syncFromClass($class, $validated['sessions']);
        }

        // Sync enrolled participants in-place so existing attendances, scores, and employee budgets are preserved
        if (isset($validated['enrolled_participants']) && is_array($validated['enrolled_participants'])) {
            $existingEnrollments = $class->enrollments()->get();
            $keptEnrollmentIds = [];
            foreach ($validated['enrolled_participants'] as $p) {
                $pNik = ! empty($p['nik']) ? strtolower(trim((string) $p['nik'])) : null;
                $pName = strtolower(trim((string) ($p['name'] ?? $p['participant_name'] ?? '')));

                $existingEnr = $existingEnrollments->first(function ($e) use ($p, $pNik, $pName, $keptEnrollmentIds) {
                    if (in_array($e->id, $keptEnrollmentIds, true)) {
                        return false;
                    }
                    if (! empty($p['id']) && (int) $e->id === (int) $p['id']) {
                        return true;
                    }
                    if ($pNik && $e->nik && strtolower(trim((string) $e->nik)) === $pNik) {
                        return true;
                    }

                    return $pName !== '' && $e->participant_name && strtolower(trim((string) $e->participant_name)) === $pName;
                });

                if ($existingEnr) {
                    $existingEnr->update([
                        'user_id' => $p['user_id'] ?? $existingEnr->user_id,
                        'nik' => $p['nik'] ?? $existingEnr->nik,
                        'participant_name' => $p['name'] ?? $p['participant_name'] ?? $existingEnr->participant_name,
                        'department' => $p['department'] ?? $existingEnr->department,
                        'branch' => $p['branch'] ?? $existingEnr->branch,
                        'position' => $p['position'] ?? $existingEnr->position,
                    ]);
                    $keptEnrollmentIds[] = $existingEnr->id;
                } else {
                    $createdEnr = ClassEnrollment::create([
                        'participant_code' => $p['participant_code'] ?? $this->scoring->generateParticipantCode(),
                        'training_class_id' => $class->id,
                        'user_id' => $p['user_id'] ?? null,
                        'nik' => $p['nik'] ?? null,
                        'participant_name' => $p['name'] ?? $p['participant_name'] ?? 'Peserta BWS',
                        'department' => $p['department'] ?? 'Operations',
                        'branch' => $p['branch'] ?? 'Kantor Pusat',
                        'position' => $p['position'] ?? 'Staff',
                        'attendance_status' => 'REGISTERED',
                        'completion_status' => 'NOT_STARTED',
                        'attendance_percentage' => 0,
                        'invitation_point' => 1,
                        'point_add' => 0,
                    ]);
                    if ($class->program_id) {
                        $this->relinkDetachedProgramBudget((int) $class->program_id, $createdEnr);
                    }
                    $keptEnrollmentIds[] = $createdEnr->id;
                }
            }

            $removedEnrollments = $existingEnrollments->whereNotIn('id', $keptEnrollmentIds);
            foreach ($removedEnrollments as $rem) {
                $rem->attendances()->delete();
                $rem->evaluation()->delete();
                $this->detachProgramBudget($rem, $class->program_id ? (int) $class->program_id : null);
                $rem->delete();
            }

            $class->update(['enrolled_count' => $class->enrollments()->count()]);
        }

        AuditLog::record('UPDATE_TRAINING_CLASS', $class, $oldClass, $class->fresh()->toArray());

        return response()->json([
            'message' => "Data Batch Kelas {$class->class_code} berhasil diperbarui.",
            'class' => $class->fresh(['program.tnaProposal', 'tnaProposal', 'sessions', 'enrollments']),
        ]);
    }

    /**
     * Delete a training class batch.
     */
    public function destroy(int $id): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);
        $oldClass = $class->toArray();
        $classCode = $class->class_code;
        $programId = $class->program_id;
        $class->sessions()->delete();
        $class->enrollments()->delete();
        $class->attendances()->delete();
        $class->evaluations()->delete();
        $class->delete();

        if ($programId && ($program = TrainingProgram::find($programId))) {
            $this->budgetSync->recalculateProgramBudgets($program);
        }

        AuditLog::record('DELETE_TRAINING_CLASS', $class, $oldClass, null);

        return response()->json([
            'message' => "Kelas {$classCode} berhasil dihapus.",
        ]);
    }

    /**
     * Upload an attachment file for class (materials, documents, or photos).
     */
    public function uploadAttachment(Request $request): JsonResponse
    {
        $isPhoto = $request->input('type') === 'photo';
        $allowedExtensions = $isPhoto
            ? ['jpg', 'jpeg', 'png', 'webp']
            : ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'webp'];
        $allowedList = implode(',', $allowedExtensions);

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:20480',
                'mimes:'.$allowedList,
                'extensions:'.$allowedList,
            ],
            'type' => 'nullable|string|in:photo,doc,document,material',
        ]);

        $file = $request->file('file');
        $fileName = basename($file->getClientOriginalName());
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, $allowedExtensions, true)) {
            return response()->json([
                'message' => 'Ekstensi file tidak diizinkan.',
            ], 422);
        }

        $safeBase = Str::slug(pathinfo($fileName, PATHINFO_FILENAME)) ?: 'attachment';
        $storedName = date('YmdHis').'_'.Str::lower(Str::random(6)).'_'.$safeBase.'.'.$ext;
        $subfolder = $isPhoto ? 'attachments/classes/photos' : 'attachments/classes/docs';
        $path = PrivateStorage::storeAs($file, $subfolder, $storedName);

        return response()->json([
            'message' => 'File berhasil diunggah.',
            'file_name' => $fileName,
            'file_path' => $path,
            'file_size' => $file->getSize(),
        ]);
    }

    /**
     * Download a previously uploaded class attachment (material, supporting document, or photo).
     */
    public function downloadAttachment(Request $request): BinaryFileResponse|JsonResponse
    {
        $request->validate([
            'path' => 'required|string|max:500',
            'name' => 'nullable|string|max:255',
        ]);

        $rawPath = ltrim(str_replace('\\', '/', (string) $request->query('path')), '/');
        if (str_starts_with($rawPath, 'storage/')) {
            $rawPath = substr($rawPath, strlen('storage/'));
        }

        if (! str_starts_with($rawPath, 'attachments/classes/') || str_contains($rawPath, '..')) {
            return response()->json(['message' => 'Path file lampiran tidak valid.'], 422);
        }

        $user = $request->user();
        $fileNameToMatch = basename($rawPath);
        $matchingClasses = TrainingClass::query()
            ->where(function ($query) use ($rawPath, $fileNameToMatch) {
                $query->where('documents', 'like', '%'.$rawPath.'%')
                    ->orWhere('documentation_photos', 'like', '%'.$rawPath.'%')
                    ->orWhere('documents', 'like', '%'.$fileNameToMatch.'%')
                    ->orWhere('documentation_photos', 'like', '%'.$fileNameToMatch.'%');
            })
            ->get();

        if ($matchingClasses->isNotEmpty()) {
            $authorized = $matchingClasses->contains(
                fn (TrainingClass $class) => Gate::forUser($user)->allows('downloadAttachment', $class)
            );
        } else {
            $authorized = Gate::forUser($user)->allows('downloadUnlinkedAttachment', TrainingClass::class);
        }

        if (! $authorized) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk mengunduh lampiran kelas ini.'], 403);
        }

        $resolvedPath = PrivateStorage::resolvePath($rawPath);
        if (! $resolvedPath) {
            return response()->json(['message' => 'File lampiran tidak ditemukan di server.'], 404);
        }

        $requestedName = trim((string) $request->query('name', ''));
        $fallbackBase = basename($rawPath);
        $downloadName = $requestedName !== '' ? basename($requestedName) : $fallbackBase;

        return response()->download($resolvedPath, $downloadName);
    }

    /**
     * Dual-Control Maker-Checker Approval for Class Batch.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'decision' => 'required|in:APPROVED,REJECTED',
            'checker_notes' => 'nullable|string',
        ]);

        $class = TrainingClass::findOrFail($id);
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));

        if (! $isSuperAdmin && ! $user?->hasAccess('class/checker_approve')) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses Checker (class/checker_approve) untuk menyetujui batch kelas.',
            ], 403);
        }

        if ($class->maker_id === $user->id && ! in_array($user->role_name ?? '', ['Super Admin', 'Executive'])) {
            return response()->json([
                'message' => 'Pelanggaran Dual Control Perbankan: Maker dilarang menyetujui transaksi yang dibuat sendiri!',
            ], 403);
        }

        if ($class->dual_control_status !== 'PENDING_CHECKER') {
            return response()->json([
                'message' => "Status kelas saat ini ({$class->dual_control_status}) tidak dapat diproses. Hanya kelas berstatus PENDING_CHECKER yang dapat disetujui atau ditolak.",
            ], 422);
        }

        $oldStatus = $class->dual_control_status;
        $class->update([
            'dual_control_status' => $request->decision,
            'checker_id' => $user->id,
            'checker_notes' => $request->checker_notes,
            'approved_at' => now(),
        ]);

        AuditLog::record('CHECKER_DECISION_CLASS', $class, ['status' => $oldStatus], [
            'decision' => $request->decision,
            'checker' => $user->nik,
            'notes' => $request->checker_notes,
        ]);

        return response()->json([
            'message' => "Status Dual-Control Batch {$class->class_code} telah diperbarui: {$request->decision}",
            'class' => $class->fresh(['program', 'maker', 'checker']),
        ]);
    }

    /**
     * Enroll participant(s) into the class.
     */
    public function enroll(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);

        $request->validate([
            'participants' => 'required|array|min:1',
            'participants.*.nik' => 'nullable|string',
            'participants.*.name' => 'nullable|string',
            'participants.*.department' => 'nullable|string',
            'participants.*.branch' => 'nullable|string',
            'participants.*.position' => 'nullable|string',
            'participants.*.user_id' => 'nullable|exists:users,id',
        ]);

        if ($class->program_id) {
            $this->assertNoDuplicateProgramEnrollments($class->program_id, $request->participants, $class->id);
        }

        $added = DB::transaction(function () use ($request, $class) {
            $existingUserIds = ClassEnrollment::where('training_class_id', $class->id)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->flip()
                ->all();
            $existingNiks = ClassEnrollment::where('training_class_id', $class->id)
                ->whereNotNull('nik')
                ->pluck('nik')
                ->map(fn ($nik) => mb_strtolower(trim((string) $nik)))
                ->flip()
                ->all();

            $addedCount = 0;
            foreach ($request->participants as $p) {
                $uid = ! empty($p['user_id']) ? (int) $p['user_id'] : null;
                $nikKey = ! empty($p['nik']) ? mb_strtolower(trim((string) $p['nik'])) : null;

                if (($uid && isset($existingUserIds[$uid])) || ($nikKey && isset($existingNiks[$nikKey]))) {
                    continue;
                }

                $createdEnr = ClassEnrollment::create([
                    'participant_code' => $p['participant_code'] ?? $this->scoring->generateParticipantCode(),
                    'training_class_id' => $class->id,
                    'user_id' => $uid,
                    'nik' => $p['nik'] ?? null,
                    'participant_name' => $p['name'] ?? $p['participant_name'] ?? 'Peserta BWS',
                    'department' => $p['department'] ?? 'Operations',
                    'branch' => $p['branch'] ?? 'Kantor Pusat',
                    'position' => $p['position'] ?? 'Staff',
                    'attendance_status' => 'REGISTERED',
                    'completion_status' => 'NOT_STARTED',
                    'attendance_percentage' => 0,
                    'invitation_point' => 1,
                    'point_add' => 0,
                ]);
                if ($class->program_id) {
                    $this->relinkDetachedProgramBudget((int) $class->program_id, $createdEnr);
                }

                if ($uid) {
                    $existingUserIds[$uid] = true;
                }
                if ($nikKey) {
                    $existingNiks[$nikKey] = true;
                }
                $addedCount++;
            }

            $class->update(['enrolled_count' => $class->enrollments()->count()]);

            return $addedCount;
        });

        return response()->json([
            'message' => "Berhasil mendaftarkan {$added} peserta ke dalam kelas {$class->class_code}.",
            'enrolled_count' => $class->enrolled_count,
        ]);
    }

    /**
     * Remove enrollment.
     */
    public function removeEnrollment(int $id, int $enrollmentId): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);
        $enrollment = ClassEnrollment::where('training_class_id', $class->id)->findOrFail($enrollmentId);

        $enrollment->attendances()->delete();
        $enrollment->evaluation()->delete();
        $this->detachProgramBudget($enrollment, $class->program_id ? (int) $class->program_id : null);
        $enrollment->delete();

        $class->update(['enrolled_count' => $class->enrollments()->count()]);

        if ($class->program_id && ($program = TrainingProgram::find($class->program_id))) {
            $this->budgetSync->recalculateProgramBudgets($program);
        }

        return response()->json([
            'message' => 'Peserta berhasil dihapus dari batch kelas.',
            'enrolled_count' => $class->enrolled_count,
        ]);
    }

    // ==========================================
    // ATTENDANCE MODULE ENDPOINTS
    // ==========================================

    /**
     * Get attendance matrix for class.
     */
    public function getAttendance(int $id): JsonResponse
    {
        $class = TrainingClass::with([
            'sessions' => function ($q) {
                $q->orderBy('session_number');
            },
            'enrollments' => function ($q) {
                $q->with('attendances')->orderBy('participant_name');
            },
        ])->findOrFail($id);

        $totalSessions = $class->sessions->count();
        $enrollments = $class->enrollments->map(function ($e) use ($totalSessions) {
            $hadirCount = $e->attendances->where('status', 'HADIR')->count();
            $izinCount = $e->attendances->where('status', 'IZIN')->count();
            $sakitCount = $e->attendances->where('status', 'SAKIT')->count();
            $alpaCount = $e->attendances->where('status', 'ALPA')->count();

            $pct = $totalSessions > 0 ? round(($hadirCount / $totalSessions) * 100, 1) : 0;

            return [
                'id' => $e->id,
                'nik' => $e->nik,
                'name' => $e->participant_name ?: ($e->user->name ?? 'Peserta'),
                'department' => $e->department,
                'branch' => $e->branch,
                'position' => $e->position,
                'hadir_count' => $hadirCount,
                'izin_count' => $izinCount,
                'sakit_count' => $sakitCount,
                'alpa_count' => $alpaCount,
                'attendance_percentage' => $pct,
                'is_eligible_for_cert' => $pct >= 80,
                'attendances' => $e->attendances->keyBy('class_session_id'),
            ];
        });

        return response()->json([
            'class_id' => $class->id,
            'class_code' => $class->class_code,
            'batch_name' => $class->batch_name,
            'sessions' => $class->sessions,
            'participants' => $enrollments,
            'total_sessions' => $totalSessions,
            'is_attendance_open' => $class->is_attendance_open,
        ]);
    }

    /**
     * Record / Update attendance per session.
     * Supports auto-transferring an enrolled employee from another batch of the same program
     * when they attend this batch instead.
     */
    public function saveAttendance(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::with('program')->findOrFail($id);

        $validated = $request->validate([
            'session_id' => 'nullable|exists:class_sessions,id',
            'attendances' => 'required|array|min:1',
            'attendances.*.enrollment_id' => 'nullable|integer|exists:class_enrollments,id',
            'attendances.*.nik' => 'nullable|string|max:60',
            'attendances.*.name' => 'nullable|string|max:150',
            'attendances.*.status' => 'required|in:HADIR,IZIN,SAKIT,ALPA',
            'attendances.*.check_in_time' => 'nullable|string',
            'attendances.*.notes' => 'nullable|string',
        ]);

        $session = ! empty($validated['session_id'])
            ? ClassSession::where('training_class_id', $class->id)->findOrFail($validated['session_id'])
            : null;
        $attendanceDate = $session?->session_date ?? $class->start_date ?? now()->toDateString();
        $user = $request->user();

        $savedCount = 0;
        $transferredParticipants = [];

        DB::transaction(function () use ($class, $validated, $session, $attendanceDate, $user, &$savedCount, &$transferredParticipants) {
            foreach ($validated['attendances'] as $att) {
                $enrollment = $this->resolveEnrollmentForAttendance($class, $att);
                if (! $enrollment) {
                    $ident = trim((string) ($att['nik'] ?? $att['name'] ?? $att['enrollment_id'] ?? 'Peserta'));
                    throw ValidationException::withMessages([
                        'attendances' => ["Peserta '{$ident}' tidak ditemukan pada program pelatihan ini."],
                    ]);
                }

                if ((int) $enrollment->training_class_id !== (int) $class->id) {
                    $transferredParticipants[] = $this->transferEnrollmentToClass($enrollment, $class, $session, $user?->id);
                    $enrollment->refresh();
                }

                if (strtoupper((string) ($att['status'] ?? '')) === 'HADIR') {
                    $this->assertNoOtherBatchAttendance($class, $enrollment);
                }

                ClassAttendance::updateOrCreate(
                    [
                        'training_class_id' => $class->id,
                        'class_session_id' => $session?->id,
                        'class_enrollment_id' => $enrollment->id,
                    ],
                    [
                        'user_id' => $enrollment->user_id,
                        'attendance_date' => $attendanceDate,
                        'status' => $att['status'],
                        'check_in_time' => $att['check_in_time'] ?? ($att['status'] === 'HADIR' ? date('H:i').' WIB' : null),
                        'notes' => $att['notes'] ?? null,
                        'recorded_by' => $user->id,
                    ]
                );
                $savedCount++;
            }

            // Recalculate attendance_percentage for all enrollments in this class (including newly transferred)
            $totalSessions = $class->sessions()->count();
            $freshEnrollments = $class->enrollments()->get();
            foreach ($freshEnrollments as $enrollment) {
                $attRecords = ClassAttendance::where('class_enrollment_id', $enrollment->id)
                    ->where('training_class_id', $class->id)
                    ->get(['status']);
                $hadir = $attRecords->where('status', 'HADIR')->count();
                $izin = $attRecords->where('status', 'IZIN')->count();
                $sakit = $attRecords->where('status', 'SAKIT')->count();

                if ($totalSessions > 0) {
                    $pct = round(($hadir / $totalSessions) * 100, 1);
                } else {
                    $pct = $hadir > 0 ? 100.0 : 0.0;
                }

                if ($pct >= 80) {
                    $attStatus = 'PRESENT';
                    $attRemark = 'Present';
                } elseif ($hadir > 0) {
                    $attStatus = 'PRESENT';
                    $attRemark = $totalSessions > 0 ? "Present ({$hadir}/{$totalSessions})" : 'Present';
                } elseif ($sakit > 0) {
                    $attStatus = 'ABSENT';
                    $attRemark = 'Absent - Sick';
                } elseif ($izin > 0) {
                    $attStatus = 'PERMISSION';
                    $attRemark = 'Absent - Busy';
                } else {
                    $attStatus = 'ABSENT';
                    $attRemark = 'Absent';
                }

                $enrollment->update([
                    'attendance_percentage' => $pct,
                    'attendance_status' => $attStatus,
                    'attendance_remark' => $attRemark,
                    'invitation_point' => 1,
                    'point_add' => $pct >= 80 ? 1 : 0,
                ]);
            }
        });

        $label = $session ? "sesi {$session->session_name}" : "kelas {$class->class_code}";

        AuditLog::record('SAVE_CLASS_ATTENDANCE', $class, null, [
            'class_code' => $class->class_code,
            'session_id' => $session?->id,
            'updated_count' => $savedCount,
            'transferred_count' => count($transferredParticipants),
        ]);

        $message = "Presensi {$label} berhasil disimpan ({$savedCount} peserta diperbarui).";
        if (! empty($transferredParticipants)) {
            $names = collect($transferredParticipants)
                ->map(fn ($t) => "{$t['name']} (dari {$t['from_batch']})")
                ->implode(', ');
            $message .= ' '.count($transferredParticipants)." peserta dipindahkan otomatis ke {$class->batch_name}: {$names}.";
        }

        return response()->json([
            'message' => $message,
            'transferred_participants' => $transferredParticipants,
        ]);
    }

    /**
     * Mark all enrolled participants as HADIR for a class or session in 1 click.
     */
    public function quickMarkAllPresent(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);
        $request->validate([
            'session_id' => 'nullable|exists:class_sessions,id',
        ]);

        $session = $request->filled('session_id')
            ? ClassSession::where('training_class_id', $class->id)->findOrFail($request->session_id)
            : null;
        $attendanceDate = $session?->session_date ?? $class->start_date ?? now()->toDateString();
        $user = $request->user();
        $nowTime = date('H:i').' WIB';

        $enrollments = $class->enrollments;
        foreach ($enrollments as $e) {
            ClassAttendance::updateOrCreate(
                [
                    'training_class_id' => $class->id,
                    'class_session_id' => $session?->id,
                    'class_enrollment_id' => $e->id,
                ],
                [
                    'user_id' => $e->user_id,
                    'attendance_date' => $attendanceDate,
                    'status' => 'HADIR',
                    'check_in_time' => $nowTime,
                    'notes' => 'Presensi serentak via sistem',
                    'recorded_by' => $user->id,
                ]
            );
        }

        // Recalculate percentages
        $totalSessions = $class->sessions()->count();
        foreach ($enrollments as $enrollment) {
            if ($totalSessions > 0) {
                $hadir = ClassAttendance::where('class_enrollment_id', $enrollment->id)
                    ->where('status', 'HADIR')
                    ->count();
                $pct = round(($hadir / $totalSessions) * 100, 1);
            } else {
                $pct = 100.0;
            }
            $enrollment->update([
                'attendance_percentage' => $pct,
                'attendance_status' => 'PRESENT',
                'attendance_remark' => 'Present',
                'invitation_point' => 1,
                'point_add' => 1,
            ]);
        }

        $label = $session ? "untuk sesi {$session->session_name}" : "untuk kelas {$class->class_code}";

        return response()->json([
            'message' => "Seluruh {$enrollments->count()} peserta berhasil ditandai HADIR {$label}.",
        ]);
    }

    // ==========================================
    // EVALUATION MODULE ENDPOINTS
    // ==========================================

    /**
     * Get evaluation & learning assessment for class.
     */
    public function getEvaluation(int $id): JsonResponse
    {
        $class = TrainingClass::with([
            'program',
            'facilitator',
            'evaluations',
            'enrollments' => function ($q) {
                $q->with('evaluation')->orderBy('participant_name');
            },
        ])->findOrFail($id);

        $passingGrade = $this->scoring->resolvePassingGrade($class);

        $rawInstructors = is_array($class->instructors) && $class->instructors !== []
            ? $class->instructors
            : array_values(array_filter([$class->trainer_name ?? $class->facilitator?->name]));
        $instructors = [];
        foreach ($rawInstructors as $idx => $inst) {
            $instructors[] = [
                'slot' => 'P'.($idx + 1),
                'name' => is_array($inst) ? (string) ($inst['name'] ?? 'Instructor') : (string) $inst,
            ];
        }

        $participants = $class->enrollments->map(function (ClassEnrollment $e) {
            $pre = $e->pre_test_score !== null ? (float) $e->pre_test_score : null;
            $post = $e->post_test_score !== null ? (float) $e->post_test_score : null;
            $task = $e->task_score !== null ? (float) $e->task_score : null;
            $final = $e->final_score !== null ? (float) $e->final_score : null;

            $delta = null;
            if ($pre !== null && $post !== null && $pre > 0) {
                $delta = round((($post - $pre) / $pre) * 100, 1);
            }

            $eval = $e->evaluation;

            return [
                'id' => $e->id,
                'participant_code' => $e->participant_code,
                'nik' => $e->nik,
                'name' => $e->participant_name ?: ($e->user->name ?? 'Peserta'),
                'department' => $e->department,
                'branch' => $e->branch,
                'position' => $e->position,
                'attendance_percentage' => $e->attendance_percentage !== null ? (float) $e->attendance_percentage : 0.0,
                'attendance_remark' => $e->attendance_remark,
                'invitation_point' => (int) ($e->invitation_point ?? 1),
                'point_add' => (int) ($e->point_add ?? 0),
                'leave_status' => $e->leave_status,
                'leave_notes' => $e->leave_notes,
                'leave_attachment_url' => $e->leave_attachment_url,
                'commitment_signed_at' => $e->commitment_signed_at?->toIso8601String(),
                'pre_test_score' => $pre,
                'post_test_score' => $post,
                'task_score' => $task,
                'final_score' => $final,
                'delta_gain_pct' => $delta,
                'grade' => $e->grade,
                'completion_status' => $e->completion_status,
                'eval_instructor_rating' => $e->eval_instructor_rating !== null ? (float) $e->eval_instructor_rating : $eval?->instructor_avg,
                'eval_material_rating' => $e->eval_material_rating !== null ? (float) $e->eval_material_rating : $eval?->material_avg,
                'eval_facility_rating' => $e->eval_facility_rating !== null ? (float) $e->eval_facility_rating : $eval?->facility_rating,
                'eval_committee_rating' => $e->eval_committee_rating !== null ? (float) $e->eval_committee_rating : $eval?->committee_avg,
                'eval_notes' => $e->eval_notes ?? $eval?->feedback_notes,
                'evaluation_detail' => $eval ? [
                    'evaluation_code' => $eval->evaluation_code,
                    'material_scores' => $eval->material_scores,
                    'instructor_scores' => $eval->instructor_scores,
                    'committee_scores' => $eval->committee_scores,
                    'material_avg' => $eval->material_avg,
                    'instructor_avg' => $eval->instructor_avg,
                    'committee_avg' => $eval->committee_avg,
                    'overall_avg' => $eval->overall_avg,
                    'feedback_notes' => $eval->feedback_notes,
                ] : null,
                'certificate_number' => $e->certificate_number,
                'certificate_issued_at' => $e->certificate_issued_at ? Carbon::parse($e->certificate_issued_at)->format('d M Y') : null,
                'is_eligible_for_cert' => $this->scoring->isEligibleForCertificate($e),
            ];
        });

        // Summary Statistics (no fabricated fallback ratings)
        $totalEnrolled = $class->enrollments->count();
        $scoredCount = $class->enrollments->whereNotNull('post_test_score')->count();
        $avgPre = $class->enrollments->whereNotNull('pre_test_score')->avg('pre_test_score') ?? 0;
        $avgPost = $class->enrollments->whereNotNull('post_test_score')->avg('post_test_score') ?? 0;
        $avgFinal = $class->enrollments->whereNotNull('final_score')->avg('final_score') ?? 0;
        $gainPct = $avgPre > 0 ? round((($avgPost - $avgPre) / $avgPre) * 100, 1) : 0;

        $passedCount = $class->enrollments->where('completion_status', 'PASSED')->count();
        $failedCount = $class->enrollments->where('completion_status', 'FAILED')->count();
        $certifiedCount = $class->enrollments->whereNotNull('certificate_number')->count();

        $avgMatRating = $class->evaluations->whereNotNull('material_avg')->avg('material_avg')
            ?? $class->enrollments->whereNotNull('eval_material_rating')->avg('eval_material_rating');
        $avgInstRating = $class->evaluations->whereNotNull('instructor_avg')->avg('instructor_avg')
            ?? $class->enrollments->whereNotNull('eval_instructor_rating')->avg('eval_instructor_rating');
        $avgCommRating = $class->evaluations->whereNotNull('committee_avg')->avg('committee_avg')
            ?? $class->enrollments->whereNotNull('eval_committee_rating')->avg('eval_committee_rating');
        $avgOverallRating = $class->evaluations->whereNotNull('overall_avg')->avg('overall_avg');

        $classL1Evaluation = $class->evaluations()
            ->whereNull('class_enrollment_id')
            ->latest('id')
            ->first();

        return response()->json([
            'class_id' => $class->id,
            'class_code' => $class->class_code,
            'batch_name' => $class->batch_name,
            'program_title' => $class->program->title,
            'passing_grade' => $passingGrade,
            'instructors' => $instructors,
            'evaluation_catalog' => $this->scoring->evaluationQuestionCatalog(),
            'class_l1_evaluation' => $classL1Evaluation ? [
                'instructor_rating' => $classL1Evaluation->instructor_rating,
                'material_rating' => $classL1Evaluation->material_rating,
                'committee_rating' => $classL1Evaluation->committee_rating,
                'overall_avg' => $classL1Evaluation->overall_avg,
                'feedback_notes' => $classL1Evaluation->feedback_notes,
            ] : null,
            'participants' => $participants,
            'stats' => [
                'total_enrolled' => $totalEnrolled,
                'scored_count' => $scoredCount,
                'avg_pre_test' => round((float) $avgPre, 1),
                'avg_post_test' => round((float) $avgPost, 1),
                'avg_final_score' => round((float) $avgFinal, 1),
                'competency_gain_pct' => $gainPct,
                'passed_count' => $passedCount,
                'failed_count' => $failedCount,
                'pass_rate_pct' => $totalEnrolled > 0 ? round(($passedCount / $totalEnrolled) * 100, 1) : 0,
                'certified_count' => $certifiedCount,
                'avg_material_rating' => $avgMatRating !== null ? round((float) $avgMatRating, 2) : null,
                'avg_instructor_rating' => $avgInstRating !== null ? round((float) $avgInstRating, 2) : null,
                'avg_committee_rating' => $avgCommRating !== null ? round((float) $avgCommRating, 2) : null,
                'avg_overall_rating' => $avgOverallRating !== null ? round((float) $avgOverallRating, 2) : null,
            ],
        ]);
    }

    /**
     * Batch update scores and Kirkpatrick 1-4 evaluations for participants in this class.
     */
    public function saveScores(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::with('program')->findOrFail($id);
        $passingGrade = $this->scoring->resolvePassingGrade($class);

        $request->validate([
            'scores' => 'required|array|min:1',
            'scores.*.enrollment_id' => 'required|exists:class_enrollments,id',
            'scores.*.pre_test_score' => 'nullable|numeric|min:0|max:100',
            'scores.*.post_test_score' => 'nullable|numeric|min:0|max:100',
            'scores.*.task_score' => 'nullable|numeric|min:0|max:100',
            'scores.*.eval_instructor_rating' => 'nullable|numeric|min:1|max:4',
            'scores.*.eval_material_rating' => 'nullable|numeric|min:1|max:4',
            'scores.*.eval_facility_rating' => 'nullable|numeric|min:1|max:4',
            'scores.*.eval_committee_rating' => 'nullable|numeric|min:1|max:4',
            'scores.*.eval_notes' => 'nullable|string',
        ]);

        $updated = 0;
        foreach ($request->scores as $s) {
            $enrollment = ClassEnrollment::where('training_class_id', $class->id)
                ->findOrFail($s['enrollment_id']);

            $pre = array_key_exists('pre_test_score', $s)
                ? ($s['pre_test_score'] === null || $s['pre_test_score'] === '' ? null : (float) $s['pre_test_score'])
                : ($enrollment->pre_test_score !== null ? (float) $enrollment->pre_test_score : null);
            $post = array_key_exists('post_test_score', $s)
                ? ($s['post_test_score'] === null || $s['post_test_score'] === '' ? null : (float) $s['post_test_score'])
                : ($enrollment->post_test_score !== null ? (float) $enrollment->post_test_score : null);
            $task = array_key_exists('task_score', $s)
                ? ($s['task_score'] === null || $s['task_score'] === '' ? null : (float) $s['task_score'])
                : ($enrollment->task_score !== null ? (float) $enrollment->task_score : null);

            $evaluated = $this->scoring->evaluateScores(
                $pre,
                $post,
                $task,
                $passingGrade,
                $enrollment->completion_status ?? 'ONGOING'
            );

            $updateData = [
                'pre_test_score' => $pre,
                'post_test_score' => $post,
                'task_score' => $task,
                'final_score' => $evaluated['final_score'],
                'grade' => $evaluated['grade'],
                'completion_status' => $evaluated['completion_status'],
            ];

            if ($evaluated['elapse_progress_pct'] !== null) {
                $updateData['elapse_progress_pct'] = $evaluated['elapse_progress_pct'];
            }

            foreach (['eval_instructor_rating', 'eval_material_rating', 'eval_facility_rating', 'eval_committee_rating'] as $ratingKey) {
                if (array_key_exists($ratingKey, $s)) {
                    $updateData[$ratingKey] = $s[$ratingKey] === null || $s[$ratingKey] === ''
                        ? null
                        : (float) $s[$ratingKey];
                }
            }

            if (array_key_exists('eval_notes', $s)) {
                $updateData['eval_notes'] = $s['eval_notes'];
            }

            $enrollment->update($updateData);
            if ($evaluated['completion_status'] === 'PASSED') {
                $this->competencySync->syncFromEnrollment($enrollment->fresh(), $request->user()?->id);
            }
            $updated++;
        }

        AuditLog::record('SAVE_CLASS_SCORES', $class, null, [
            'class_code' => $class->class_code,
            'updated_count' => $updated,
        ]);

        return response()->json([
            'message' => "Nilai evaluasi {$updated} peserta berhasil disimpan dan kelulusan diperbarui.",
            'updated_count' => $updated,
        ]);
    }

    /**
     * Save class-level Kirkpatrick L1 evaluation (DB Evaluasi: Materi, Pengajar, Kepanitiaan 1-4).
     */
    public function saveClassL1Evaluation(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::findOrFail($id);

        $validated = $request->validate([
            'instructor_rating' => 'nullable|numeric|min:1|max:4',
            'material_rating' => 'nullable|numeric|min:1|max:4',
            'committee_rating' => 'nullable|numeric|min:1|max:4',
            'material_scores' => 'nullable|array',
            'instructor_scores' => 'nullable|array',
            'committee_scores' => 'nullable|array',
            'feedback_notes' => 'nullable|string|max:2000',
        ]);

        $inst = isset($validated['instructor_rating']) ? (float) $validated['instructor_rating'] : null;
        $mat = isset($validated['material_rating']) ? (float) $validated['material_rating'] : null;
        $comm = isset($validated['committee_rating']) ? (float) $validated['committee_rating'] : null;

        $rated = array_values(array_filter([$inst, $mat, $comm], fn ($v) => $v !== null));
        $overall = count($rated) > 0 ? round(array_sum($rated) / count($rated), 2) : null;

        $evaluation = ClassEvaluation::updateOrCreate(
            [
                'training_class_id' => $class->id,
                'class_enrollment_id' => null,
            ],
            [
                'evaluation_code' => 'EVL-CLS-'.$class->id,
                'user_id' => $request->user()?->id,
                'instructor_rating' => $inst,
                'material_rating' => $mat,
                'committee_rating' => $comm,
                'material_scores' => $validated['material_scores'] ?? null,
                'instructor_scores' => $validated['instructor_scores'] ?? null,
                'committee_scores' => $validated['committee_scores'] ?? null,
                'instructor_avg' => $inst,
                'material_avg' => $mat,
                'committee_avg' => $comm,
                'overall_avg' => $overall,
                'feedback_notes' => $validated['feedback_notes'] ?? null,
            ]
        );

        AuditLog::record('SAVE_CLASS_L1_EVALUATION', $evaluation, null, $evaluation->toArray());

        return response()->json([
            'message' => 'Evaluasi L1 tingkat kelas berhasil disimpan.',
            'class_l1_evaluation' => $evaluation,
        ]);
    }

    /**
     * Import or dry-run preview participants & Pre/Post-Test scores from Excel (LD Part template).
     */
    public function importParticipants(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::with(['program', 'sessions'])->findOrFail($id);

        if ($class->dual_control_status !== 'APPROVED') {
            return response()->json([
                'message' => "Kelas {$class->class_code} berstatus {$class->dual_control_status}. Import peserta hanya diperbolehkan untuk kelas berstatus APPROVED.",
            ], 422);
        }

        $passingGrade = $this->scoring->resolvePassingGrade($class);

        $validated = $request->validate([
            'dry_run' => 'nullable|boolean',
            'rows' => 'required|array|min:1|max:500',
            'rows.*.nik' => 'required|string|max:50',
            'rows.*.name' => 'nullable|string|max:255',
            'rows.*.position' => 'nullable|string|max:150',
            'rows.*.working_unit' => 'nullable|string|max:150',
            'rows.*.attendance_remark' => 'nullable|string|max:60',
            'rows.*.pre_test_score' => 'nullable|numeric|min:0|max:100',
            'rows.*.post_test_score' => 'nullable|numeric|min:0|max:100',
        ]);

        $isDryRun = $request->boolean('dry_run', false);

        $nikList = collect($validated['rows'])
            ->map(fn (array $r): string => trim((string) $r['nik']))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $usersByNik = User::whereIn('nik', $nikList)->get()->keyBy('nik');
        $karyawanByNik = Karyawan::whereIn('nik', $nikList)->get()->keyBy('nik');
        $karyawanIds = $karyawanByNik->pluck('karyawan_id')->filter()->all();
        $usersByKaryawanId = $karyawanIds !== []
            ? User::whereIn('karyawan_id', $karyawanIds)->get()->keyBy('karyawan_id')
            : collect();

        $existingByNik = ClassEnrollment::where('training_class_id', $class->id)
            ->whereIn('nik', $nikList)
            ->get()
            ->keyBy(fn (ClassEnrollment $e): string => strtolower(trim((string) $e->nik)));

        $isBatchProgram = $class->program_id && ($class->program?->execution_type ?? 'BATCH') !== 'OPEN_FOR_ALL';
        $otherBatchByNik = ($isBatchProgram && ! empty($nikList))
            ? ClassEnrollment::with('trainingClass:id,program_id,batch_name,class_code')
                ->whereHas('trainingClass', fn ($q) => $q->where('program_id', $class->program_id)->where('id', '!=', $class->id))
                ->whereIn(DB::raw('LOWER(nik)'), array_map('strtolower', $nikList))
                ->get()
                ->keyBy(fn (ClassEnrollment $e): string => strtolower(trim((string) $e->nik)))
            : collect();

        // Deduplicate NIKs within the same upload batch (keep last occurrence) and enforce remaining quota
        $dedupedRows = [];
        $seenBatchNikIndex = [];
        foreach ($validated['rows'] as $row) {
            $nikKey = strtolower(trim((string) $row['nik']));
            if (array_key_exists($nikKey, $seenBatchNikIndex)) {
                $dedupedRows[$seenBatchNikIndex[$nikKey]] = $row;
            } else {
                $seenBatchNikIndex[$nikKey] = count($dedupedRows);
                $dedupedRows[] = $row;
            }
        }
        $validated['rows'] = array_values($dedupedRows);

        if (! $class->is_unlimited && ! $class->program?->isOpenForAll() && $class->max_quota !== null) {
            $currentEnrolledCount = ClassEnrollment::where('training_class_id', $class->id)->count();
            $newCreatesInBatch = 0;
            foreach ($validated['rows'] as $row) {
                $nikKey = strtolower(trim((string) $row['nik']));
                if (! $existingByNik->has($nikKey)) {
                    $newCreatesInBatch++;
                }
            }
            if (($currentEnrolledCount + $newCreatesInBatch) > (int) $class->max_quota) {
                $remainingQuota = max(0, (int) $class->max_quota - $currentEnrolledCount);

                return response()->json([
                    'message' => "Jumlah peserta baru ({$newCreatesInBatch}) melebihi sisa kuota kelas {$class->class_code} (sisa kuota: {$remainingQuota} dari {$class->max_quota}).",
                ], 422);
            }
        }

        $previewRows = [];
        $created = 0;
        $updated = 0;
        $passed = 0;
        $failed = 0;
        $unmatchedNiks = [];

        $process = function () use (
            $validated,
            $class,
            $passingGrade,
            $isDryRun,
            $usersByNik,
            $karyawanByNik,
            $usersByKaryawanId,
            $existingByNik,
            $otherBatchByNik,
            &$previewRows,
            &$created,
            &$updated,
            &$passed,
            &$failed,
            &$unmatchedNiks,
            $request
        ): void {
            $nextCodeSeed = null;
            $yy = date('y');
            $prefix = "P{$yy}_";
            $latestCode = ClassEnrollment::where('participant_code', 'like', $prefix.'%')
                ->orderByDesc('participant_code')
                ->value('participant_code');
            if (is_string($latestCode) && preg_match('/^P\d+_(\d+)$/', $latestCode, $matches) === 1) {
                $nextCodeSeed = ((int) $matches[1]) + 1;
            } else {
                $nextCodeSeed = ClassEnrollment::count() + 1;
            }

            foreach ($validated['rows'] as $row) {
                $nik = trim((string) $row['nik']);
                $user = $usersByNik->get($nik);
                $karyawan = $karyawanByNik->get($nik);
                if (! $user && $karyawan) {
                    $user = $usersByKaryawanId->get($karyawan->karyawan_id);
                }

                if (! $user && ! $karyawan) {
                    $unmatchedNiks[] = $nik;
                }

                /** @var ClassEnrollment|null $existing */
                $existing = $existingByNik->get(strtolower($nik));
                /** @var ClassEnrollment|null $otherBatchEnr */
                $otherBatchEnr = ! $existing ? $otherBatchByNik->get(strtolower($nik)) : null;

                if ($otherBatchEnr) {
                    $this->assertCanAutoTransferOnImport($otherBatchEnr);
                }

                $att = $this->scoring->mapAttendanceRemark($row['attendance_remark'] ?? 'Present');
                $pre = array_key_exists('pre_test_score', $row) && $row['pre_test_score'] !== null && $row['pre_test_score'] !== ''
                    ? (float) $row['pre_test_score']
                    : null;
                $post = array_key_exists('post_test_score', $row) && $row['post_test_score'] !== null && $row['post_test_score'] !== ''
                    ? (float) $row['post_test_score']
                    : null;

                $baseEnr = $existing ?: $otherBatchEnr;
                $existingTask = $baseEnr?->task_score !== null ? (float) $baseEnr->task_score : null;
                $evaluated = $this->scoring->evaluateScores(
                    $pre,
                    $post,
                    $existingTask,
                    $passingGrade,
                    $baseEnr?->completion_status ?? 'ONGOING'
                );

                $action = $existing ? 'UPDATE' : ($otherBatchEnr ? 'TRANSFER' : 'CREATE');
                if ($action === 'CREATE') {
                    $created++;
                } else {
                    $updated++;
                }

                if ($evaluated['completion_status'] === 'PASSED') {
                    $passed++;
                } elseif ($evaluated['completion_status'] === 'FAILED') {
                    $failed++;
                }

                $resolvedName = trim((string) ($row['name'] ?? ''))
                    ?: ($karyawan?->nama ?? $user?->name ?? $baseEnr?->participant_name ?? $nik);
                $resolvedPos = trim((string) ($row['position'] ?? ''))
                    ?: ($karyawan?->jabatan ?? $baseEnr?->position ?? 'Staff');
                $resolvedUnit = trim((string) ($row['working_unit'] ?? ''))
                    ?: ($karyawan?->departemen ?? $user?->department ?? $baseEnr?->department ?? 'Operations');

                $participantCode = $baseEnr?->participant_code
                    ?: $prefix.str_pad((string) ($nextCodeSeed++), 6, '0', STR_PAD_LEFT);

                $previewRows[] = [
                    'nik' => $nik,
                    'participant_code' => $participantCode,
                    'name' => $resolvedName,
                    'position' => $resolvedPos,
                    'working_unit' => $resolvedUnit,
                    'matched_system_user' => $user !== null || $karyawan !== null,
                    'action' => $action,
                    'attendance_remark' => $att['remark'],
                    'invitation_point' => $att['invitation_point'],
                    'point_add' => $att['point_add'],
                    'pre_test_score' => $pre,
                    'post_test_score' => $post,
                    'final_score' => $evaluated['final_score'],
                    'grade' => $evaluated['grade'],
                    'completion_status' => $evaluated['completion_status'],
                ];

                if (! $isDryRun) {
                    if ($otherBatchEnr) {
                        $this->transferEnrollmentToClass($otherBatchEnr, $class, null, $request->user()?->id);
                        $otherBatchEnr->refresh();
                    }

                    $targetEnr = $existing ?: $otherBatchEnr;
                    $payload = [
                        'participant_code' => $participantCode,
                        'training_class_id' => $class->id,
                        'user_id' => $user?->id ?? $targetEnr?->user_id,
                        'nik' => $nik,
                        'participant_name' => $resolvedName,
                        'position' => $resolvedPos,
                        'department' => $resolvedUnit,
                        'branch' => $karyawan?->kantor_cabang ?? $user?->branch ?? $targetEnr?->branch ?? 'Kantor Pusat',
                        'attendance_remark' => $att['remark'],
                        'attendance_status' => $att['enrollment_status'],
                        'invitation_point' => $att['invitation_point'],
                        'point_add' => $att['point_add'],
                        'attendance_percentage' => $att['attendance_percentage'],
                        'pre_test_score' => $pre,
                        'post_test_score' => $post,
                        'final_score' => $evaluated['final_score'],
                        'grade' => $evaluated['grade'],
                        'completion_status' => $evaluated['completion_status'],
                        'elapse_progress_pct' => $evaluated['elapse_progress_pct'] ?? ($targetEnr?->elapse_progress_pct ?? 0),
                        'imported_at' => now(),
                    ];

                    if ($targetEnr) {
                        $targetEnr->update($payload);
                        $savedEnrollment = $targetEnr;
                    } else {
                        $savedEnrollment = ClassEnrollment::create($payload);
                        $existingByNik->put(strtolower($nik), $savedEnrollment);
                        if ($class->program_id) {
                            $this->relinkDetachedProgramBudget((int) $class->program_id, $savedEnrollment);
                        }
                    }

                    if ($evaluated['completion_status'] === 'PASSED') {
                        $this->competencySync->syncFromEnrollment($savedEnrollment, $request->user()?->id);
                    }

                    // Sync attendance sessions when no manual attendance records exist yet in target class
                    $hasTargetAttendance = ClassAttendance::where('class_enrollment_id', $savedEnrollment->id)
                        ->where('training_class_id', $class->id)
                        ->exists();
                    if ($class->sessions->isNotEmpty() && ! $hasTargetAttendance) {
                        foreach ($class->sessions as $session) {
                            ClassAttendance::create([
                                'training_class_id' => $class->id,
                                'class_session_id' => $session->id,
                                'class_enrollment_id' => $savedEnrollment->id,
                                'user_id' => $savedEnrollment->user_id,
                                'attendance_date' => $session->session_date,
                                'status' => $att['attendance_status'],
                                'check_in_time' => $att['attendance_status'] === 'HADIR' ? '08:30 WIB' : null,
                                'notes' => 'Excel LD Part Import: '.$att['remark'],
                                'recorded_by' => $request->user()?->id,
                            ]);
                        }
                    }
                }
            }

            if (! $isDryRun) {
                $class->update(['enrolled_count' => $class->enrollments()->count()]);

                AuditLog::record('IMPORT_CLASS_PARTICIPANTS_EXCEL', $class, null, [
                    'class_code' => $class->class_code,
                    'total_rows' => count($validated['rows']),
                    'created' => $created,
                    'updated' => $updated,
                    'passed' => $passed,
                    'failed' => $failed,
                ]);
            }
        };

        if ($isDryRun) {
            $process();
        } else {
            DB::transaction($process);
        }

        return response()->json([
            'message' => $isDryRun
                ? 'Pratinjau impor Excel peserta berhasil divalidasi.'
                : "Impor Excel selesai: {$created} peserta baru ditambahkan, {$updated} peserta diperbarui.",
            'dry_run' => $isDryRun,
            'passing_grade' => $passingGrade,
            'summary' => [
                'total_rows' => count($previewRows),
                'created' => $created,
                'updated' => $updated,
                'passed' => $passed,
                'failed' => $failed,
                'unmatched_niks' => array_values(array_unique($unmatchedNiks)),
            ],
            'preview_rows' => $previewRows,
        ]);
    }

    /**
     * Issue E-Certificates for eligible participants (PASSED + attendance >= 80%).
     */
    public function generateCertificates(Request $request, int $id): JsonResponse
    {
        $class = TrainingClass::with('program')->findOrFail($id);

        /** @var Collection<int, ClassEnrollment> $enrollments */
        $enrollments = ClassEnrollment::with('trainingClass.program')
            ->where('training_class_id', $class->id)
            ->whereNull('certificate_number')
            ->get();

        $issued = 0;
        foreach ($enrollments as $e) {
            if ($this->scoring->isEligibleForCertificate($e) && $this->scoring->issueCertificateIfEligible($e) !== null) {
                $issued++;
            }
        }

        AuditLog::record('GENERATE_CLASS_CERTIFICATES', $class, null, [
            'class_code' => $class->class_code,
            'issued_count' => $issued,
        ]);

        return response()->json([
            'message' => "Berhasil menerbitkan {$issued} E-Sertifikat resmi Bank Woori Saudara bagi peserta yang lulus.",
            'issued_count' => $issued,
        ]);
    }

    /**
     * Enterprise Evaluations Overview for activeTab === 'eval'.
     */
    public function evaluationsOverview(Request $request): JsonResponse
    {
        $query = ClassEnrollment::with(['trainingClass.program', 'user', 'evaluation']);

        if ($request->filled('program_id')) {
            $query->whereHas('trainingClass', function ($q) use ($request) {
                $q->where('program_id', $request->program_id);
            });
        }

        if ($request->filled('class_id')) {
            $query->where('training_class_id', $request->class_id);
        }

        if ($request->filled('completion_status')) {
            $query->where('completion_status', $request->completion_status);
        }

        /** @var Collection<int, ClassEnrollment> $enrollments */
        $enrollments = $query->orderByDesc('id')->get();

        // Calculate real statistics over filtered set (no fabricated defaults)
        $avgPre = $enrollments->whereNotNull('pre_test_score')->avg('pre_test_score') ?? 0;
        $avgPost = $enrollments->whereNotNull('post_test_score')->avg('post_test_score') ?? 0;
        $gainPct = $avgPre > 0 ? round((($avgPost - $avgPre) / $avgPre) * 100, 1) : 0;

        $totalEnrollments = $enrollments->count();
        $passedCount = $enrollments->where('completion_status', 'PASSED')->count();
        $passRate = $totalEnrollments > 0 ? round(($passedCount / $totalEnrollments) * 100, 1) : 0;

        // Class-level Kirkpatrick L1 evaluations (DB Evaluasi: per Class ID)
        $evalQuery = ClassEvaluation::with('trainingClass.program');
        if ($request->filled('class_id')) {
            $evalQuery->where('training_class_id', $request->class_id);
        } elseif ($request->filled('program_id')) {
            $evalQuery->whereHas('trainingClass', function ($q) use ($request) {
                $q->where('program_id', $request->program_id);
            });
        }
        /** @var Collection<int, ClassEvaluation> $classEvaluations */
        $classEvaluations = $evalQuery->get();

        $avgMaterialRating = $classEvaluations
            ->map(fn ($ev) => $ev->material_avg ?? $ev->material_rating)
            ->filter(fn ($v) => $v !== null)
            ->avg()
            ?? $enrollments->map(fn ($e) => $e->eval_material_rating)->filter(fn ($v) => $v !== null)->avg();
        $avgInstructorRating = $classEvaluations
            ->map(fn ($ev) => $ev->instructor_avg ?? $ev->instructor_rating)
            ->filter(fn ($v) => $v !== null)
            ->avg()
            ?? $enrollments->map(fn ($e) => $e->eval_instructor_rating)->filter(fn ($v) => $v !== null)->avg();
        $avgCommitteeRating = $classEvaluations
            ->map(fn ($ev) => $ev->committee_avg ?? $ev->committee_rating)
            ->filter(fn ($v) => $v !== null)
            ->avg()
            ?? $enrollments->map(fn ($e) => $e->eval_committee_rating)->filter(fn ($v) => $v !== null)->avg();
        $avgOverallRating = $classEvaluations
            ->map(fn ($ev) => $ev->overall_avg)
            ->filter(fn ($v) => $v !== null)
            ->avg();

        $classL1Summaries = $classEvaluations
            ->groupBy('training_class_id')
            ->map(function ($items, $classId) {
                $first = $items->first();
                $mat = $items->map(fn ($i) => $i->material_avg ?? $i->material_rating)->filter(fn ($v) => $v !== null)->avg();
                $inst = $items->map(fn ($i) => $i->instructor_avg ?? $i->instructor_rating)->filter(fn ($v) => $v !== null)->avg();
                $comm = $items->map(fn ($i) => $i->committee_avg ?? $i->committee_rating)->filter(fn ($v) => $v !== null)->avg();
                $ov = $items->map(fn ($i) => $i->overall_avg)->filter(fn ($v) => $v !== null)->avg();

                return [
                    'class_id' => (int) $classId,
                    'class_code' => $first?->trainingClass?->class_code ?? 'CLS',
                    'batch_name' => $first?->trainingClass?->batch_name ?? 'Batch',
                    'program_title' => $first?->trainingClass?->program?->title ?? 'Program Diklat',
                    'response_count' => $items->count(),
                    'material_rating' => $mat !== null ? round((float) $mat, 2) : null,
                    'instructor_rating' => $inst !== null ? round((float) $inst, 2) : null,
                    'committee_rating' => $comm !== null ? round((float) $comm, 2) : null,
                    'overall_rating' => $ov !== null ? round((float) $ov, 2) : null,
                ];
            })
            ->values();

        // Distinct programs and classes for dropdown filters
        $programs = TrainingProgram::select('id', 'program_code', 'title')->orderBy('title')->get();
        $classes = TrainingClass::select('id', 'program_id', 'class_code', 'batch_name')->orderByDesc('id')->get();

        $rows = $enrollments->map(function ($e) {
            $pre = $e->pre_test_score !== null ? (float) $e->pre_test_score : null;
            $post = $e->post_test_score !== null ? (float) $e->post_test_score : null;
            $delta = ($pre !== null && $post !== null && $pre > 0) ? round((($post - $pre) / $pre) * 100, 1) : null;
            $eval = $e->evaluation;

            return [
                'id' => $e->id,
                'participant_code' => $e->participant_code,
                'class_id' => $e->training_class_id,
                'class_code' => $e->trainingClass->class_code ?? 'CLS',
                'batch_name' => $e->trainingClass->batch_name ?? 'Batch',
                'program_title' => $e->trainingClass->program->title ?? 'Program Diklat',
                'nik' => $e->nik ?: ($e->user->nik ?? '-'),
                'name' => $e->participant_name ?: ($e->user->name ?? 'Peserta'),
                'department' => $e->department ?: ($e->user->department ?? '-'),
                'pre_score' => $pre,
                'post_score' => $post,
                'delta_pct' => $delta,
                'attendance_pct' => (float) ($e->attendance_percentage ?? 0),
                'invitation_point' => (int) ($e->invitation_point ?? 1),
                'point_add' => (int) ($e->point_add ?? 0),
                'final_score' => $e->final_score !== null ? (float) $e->final_score : null,
                'grade' => $e->grade,
                'status' => $e->completion_status ?: 'ONGOING',
                'material_rating' => $e->eval_material_rating !== null ? (float) $e->eval_material_rating : $eval?->material_avg,
                'instructor_rating' => $e->eval_instructor_rating !== null ? (float) $e->eval_instructor_rating : $eval?->instructor_avg,
                'committee_rating' => $e->eval_committee_rating !== null ? (float) $e->eval_committee_rating : $eval?->committee_avg,
                'overall_rating' => $eval?->overall_avg,
                'evaluation_detail' => $eval ? [
                    'evaluation_code' => $eval->evaluation_code,
                    'material_scores' => $eval->material_scores,
                    'instructor_scores' => $eval->instructor_scores,
                    'committee_scores' => $eval->committee_scores,
                    'material_avg' => $eval->material_avg,
                    'instructor_avg' => $eval->instructor_avg,
                    'committee_avg' => $eval->committee_avg,
                    'overall_avg' => $eval->overall_avg,
                    'feedback_notes' => $eval->feedback_notes,
                ] : null,
                'eval_notes' => $e->eval_notes ?? $eval?->feedback_notes,
                'certificate_number' => $e->certificate_number,
                'certificate_issued_at' => $e->certificate_issued_at,
            ];
        });

        return response()->json([
            'stats' => [
                'avg_pre_test' => round((float) $avgPre, 1),
                'avg_post_test' => round((float) $avgPost, 1),
                'competency_gain_pct' => $gainPct,
                'pass_rate_pct' => $passRate,
                'avg_material_rating' => $avgMaterialRating !== null ? round((float) $avgMaterialRating, 2) : null,
                'avg_instructor_rating' => $avgInstructorRating !== null ? round((float) $avgInstructorRating, 2) : null,
                'avg_committee_rating' => $avgCommitteeRating !== null ? round((float) $avgCommitteeRating, 2) : null,
                'avg_overall_rating' => $avgOverallRating !== null ? round((float) $avgOverallRating, 2) : null,
                'total_evaluated' => $totalEnrollments,
            ],
            'programs' => $programs,
            'classes' => $classes,
            'class_l1_summaries' => $classL1Summaries,
            'evaluation_records' => $rows,
        ]);
    }

    /**
     * Hard validation: Class start_date and end_date must fall within parent Program's Date Period.
     */
    private function validateClassDatesWithinProgram(TrainingProgram $program, string $startDate, string $endDate): void
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => ['Tanggal selesai kelas tidak boleh lebih awal dari tanggal mulai kelas.'],
            ]);
        }

        $progStart = $program->start_date ? Carbon::parse($program->start_date)->startOfDay() : null;
        $progEnd = $program->end_date ? Carbon::parse($program->end_date)->startOfDay() : null;

        if (! $progStart && ! $progEnd) {
            return;
        }

        $periodLabel = trim(
            ($progStart ? $progStart->format('d/m/Y') : '...')
            .' - '.
            ($progEnd ? $progEnd->format('d/m/Y') : '...')
        );

        if ($progStart && $start->lt($progStart)) {
            throw ValidationException::withMessages([
                'start_date' => ["Tanggal mulai kelas harus masuk ke dalam Date Period program ({$periodLabel})."],
            ]);
        }

        if ($progEnd && $end->gt($progEnd)) {
            throw ValidationException::withMessages([
                'end_date' => ["Tanggal selesai kelas harus masuk ke dalam Date Period program ({$periodLabel})."],
            ]);
        }
    }

    /**
     * Prevent the same employee from being enrolled in multiple class batches of the same program.
     *
     * @param  array<int, array<string, mixed>>  $participants
     */
    private function assertNoDuplicateProgramEnrollments(int $programId, array $participants, ?int $excludeClassId = null): void
    {
        if (empty($participants)) {
            return;
        }

        if (TrainingProgram::where('id', $programId)->value('execution_type') === 'OPEN_FOR_ALL') {
            return;
        }

        $incomingNiks = collect($participants)
            ->pluck('nik')
            ->filter()
            ->map(fn ($n) => strtolower(trim((string) $n)))
            ->unique()
            ->values()
            ->all();

        $incomingUserIds = collect($participants)
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($incomingNiks) && empty($incomingUserIds)) {
            return;
        }

        $existingOther = ClassEnrollment::with('trainingClass:id,program_id,batch_name,class_code')
            ->whereHas('trainingClass', function ($q) use ($programId, $excludeClassId) {
                $q->where('program_id', $programId);
                if ($excludeClassId !== null) {
                    $q->where('id', '!=', $excludeClassId);
                }
            })
            ->where(function ($q) use ($incomingNiks, $incomingUserIds) {
                $applied = false;
                if (! empty($incomingNiks)) {
                    $q->whereIn(DB::raw('LOWER(nik)'), $incomingNiks);
                    $applied = true;
                }
                if (! empty($incomingUserIds)) {
                    if ($applied) {
                        $q->orWhereIn('user_id', $incomingUserIds);
                    } else {
                        $q->whereIn('user_id', $incomingUserIds);
                    }
                }
            })
            ->first();

        if ($existingOther) {
            $empName = $existingOther->participant_name ?: ($existingOther->nik ?: 'Karyawan');
            $empNik = $existingOther->nik ? " ({$existingOther->nik})" : '';
            $batchLabel = $existingOther->trainingClass?->batch_name ?: ($existingOther->trainingClass?->class_code ?: 'kelas lain');

            throw ValidationException::withMessages([
                'enrolled_participants' => [
                    "Karyawan {$empName}{$empNik} sudah terdaftar di {$batchLabel} pada program yang sama.",
                ],
            ]);
        }
    }

    /**
     * Resolve an enrollment record for attendance within the target class or another batch of the same program.
     *
     * @param  array<string, mixed>  $att
     */
    private function resolveEnrollmentForAttendance(TrainingClass $targetClass, array $att): ?ClassEnrollment
    {
        if (! empty($att['enrollment_id'])) {
            $byId = ClassEnrollment::with('trainingClass')->find((int) $att['enrollment_id']);
            if ($byId) {
                if ((int) $byId->training_class_id === (int) $targetClass->id) {
                    return $byId;
                }
                if ($targetClass->program_id && (int) $byId->trainingClass?->program_id === (int) $targetClass->program_id) {
                    return $byId;
                }
                throw ValidationException::withMessages([
                    'attendances' => ['Peserta berasal dari program berbeda sehingga tidak dapat dipindahkan otomatis ke batch ini.'],
                ]);
            }
        }

        $nik = ! empty($att['nik']) ? strtolower(trim((string) $att['nik'])) : '';
        $name = ! empty($att['name']) ? strtolower(trim((string) $att['name'])) : '';
        if ($nik === '' && $name === '') {
            return null;
        }

        // 1. Check current class first
        $inCurrent = ClassEnrollment::with('trainingClass')
            ->where('training_class_id', $targetClass->id)
            ->where(function ($q) use ($nik, $name) {
                if ($nik !== '') {
                    $q->where(DB::raw('LOWER(nik)'), $nik);
                }
                if ($name !== '') {
                    $nik !== '' ? $q->orWhere(DB::raw('LOWER(participant_name)'), $name) : $q->where(DB::raw('LOWER(participant_name)'), $name);
                }
            })
            ->first();

        if ($inCurrent) {
            return $inCurrent;
        }

        // 2. Check other batches in the same program for auto-transfer
        if (! $targetClass->program_id) {
            return null;
        }

        return ClassEnrollment::with('trainingClass')
            ->whereHas('trainingClass', fn ($q) => $q->where('program_id', $targetClass->program_id)->where('id', '!=', $targetClass->id))
            ->where(function ($q) use ($nik, $name) {
                if ($nik !== '') {
                    $q->where(DB::raw('LOWER(nik)'), $nik);
                }
                if ($name !== '') {
                    $nik !== '' ? $q->orWhere(DB::raw('LOWER(participant_name)'), $name) : $q->where(DB::raw('LOWER(participant_name)'), $name);
                }
            })
            ->first();
    }

    /**
     * Move an enrollment cleanly from its previous batch to the target batch within the same program.
     * Rejects transfer if the employee already has scores/certificates or recorded attendance
     * in the same or a subsequent material session on the source batch.
     *
     * @return array<string, mixed>
     */
    private function transferEnrollmentToClass(
        ClassEnrollment $enrollment,
        TrainingClass $targetClass,
        ?ClassSession $targetSession = null,
        ?int $actorUserId = null
    ): array {
        $sourceClass = $enrollment->trainingClass;
        if (! $sourceClass || (int) $sourceClass->program_id !== (int) $targetClass->program_id) {
            throw ValidationException::withMessages([
                'attendances' => ['Tidak dapat memindahkan peserta antar program yang berbeda.'],
            ]);
        }

        $empName = $enrollment->participant_name ?: ($enrollment->nik ?: 'Peserta');
        $sourceBatchLabel = $sourceClass->batch_name ?: $sourceClass->class_code;

        // 1. Block if employee already has exam scores, evaluation, or certificate in source batch
        if (
            $enrollment->pre_test_score !== null
            || $enrollment->post_test_score !== null
            || $enrollment->final_score !== null
            || ! empty($enrollment->certificate_number)
            || $enrollment->evaluation()->exists()
        ) {
            throw ValidationException::withMessages([
                'attendances' => [
                    "Peserta {$empName} sudah memiliki nilai ujian, evaluasi, atau sertifikat di {$sourceBatchLabel} sehingga tidak dapat dipindahkan otomatis ke batch ini.",
                ],
            ]);
        }

        // 2. Check existing HADIR attendance records in source batch against target material session
        $sourceAttendances = ClassAttendance::with('session')
            ->where('class_enrollment_id', $enrollment->id)
            ->where('training_class_id', $sourceClass->id)
            ->get();

        $targetSessionNumber = (int) ($targetSession?->session_number ?? 1);
        $targetDay = (int) ($targetSession?->day ?? 1);

        foreach ($sourceAttendances as $srcAtt) {
            if ($srcAtt->status !== 'HADIR') {
                continue;
            }
            $srcSessionNum = (int) ($srcAtt->session?->session_number ?? 1);
            $srcDay = (int) ($srcAtt->session?->day ?? 1);
            $isConflict = ! $targetSession || $srcSessionNum >= $targetSessionNumber || $srcDay > $targetDay;
            if ($isConflict) {
                $topic = $srcAtt->session?->topic ?: ($srcAtt->session?->session_name ?? "Sesi {$srcSessionNum}");
                throw ValidationException::withMessages([
                    'attendances' => [
                        "Peserta {$empName} sudah tercatat presensinya di {$sourceBatchLabel} pada sesi materi yang sama atau setelahnya (Sesi {$srcSessionNum} — {$topic}: {$srcAtt->status}), sehingga tidak dapat dipindahkan otomatis ke batch ini.",
                    ],
                ]);
            }
        }

        // 3. Remap earlier HADIR sessions (if any) when transferring during session attendance, otherwise clear non-HADIR placeholders
        $targetSessions = $targetClass->sessions()->get();
        foreach ($sourceAttendances as $srcAtt) {
            if (! $targetSession || $srcAtt->status !== 'HADIR') {
                $srcAtt->delete();

                continue;
            }
            $srcMatId = $srcAtt->session?->training_material_id;
            $srcSessionNum = (int) ($srcAtt->session?->session_number ?? 0);
            $mappedTargetSession = $srcMatId
                ? $targetSessions->firstWhere('training_material_id', $srcMatId)
                : null;
            if (! $mappedTargetSession && $srcSessionNum > 0) {
                $mappedTargetSession = $targetSessions->firstWhere('session_number', $srcSessionNum);
            }

            if ($mappedTargetSession) {
                $srcAtt->update([
                    'training_class_id' => $targetClass->id,
                    'class_session_id' => $mappedTargetSession->id,
                ]);
            } else {
                $srcAtt->delete();
            }
        }

        // 4. Move enrollment & linked per-employee budget records to target batch
        $enrollment->update([
            'training_class_id' => $targetClass->id,
            'attendance_percentage' => 0,
        ]);

        ProgramEmployeeBudget::where('class_enrollment_id', $enrollment->id)
            ->update(['training_class_id' => $targetClass->id]);

        $sourceClass->update(['enrolled_count' => $sourceClass->enrollments()->count()]);
        $targetClass->update(['enrolled_count' => $targetClass->enrollments()->count()]);

        AuditLog::record('AUTO_TRANSFER_BATCH_ON_ATTENDANCE', $targetClass, [
            'from_class_id' => $sourceClass->id,
            'from_class_code' => $sourceClass->class_code,
        ], [
            'to_class_id' => $targetClass->id,
            'to_class_code' => $targetClass->class_code,
            'enrollment_id' => $enrollment->id,
            'nik' => $enrollment->nik,
            'participant_name' => $enrollment->participant_name,
            'actor_user_id' => $actorUserId,
        ]);

        return [
            'enrollment_id' => $enrollment->id,
            'nik' => $enrollment->nik,
            'name' => $empName,
            'from_class_id' => $sourceClass->id,
            'from_batch' => $sourceBatchLabel,
            'to_class_id' => $targetClass->id,
            'to_batch' => $targetClass->batch_name ?: $targetClass->class_code,
        ];
    }

    /**
     * Detach program-level employee budgets when an enrollment is removed from a class
     * so allocated program budgets survive batch transfers.
     */
    private function detachProgramBudget(ClassEnrollment $enrollment, ?int $programId = null): void
    {
        $resolvedProgramId = $programId ?: (int) (TrainingClass::where('id', $enrollment->training_class_id)->value('program_id') ?? 0);
        $nik = trim((string) ($enrollment->nik ?? ''));

        if ($resolvedProgramId > 0 && $nik !== '') {
            ProgramEmployeeBudget::where('class_enrollment_id', $enrollment->id)
                ->update([
                    'training_program_id' => $resolvedProgramId,
                    'class_enrollment_id' => null,
                    'training_class_id' => null,
                    'payee_key' => 'nik:'.strtolower($nik),
                ]);

            return;
        }

        ProgramEmployeeBudget::where('class_enrollment_id', $enrollment->id)->delete();
    }

    /**
     * Re-link detached program-level employee budgets to a newly created batch enrollment by NIK.
     */
    private function relinkDetachedProgramBudget(int $programId, ClassEnrollment $enrollment): void
    {
        $nik = strtolower(trim((string) ($enrollment->nik ?? '')));
        if ($nik === '') {
            return;
        }

        ProgramEmployeeBudget::where('training_program_id', $programId)
            ->whereNull('class_enrollment_id')
            ->whereRaw('LOWER(nik) = ?', [$nik])
            ->update([
                'class_enrollment_id' => $enrollment->id,
                'training_class_id' => $enrollment->training_class_id,
                'payee_key' => 'enroll:'.$enrollment->id,
            ]);
    }

    /**
     * Validate whether an enrollment from another batch can be auto-transferred on Excel attendance import.
     * Blocks only if the employee already attended (HADIR), has scores/evaluations, or holds a certificate in the source batch.
     */
    private function assertCanAutoTransferOnImport(ClassEnrollment $sourceEnrollment): void
    {
        $sourceBatchLabel = $sourceEnrollment->trainingClass?->batch_name ?: ($sourceEnrollment->trainingClass?->class_code ?: 'batch sebelumnya');
        $empName = $sourceEnrollment->participant_name ?: ($sourceEnrollment->nik ?: 'Peserta');

        if (
            $sourceEnrollment->pre_test_score !== null
            || $sourceEnrollment->post_test_score !== null
            || $sourceEnrollment->final_score !== null
            || ! empty($sourceEnrollment->certificate_number)
            || $sourceEnrollment->evaluation()->exists()
        ) {
            throw ValidationException::withMessages([
                'rows' => [
                    "Peserta {$empName} sudah memiliki nilai ujian, evaluasi, atau sertifikat di {$sourceBatchLabel} sehingga tidak dapat dipindahkan ke batch ini.",
                ],
            ]);
        }

        $hasHadirInSource = ClassAttendance::where('class_enrollment_id', $sourceEnrollment->id)
            ->where('status', 'HADIR')
            ->exists();

        if ($hasHadirInSource) {
            throw ValidationException::withMessages([
                'rows' => [
                    "Peserta {$empName} sudah tercatat HADIR di {$sourceBatchLabel}. Pada program tipe Batch, setiap peserta hanya boleh hadir di 1 batch.",
                ],
            ]);
        }
    }

    /**
     * Ensure an employee in a BATCH program cannot be marked HADIR in more than one batch.
     */
    private function assertNoOtherBatchAttendance(TrainingClass $targetClass, ClassEnrollment $enrollment): void
    {
        if (! $targetClass->program_id) {
            return;
        }

        $execType = $targetClass->program?->execution_type ?? TrainingProgram::where('id', $targetClass->program_id)->value('execution_type');
        if ($execType === 'OPEN_FOR_ALL') {
            return;
        }

        $nik = strtolower(trim((string) ($enrollment->nik ?? '')));
        $userId = $enrollment->user_id ? (int) $enrollment->user_id : null;
        if ($nik === '' && ! $userId) {
            return;
        }

        $conflict = ClassAttendance::with(['trainingClass:id,batch_name,class_code'])
            ->where('status', 'HADIR')
            ->where('training_class_id', '!=', $targetClass->id)
            ->whereHas('trainingClass', fn ($q) => $q->where('program_id', $targetClass->program_id))
            ->where(function ($q) use ($nik, $userId) {
                if ($userId) {
                    $q->where('user_id', $userId);
                }
                if ($nik !== '') {
                    $method = $userId ? 'orWhereHas' : 'whereHas';
                    $q->{$method}('enrollment', fn ($eq) => $eq->whereRaw('LOWER(nik) = ?', [$nik]));
                }
            })
            ->first();

        if ($conflict) {
            $empName = $enrollment->participant_name ?: ($enrollment->nik ?: 'Karyawan');
            $batchLabel = $conflict->trainingClass?->batch_name ?: ($conflict->trainingClass?->class_code ?: 'batch lain');
            throw ValidationException::withMessages([
                'attendances' => [
                    "Karyawan {$empName} sudah tercatat HADIR di {$batchLabel}. Pada program tipe Batch, setiap peserta hanya boleh hadir di 1 batch.",
                ],
            ]);
        }
    }
}
