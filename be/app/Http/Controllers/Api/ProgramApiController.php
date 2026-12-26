<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApprovalHistory;
use App\Models\ApprovalModule;
use App\Models\AuditLog;
use App\Models\BiCategory;
use App\Models\Category;
use App\Models\ClassAttendance;
use App\Models\ClassEnrollment;
use App\Models\ClassEvaluation;
use App\Models\ClassSession;
use App\Models\Competency;
use App\Models\EmployeeCompetency;
use App\Models\Facilitator;
use App\Models\Karyawan;
use App\Models\ProgramBudgetItem;
use App\Models\ProgramEmployeeBudget;
use App\Models\ProgramParticipant;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingLocation;
use App\Models\TrainingMaterial;
use App\Models\TrainingProgram;
use App\Services\ParticipantScoringService;
use App\Services\ProgramBudgetSyncService;
use App\Services\ProgramExcelImportService;
use App\Services\ProgramMaterialSyncService;
use App\Support\PrivateStorage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProgramApiController extends Controller
{
    public function __construct(
        private readonly ProgramBudgetSyncService $budgetSync,
        private readonly ProgramMaterialSyncService $materialSync,
        private readonly ProgramExcelImportService $excelImport,
    ) {}

    /**
     * GET /api/programs/next-code
     * Menghasilkan nomor urut Program ID berikutnya per tahun (format: D{YY}_{NNN})
     */
    public function nextCode(Request $request): JsonResponse
    {
        $year = (int) ($request->input('year') ?: date('Y'));
        $code = $this->generateNextProgramCode($year);

        return response()->json([
            'program_code' => $code,
            'year' => $year,
        ]);
    }

    /**
     * GET /api/programs/form-options
     * Mengembalikan seluruh master data pendukung form Program dalam 1 request ringan.
     */
    public function formOptions(): JsonResponse
    {
        return response()->json([
            'categories' => Category::with(['subCategories' => fn ($q) => $q->orderBy('sort_order')])
                ->orderBy('sort_order')
                ->get(),
            'tna_proposals' => TnaProposal::with('items')
                ->orderByDesc('year')
                ->orderByDesc('id')
                ->get(['id', 'proposal_code', 'year', 'department', 'status', 'tna_status', 'total_budget_requested', 'total_budget_approved']),
            'facilitators' => Facilitator::orderBy('name')->get(['id', 'code', 'name', 'type', 'specialization', 'is_active']),
            'bi_categories' => BiCategory::orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'regulation_reference', 'is_active']),
            'locations' => TrainingLocation::orderBy('code')->get(['id', 'code', 'name', 'type', 'building', 'floor', 'capacity', 'is_active']),
            'materials' => TrainingMaterial::with('facilitators:id,name')->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
            'karyawans' => Karyawan::orderBy('nama')->get(['karyawan_id', 'nik', 'nama', 'departemen', 'jabatan', 'kantor_cabang', 'email', 'is_active']),
            'competencies' => Competency::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    private function generateNextProgramCode(int $year): string
    {
        $yy = substr(str_pad((string) $year, 4, '0', STR_PAD_LEFT), -2);
        $prefix = "D{$yy}_";

        $existingCodes = TrainingProgram::where('program_code', 'like', $prefix.'%')
            ->pluck('program_code');

        $maxSeq = 0;
        foreach ($existingCodes as $code) {
            if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/i', trim((string) $code), $m)) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }

        $nextSeq = $maxSeq + 1;
        $candidate = $prefix.str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
        while (TrainingProgram::where('program_code', $candidate)->exists()) {
            $nextSeq++;
            $candidate = $prefix.str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    /**
     * GET /api/programs
     * Daftar program kerja diklat dengan data TNA terhubung, total RAB, dan status approval
     */
    public function index(Request $request): JsonResponse
    {
        $query = TrainingProgram::with(['tnaProposal', 'tnaItem', 'creator', 'approver'])
            ->withCount([
                'budgetItems',
                'participants',
                'classes',
                'employeeBudgets',
                'financialTransactions',
                'competencyHistories',
            ])
            ->orderByDesc('year')
            ->orderBy('program_code');

        if ($request->filled('year') && $request->year !== 'ALL') {
            $query->where('year', (int) $request->year);
        }

        if ($request->filled('process') && $request->process !== 'ALL') {
            $query->where('status', $request->process);
        } elseif ($request->filled('status') && $request->status !== 'ALL') {
            $query->where('status', $request->status);
        }

        if ($request->filled('department') && $request->department !== 'ALL') {
            $query->where('department', $request->department);
        }

        if ($request->filled('search')) {
            $s = '%'.trim($request->search).'%';
            $query->where(function ($q) use ($s) {
                $q->where('title', 'like', $s)
                    ->orWhere('program_code', 'like', $s)
                    ->orWhere('facilitator', 'like', $s)
                    ->orWhere('location', 'like', $s)
                    ->orWhere('category', 'like', $s)
                    ->orWhere('bi_category', 'like', $s);
            });
        }

        if ($request->filled('tna_proposal_id')) {
            $query->where('tna_proposal_id', $request->tna_proposal_id);
        }

        $programs = $query->get();

        $stats = [
            'total_programs' => $programs->count(),
            'total_budget' => (float) $programs->sum('total_budget'),
            'total_realization' => (float) $programs->sum('realization_amount'),
            'total_participants' => (int) $programs->sum('target_participants_count'),
            'mandatory_count' => $programs->where('is_mandatory', true)->count(),
            'approved_count' => $programs->where('status', 'APPROVED')->count(),
        ];

        return response()->json([
            'programs' => $programs,
            'stats' => $stats,
        ]);
    }

    /**
     * GET /api/programs/{id}
     * Rincian program lengkap beserta RAB, daftar peserta, dan alur approval
     */
    public function show(int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);
        $program = $this->budgetSync->recalculateProgramBudgets($program);

        $program->load([
            'tnaProposal.items',
            'tnaItem',
            'creator',
            'approver',
            'budgetItems',
            'participants',
            'approvalHistories.approver',
            'classes' => function ($q) {
                $q->with([
                    'enrollments:id,training_class_id,nik,participant_name,user_id',
                    'sessions' => fn ($sq) => $sq->orderBy('session_number'),
                ])
                    ->withCount(['sessions', 'enrollments'])
                    ->orderByDesc('id');
            },
        ]);

        $employeeBudgetPayload = $this->budgetSync->getEmployeeBudgetPayload($program);

        $approvalModule = ApprovalModule::where('module_code', 'program')->first();
        $flowSteps = $approvalModule
            ? $approvalModule->flowSteps()->where('is_active', true)->orderBy('step_order')->get()
            : collect();

        return response()->json([
            'program' => $program,
            'flow_steps' => $flowSteps,
            'employee_budget_summary' => $employeeBudgetPayload['summary'],
            'employee_budget_schema' => $employeeBudgetPayload['schema'],
        ]);
    }

    /**
     * POST /api/programs
     * Membuat program kerja baru terhubung dengan TNA
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'program_code' => 'nullable|string|max:50|unique:training_programs,program_code',
            'title' => 'required|string|max:255',
            'category' => 'required|string|max:100',
            'tna_proposal_id' => 'nullable|exists:tna_proposals,id',
            'tna_item_id' => 'nullable|exists:tna_items,id',
            'department' => 'nullable|string|max:100',
            'year' => 'nullable|integer|min:2020|max:2040',
            'execution_quarter' => 'nullable|string|max:50',
            'target_audience' => 'nullable|string|max:255',
            'target_positions' => 'nullable|array',
            'target_positions.*' => 'nullable|string|max:150',
            'target_participants_count' => 'nullable|integer|min:1',
            'participant_prerequisites' => 'nullable|string',
            'method' => 'nullable|string|max:50',
            'location' => 'nullable|string|max:255',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'facilitator' => 'nullable|string|max:150',
            'duration_hours' => 'nullable|numeric|min:0.5|max:1000',
            'duration_days' => 'nullable|integer|min:1|max:365',
            'duration_text' => 'nullable|string|max:100',
            'program_type' => 'nullable|string|max:100',
            'execution_type' => 'nullable|in:BATCH,OPEN_FOR_ALL',
            'unit_initiator' => 'nullable|string|max:150',
            'activity_type' => 'nullable|string|max:100',
            'bi_category' => 'nullable|string|max:150',
            'passing_grade' => 'nullable|integer|min:0|max:100',
            'is_mandatory' => 'nullable|boolean',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'approval_scenario' => 'nullable|in:WITHOUT_BUDGET,WITH_BUDGET,WITH_APPROVAL_DOC',
            'approval_type' => 'nullable|in:DOCUMENT,WORKFLOW',
            'approval_doc_number' => 'nullable|string|max:100',
            'approval_doc_date' => 'nullable|date',
            'approval_doc_signer' => 'nullable|string|max:150',
            'document' => 'nullable|file|max:15360',
            'doc1' => 'nullable|file|max:15360',
            'doc1_name' => 'nullable|string|max:255',
            'doc1_remarks' => 'nullable|string|max:255',
            'doc2' => 'nullable|file|max:15360',
            'doc2_name' => 'nullable|string|max:255',
            'approval_doc_name' => 'nullable|string|max:255',
            'approval_doc_size' => 'nullable|integer',
            'is_submit' => 'nullable|boolean',
            // 10 Budget breakdown fields
            'budget_fee_facilitator' => 'nullable|numeric|min:0',
            'budget_meals' => 'nullable|numeric|min:0',
            'budget_hotel' => 'nullable|numeric|min:0',
            'budget_meeting_package' => 'nullable|numeric|min:0',
            'budget_transportation' => 'nullable|numeric|min:0',
            'budget_business_trip' => 'nullable|numeric|min:0',
            'budget_reward' => 'nullable|numeric|min:0',
            'budget_material' => 'nullable|numeric|min:0',
            'budget_internet' => 'nullable|numeric|min:0',
            'budget_miscellaneous' => 'nullable|numeric|min:0',
            'realization_amount' => 'nullable|numeric|min:0',
            'budget_items' => 'nullable|array',
            'budget_items.*.item_type' => 'nullable|string|max:50',
            'budget_items.*.description' => 'nullable|string|max:255',
            'budget_items.*.quantity' => 'nullable|numeric|min:0',
            'budget_items.*.unit' => 'nullable|string|max:50',
            'budget_items.*.unit_price' => 'nullable|numeric|min:0',
            'budget_items.*.subtotal' => 'nullable|numeric|min:0',
            'budget_items.*.notes' => 'nullable|string',
            'participants' => 'nullable|array',
            'materials' => 'nullable|array',
            'materials.*.training_material_id' => 'nullable|integer',
            'materials.*.material_code' => 'nullable|string|max:50',
            'materials.*.material_name' => 'nullable|string|max:255',
            'materials.*.day' => 'nullable|integer|min:1',
            'materials.*.trainer_name' => 'nullable|string|max:150',
            'materials.*.location_or_url' => 'nullable|string|max:255',
            'materials.*.material_file_name' => 'nullable|string|max:255',
            'competencies' => 'nullable|array',
            'competencies.*.id' => 'nullable|integer',
            'competencies.*.code' => 'nullable|string|max:50',
            'competencies.*.name' => 'nullable|string|max:180',
            'competencies.*.level' => 'nullable|integer|min:1|max:4',
            'competencies.*.level_label' => 'nullable|string|max:80',
            'competencies.*.weight' => 'nullable|numeric|min:1|max:100',
        ]);

        $this->validateDatePeriod($validated['start_date'] ?? null, $validated['end_date'] ?? null);

        $user = $request->user();
        $year = $validated['year'] ?? 2026;
        $isSubmit = $request->boolean('is_submit', true);
        $approvalScenario = $validated['approval_scenario'] ?? 'WITH_BUDGET';
        $approvalType = $validated['approval_type'] ?? ($approvalScenario === 'WITH_APPROVAL_DOC' ? 'DOCUMENT' : 'WORKFLOW');

        // Handle Dokumen Persetujuan & Dokumen 1 / 2
        $docPath = null;
        $docName = $validated['approval_doc_name'] ?? null;
        $docSize = $validated['approval_doc_size'] ?? null;

        if ($request->hasFile('document')) {
            $file = $request->file('document');
            $docName = $file->getClientOriginalName();
            $docSize = $file->getSize();
            $docPath = PrivateStorage::store($file, 'attachments/programs');
        } elseif (! empty($docName)) {
            $docPath = 'attachments/programs/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $docName);
        }

        $doc1Path = null;
        $doc1Name = $validated['doc1_name'] ?? null;
        if ($request->hasFile('doc1')) {
            $file = $request->file('doc1');
            $doc1Name = $file->getClientOriginalName();
            $doc1Path = PrivateStorage::store($file, 'attachments/programs');
        } elseif ($doc1Name) {
            $doc1Path = 'attachments/programs/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $doc1Name);
        }

        $doc2Path = null;
        $doc2Name = $validated['doc2_name'] ?? null;
        if ($request->hasFile('doc2')) {
            $file = $request->file('doc2');
            $doc2Name = $file->getClientOriginalName();
            $doc2Path = PrivateStorage::store($file, 'attachments/programs');
        } elseif ($doc2Name) {
            $doc2Path = 'attachments/programs/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $doc2Name);
        }

        // Hitung total 10 item RAB
        $bFee = (float) ($validated['budget_fee_facilitator'] ?? 0);
        $bMeals = (float) ($validated['budget_meals'] ?? 0);
        $bHotel = (float) ($validated['budget_hotel'] ?? 0);
        $bMeet = (float) ($validated['budget_meeting_package'] ?? 0);
        $bTrans = (float) ($validated['budget_transportation'] ?? 0);
        $bTrip = (float) ($validated['budget_business_trip'] ?? 0);
        $bReward = (float) ($validated['budget_reward'] ?? 0);
        $bMat = (float) ($validated['budget_material'] ?? 0);
        $bNet = (float) ($validated['budget_internet'] ?? 0);
        $bMisc = (float) ($validated['budget_miscellaneous'] ?? 0);

        $sum10 = $bFee + $bMeals + $bHotel + $bMeet + $bTrans + $bTrip + $bReward + $bMat + $bNet + $bMisc;

        $budgetItems = $this->sanitizeBudgetItems($validated['budget_items'] ?? []);
        $customSum = collect($budgetItems)
            ->filter(fn ($i) => ($i['item_type'] ?? 'OTHER') === 'OTHER' || ! empty($i['is_custom']))
            ->sum(fn ($i) => (float) ($i['subtotal'] ?? ((float) ($i['quantity'] ?? 1) * (float) ($i['unit_price'] ?? 0))));
        $additionalSum = collect($budgetItems)->sum(fn ($i) => (float) ($i['subtotal'] ?? 0));

        $totalBudget = $sum10 + $customSum;
        if ($totalBudget <= 0 && $additionalSum > 0) {
            $totalBudget = $additionalSum;
        }

        $targetPositions = $this->sanitizeTargetPositions($validated['target_positions'] ?? []);
        $competencies = $this->sanitizeCompetencies($validated['competencies'] ?? []);

        // Program Code
        if (! empty($validated['program_code'])) {
            $programCode = $validated['program_code'];
        } else {
            $programCode = $this->generateNextProgramCode($year);
        }

        // Tentukan status dan badge
        if ($approvalScenario === 'WITHOUT_BUDGET') {
            $status = $isSubmit ? 'SUBMITTED' : 'DRAFT';
            $badge = $isSubmit ? 'Menunggu Disposisi LD Div Head' : 'Draft Program';
        } elseif ($approvalScenario === 'WITH_APPROVAL_DOC') {
            $status = $isSubmit ? 'APPROVED' : 'DRAFT';
            $badge = $isSubmit ? 'Disahkan via Dokumen ('.($docName ?? 'Memo').')' : 'Draft Program';
        } else {
            $status = $isSubmit ? 'SUBMITTED' : 'DRAFT';
            $badge = $isSubmit ? 'Menunggu Reviewer 1 (People Dev)' : 'Draft Program';
        }

        try {
            DB::beginTransaction();

            $program = TrainingProgram::create([
                'program_code' => $programCode,
                'title' => $validated['title'],
                'category' => $validated['category'],
                'tna_proposal_id' => $validated['tna_proposal_id'] ?? null,
                'tna_item_id' => $validated['tna_item_id'] ?? null,
                'department' => $validated['department'] ?? ($validated['unit_initiator'] ?? 'Human Capital'),
                'year' => $year,
                'execution_quarter' => $validated['execution_quarter'] ?? 'Q1',
                'target_audience' => $validated['target_audience'] ?? null,
                'target_positions' => $targetPositions,
                'target_participants_count' => $validated['target_participants_count'] ?? 20,
                'participant_prerequisites' => $validated['participant_prerequisites'] ?? null,
                'method' => $validated['method'] ?? 'Hybrid',
                'location' => $validated['location'] ?? 'BWS Learning Center',
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'facilitator' => $validated['facilitator'] ?? null,
                'duration_hours' => $validated['duration_hours'] ?? 8,
                'duration_days' => $validated['duration_days'] ?? ((! empty($validated['start_date']) && ! empty($validated['end_date'])) ? max(1, Carbon::parse($validated['start_date'])->diffInDays(Carbon::parse($validated['end_date'])) + 1) : 1),
                'duration_text' => $validated['duration_text'] ?? (($validated['duration_days'] ?? 1).' Hari ('.($validated['duration_hours'] ?? 8).' Jam)'),
                'program_type' => $validated['program_type'] ?? 'In-House Training',
                'execution_type' => $validated['execution_type'] ?? 'BATCH',
                'unit_initiator' => $validated['unit_initiator'] ?? null,
                'activity_type' => $validated['activity_type'] ?? 'Pelatihan',
                'bi_category' => $validated['bi_category'] ?? null,
                'passing_grade' => $validated['passing_grade'] ?? 70,
                'is_mandatory' => $request->boolean('is_mandatory', false),
                'description' => $validated['description'] ?? null,
                'materials' => $this->sanitizeProgramMaterials($validated['materials'] ?? []),
                'competencies' => $competencies,
                'notes' => $validated['notes'] ?? null,
                'approval_scenario' => $approvalScenario,
                'approval_type' => $approvalType,
                'approval_doc_number' => $validated['approval_doc_number'] ?? null,
                'approval_doc_date' => $validated['approval_doc_date'] ?? null,
                'approval_doc_signer' => $validated['approval_doc_signer'] ?? null,
                'approval_doc_path' => $docPath,
                'approval_doc_name' => $docName,
                'approval_doc_size' => $docSize,
                'doc1_path' => $doc1Path,
                'doc1_name' => $doc1Name,
                'doc1_remarks' => $validated['doc1_remarks'] ?? null,
                'doc2_path' => $doc2Path,
                'doc2_name' => $doc2Name,
                'budget_fee_facilitator' => $bFee,
                'budget_meals' => $bMeals,
                'budget_hotel' => $bHotel,
                'budget_meeting_package' => $bMeet,
                'budget_transportation' => $bTrans,
                'budget_business_trip' => $bTrip,
                'budget_reward' => $bReward,
                'budget_material' => $bMat,
                'budget_internet' => $bNet,
                'budget_miscellaneous' => $bMisc,
                'bulky_budgets' => [
                    'budget_fee_facilitator' => $bFee,
                    'budget_meals' => $bMeals,
                    'budget_hotel' => $bHotel,
                    'budget_meeting_package' => $bMeet,
                    'budget_transportation' => $bTrans,
                    'budget_business_trip' => $bTrip,
                    'budget_reward' => $bReward,
                    'budget_material' => $bMat,
                    'budget_internet' => $bNet,
                    'budget_miscellaneous' => $bMisc,
                ],
                'total_budget' => $totalBudget,
                'realization_amount' => $validated['realization_amount'] ?? 0,
                'status' => $status,
                'current_step_order' => 1,
                'approval_status_badge' => $badge,
                'created_by' => $user?->id ?? 1,
                'approved_by' => ($approvalScenario === 'WITH_APPROVAL_DOC' && $isSubmit) ? ($user?->id ?? 1) : null,
                'approved_at' => ($approvalScenario === 'WITH_APPROVAL_DOC' && $isSubmit) ? now() : null,
            ]);

            // Simpan baris RAB
            foreach ($budgetItems as $item) {
                $qty = (float) ($item['quantity'] ?? 1);
                $unitPrice = (float) ($item['unit_price'] ?? 0);
                $subtotal = (float) ($item['subtotal'] ?? ($qty * $unitPrice));

                ProgramBudgetItem::create([
                    'training_program_id' => $program->id,
                    'item_type' => $item['item_type'] ?? 'OTHER',
                    'description' => $item['description'] ?? 'Biaya Pelatihan',
                    'quantity' => $qty,
                    'unit' => $item['unit'] ?? 'Paket',
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'bulky_amount' => $subtotal,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            // Simpan daftar nominasi peserta
            $participants = $validated['participants'] ?? [];
            foreach ($participants as $p) {
                ProgramParticipant::create([
                    'training_program_id' => $program->id,
                    'nik' => $p['nik'] ?? null,
                    'name' => $p['name'],
                    'department' => $p['department'] ?? $program->department,
                    'branch' => $p['branch'] ?? 'Kantor Pusat BWS',
                    'position' => $p['position'] ?? 'Staff / Officer',
                    'email' => $p['email'] ?? null,
                    'status' => 'NOMINATED',
                ]);
            }

            if ($program->isOpenForAll()) {
                $this->ensureOpenForAllSingleClass($program, $user, $participants);
            }

            // Catat history
            if ($isSubmit) {
                if ($approvalType === 'DOCUMENT') {
                    ApprovalHistory::create([
                        'module_code' => 'program',
                        'record_id' => $program->id,
                        'step_order' => 1,
                        'step_name' => 'Pengesahan via Dokumen / SK Resmi',
                        'approver_id' => $user->id,
                        'approver_name' => $user->name,
                        'approver_nik' => $user->nik,
                        'role_name' => $user->role_name ?? 'Super Admin',
                        'action' => 'APPROVED',
                        'notes' => "Program disahkan via dokumen {$program->approval_doc_number} tgl {$program->approval_doc_date} oleh {$program->approval_doc_signer}.",
                        'approved_amount' => $totalBudget,
                        'action_at' => now(),
                    ]);
                } else {
                    ApprovalHistory::create([
                        'module_code' => 'program',
                        'record_id' => $program->id,
                        'step_order' => 1,
                        'step_name' => 'Pengajuan Program Kerja Diklat',
                        'approver_id' => $user->id,
                        'approver_name' => $user->name,
                        'approver_nik' => $user->nik,
                        'role_name' => $user->role_name ?? 'Dept Head',
                        'action' => 'SUBMITTED',
                        'notes' => "Program {$program->program_code} diajukan ke Alur Multi-Approval dengan total RAB Rp ".number_format($totalBudget, 0, ',', '.'),
                        'approved_amount' => $totalBudget,
                        'action_at' => now(),
                    ]);
                }
            }

            AuditLog::record('CREATE_TRAINING_PROGRAM', $program, null, $program->toArray());

            DB::commit();

            return response()->json([
                'message' => $isSubmit
                    ? ($approvalType === 'DOCUMENT'
                        ? "Program {$programCode} berhasil disahkan via Dokumen Pendukung."
                        : "Program {$programCode} berhasil diajukan ke Alur Multi-Approval (Step 1 HCBP).")
                    : "Draft program {$programCode} berhasil disimpan.",
                'program' => $program->load([
                    'tnaProposal',
                    'tnaItem',
                    'budgetItems',
                    'participants',
                    'classes' => fn ($q) => $q->with([
                        'enrollments:id,training_class_id,nik,participant_name,user_id',
                        'sessions' => fn ($sq) => $sq->orderBy('session_number'),
                    ])->withCount(['sessions', 'enrollments'])->orderByDesc('id'),
                ]),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menyimpan program kerja pelatihan: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * PUT/POST /api/programs/{id}
     * Memperbarui program kerja (edit mode / revisi)
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);
        $oldStatus = $program->status;
        $oldStep = $program->current_step_order;
        $user = $request->user();

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'category' => 'sometimes|required|string|max:100',
            'tna_proposal_id' => 'nullable',
            'tna_item_id' => 'nullable',
            'department' => 'nullable|string|max:100',
            'year' => 'nullable|integer|min:2020|max:2040',
            'execution_quarter' => 'nullable|string|max:50',
            'target_audience' => 'nullable|string|max:255',
            'target_positions' => 'nullable|array',
            'target_positions.*' => 'nullable|string|max:150',
            'has_target_positions' => 'nullable',
            'target_participants_count' => 'nullable|integer|min:1',
            'participant_prerequisites' => 'nullable|string',
            'method' => 'nullable|string|max:50',
            'location' => 'nullable|string|max:255',
            'duration_hours' => 'nullable|numeric|min:0.5|max:1000',
            'duration_days' => 'nullable|integer|min:1|max:365',
            'duration_text' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'facilitator' => 'nullable|string|max:150',
            'program_type' => 'nullable|string|max:100',
            'execution_type' => 'nullable|in:BATCH,OPEN_FOR_ALL',
            'unit_initiator' => 'nullable|string|max:150',
            'activity_type' => 'nullable|string|max:100',
            'bi_category' => 'nullable|string|max:150',
            'passing_grade' => 'nullable|integer|min:0|max:100',
            'is_mandatory' => 'nullable|boolean',
            'description' => 'nullable|string',
            'notes' => 'nullable|string',
            'approval_scenario' => 'nullable|string|max:50',
            'approval_type' => 'sometimes|required|in:DOCUMENT,WORKFLOW',
            'approval_doc_number' => 'nullable|string|max:100',
            'approval_doc_date' => 'nullable|date',
            'approval_doc_signer' => 'nullable|string|max:150',
            'document' => 'nullable|file|max:15360',
            'approval_doc_name' => 'nullable|string|max:255',
            'approval_doc_size' => 'nullable|integer',
            'doc1' => 'nullable|file|max:15360',
            'doc1_name' => 'nullable|string|max:255',
            'doc1_remarks' => 'nullable|string',
            'doc2' => 'nullable|file|max:15360',
            'doc2_name' => 'nullable|string|max:255',
            'is_submit' => 'nullable|boolean',
            'has_custom_budget' => 'nullable',
            'budget_items' => 'nullable|array',
            'budget_items.*.id' => 'nullable|integer',
            'budget_items.*.item_type' => 'nullable|string',
            'budget_items.*.description' => 'nullable|string',
            'budget_items.*.quantity' => 'nullable|numeric|min:0',
            'budget_items.*.unit' => 'nullable|string|max:50',
            'budget_items.*.unit_price' => 'nullable|numeric|min:0',
            'budget_items.*.subtotal' => 'nullable|numeric|min:0',
            'budget_items.*.notes' => 'nullable|string',
            'participants' => 'nullable|array',
            'participants.*.nik' => 'nullable|string|max:50',
            'participants.*.name' => 'nullable|string|max:150',
            'participants.*.department' => 'nullable|string|max:100',
            'participants.*.branch' => 'nullable|string|max:100',
            'participants.*.position' => 'nullable|string|max:100',
            'participants.*.email' => 'nullable|email|max:150',
            'materials' => 'nullable|array',
            'materials.*.training_material_id' => 'nullable|integer',
            'materials.*.material_code' => 'nullable|string|max:50',
            'materials.*.material_name' => 'nullable|string|max:255',
            'materials.*.day' => 'nullable|integer|min:1',
            'materials.*.trainer_name' => 'nullable|string|max:150',
            'materials.*.location_or_url' => 'nullable|string|max:255',
            'materials.*.material_file_name' => 'nullable|string|max:255',
            'has_competencies' => 'nullable',
            'competencies' => 'nullable|array',
            'competencies.*.id' => 'nullable|integer',
            'competencies.*.code' => 'nullable|string|max:50',
            'competencies.*.name' => 'nullable|string|max:180',
            'competencies.*.level' => 'nullable|integer|min:1|max:4',
            'competencies.*.level_label' => 'nullable|string|max:80',
            'competencies.*.weight' => 'nullable|numeric|min:1|max:100',
        ]);

        $effectiveStart = array_key_exists('start_date', $validated) ? $validated['start_date'] : $program->start_date?->toDateString();
        $effectiveEnd = array_key_exists('end_date', $validated) ? $validated['end_date'] : $program->end_date?->toDateString();
        $this->validateDatePeriod($effectiveStart, $effectiveEnd);

        try {
            DB::beginTransaction();
            $oldProgram = $program->toArray();

            if (isset($validated['title'])) {
                $program->title = $validated['title'];
            }
            if (isset($validated['category'])) {
                $program->category = $validated['category'];
            }
            if ($request->has('tna_proposal_id')) {
                $program->tna_proposal_id = $request->filled('tna_proposal_id') ? (int) $request->tna_proposal_id : null;
            }
            if ($request->has('tna_item_id')) {
                $program->tna_item_id = $request->filled('tna_item_id') ? (int) $request->tna_item_id : null;
            }
            if (isset($validated['department'])) {
                $program->department = $validated['department'];
            }
            if (isset($validated['year'])) {
                $program->year = $validated['year'];
            }
            if (isset($validated['execution_quarter'])) {
                $program->execution_quarter = $validated['execution_quarter'];
            }
            if (isset($validated['target_audience'])) {
                $program->target_audience = $validated['target_audience'];
            }
            if (isset($validated['target_participants_count'])) {
                $program->target_participants_count = $validated['target_participants_count'];
            }
            if (isset($validated['participant_prerequisites'])) {
                $program->participant_prerequisites = $validated['participant_prerequisites'];
            }
            if (isset($validated['method'])) {
                $program->method = $validated['method'];
            }
            if (isset($validated['location'])) {
                $program->location = $validated['location'];
            }
            if (isset($validated['duration_hours'])) {
                $program->duration_hours = $validated['duration_hours'];
            }
            if (isset($validated['duration_days'])) {
                $program->duration_days = $validated['duration_days'];
            }
            if ($request->has('duration_text')) {
                $program->duration_text = $request->input('duration_text');
            } elseif (isset($validated['duration_hours']) || isset($validated['duration_days'])) {
                $dDays = $program->duration_days ?? 1;
                $dHours = $program->duration_hours ?? 8;
                $program->duration_text = "{$dDays} Hari ({$dHours} Jam)";
            }
            if ($request->has('start_date')) {
                $program->start_date = $request->filled('start_date') ? $request->input('start_date') : null;
            }
            if ($request->has('end_date')) {
                $program->end_date = $request->filled('end_date') ? $request->input('end_date') : null;
            }
            if ($request->has('facilitator')) {
                $program->facilitator = $request->input('facilitator');
            }
            if ($request->has('program_type')) {
                $program->program_type = $request->input('program_type');
            }
            if (isset($validated['execution_type'])) {
                $program->execution_type = $validated['execution_type'];
            }
            if ($request->has('unit_initiator')) {
                $program->unit_initiator = $request->input('unit_initiator');
            }
            if ($request->has('activity_type')) {
                $program->activity_type = $request->input('activity_type');
            }
            if ($request->has('bi_category')) {
                $program->bi_category = $request->input('bi_category');
            }
            if ($request->has('notes')) {
                $program->notes = $request->input('notes');
            }
            if ($request->has('approval_scenario')) {
                $program->approval_scenario = $request->input('approval_scenario');
            }
            if (isset($validated['passing_grade'])) {
                $program->passing_grade = $validated['passing_grade'];
            }
            if ($request->has('is_mandatory')) {
                $program->is_mandatory = $request->boolean('is_mandatory');
            }
            if (isset($validated['description'])) {
                $program->description = $validated['description'];
            }
            if (isset($validated['approval_type'])) {
                $program->approval_type = $validated['approval_type'];
            }
            if (isset($validated['approval_doc_number'])) {
                $program->approval_doc_number = $validated['approval_doc_number'];
            }
            if (isset($validated['approval_doc_date'])) {
                $program->approval_doc_date = $validated['approval_doc_date'];
            }
            if (isset($validated['approval_doc_signer'])) {
                $program->approval_doc_signer = $validated['approval_doc_signer'];
            }

            // Handle file upload
            if ($request->hasFile('document')) {
                $file = $request->file('document');
                $program->approval_doc_name = $file->getClientOriginalName();
                $program->approval_doc_size = $file->getSize();
                $program->approval_doc_path = PrivateStorage::store($file, 'attachments/programs');
            }
            if ($request->hasFile('doc1')) {
                $file = $request->file('doc1');
                $program->doc1_name = $file->getClientOriginalName();
                $program->doc1_path = PrivateStorage::store($file, 'attachments/programs');
            }
            if ($request->has('doc1_remarks')) {
                $program->doc1_remarks = $request->input('doc1_remarks');
            }
            if ($request->hasFile('doc2')) {
                $file = $request->file('doc2');
                $program->doc2_name = $file->getClientOriginalName();
                $program->doc2_path = PrivateStorage::store($file, 'attachments/programs');
            }

            $materialsUpdated = $request->has('materials');
            if ($materialsUpdated) {
                $program->materials = $this->sanitizeProgramMaterials($validated['materials'] ?? []);
            }
            if ($request->has('has_target_positions') || $request->has('target_positions')) {
                $program->target_positions = $this->sanitizeTargetPositions($validated['target_positions'] ?? []);
            }
            if ($request->has('has_competencies') || $request->has('competencies')) {
                $program->competencies = $this->sanitizeCompetencies($validated['competencies'] ?? []);
            }

            // Handle 10 bulky budget fields on Tab 1 if provided
            $bFields = [
                'budget_fee_facilitator',
                'budget_meals',
                'budget_hotel',
                'budget_meeting_package',
                'budget_transportation',
                'budget_business_trip',
                'budget_reward',
                'budget_material',
                'budget_internet',
                'budget_miscellaneous',
            ];
            $bulkyMap = is_array($program->bulky_budgets) ? $program->bulky_budgets : [];
            $bulkyChanged = false;
            foreach ($bFields as $f) {
                if (! array_key_exists($f, $bulkyMap)) {
                    $bulkyMap[$f] = (float) ($program->$f ?? 0);
                }
                if ($request->has($f)) {
                    $val = (float) $request->input($f, 0);
                    $bulkyMap[$f] = $val;
                    $program->$f = $val;
                    $bulkyChanged = true;
                }
            }
            if ($bulkyChanged || $program->bulky_budgets === null) {
                $program->bulky_budgets = $bulkyMap;
            }

            // Update Additional Costs (preserving IDs so employee budgets stay linked; remove deleted ones)
            if ($request->has('has_custom_budget') || isset($validated['budget_items'])) {
                $items = $this->sanitizeBudgetItems($validated['budget_items'] ?? []);
                $keptIds = [];
                foreach ($items as $item) {
                    $qty = (float) ($item['quantity'] ?? 1);
                    $unitPrice = (float) ($item['unit_price'] ?? 0);
                    $bulkySubtotal = (float) ($item['subtotal'] ?? ($qty * $unitPrice));
                    $existingId = ! empty($item['id']) ? (int) $item['id'] : null;

                    $existingItem = $existingId
                        ? ProgramBudgetItem::where('training_program_id', $program->id)->find($existingId)
                        : null;

                    if ($existingItem) {
                        $existingItem->update([
                            'item_type' => $item['item_type'] ?? 'OTHER',
                            'description' => $item['description'] ?? 'Komponen Biaya',
                            'quantity' => $qty,
                            'unit' => $item['unit'] ?? 'Paket',
                            'unit_price' => $unitPrice,
                            'bulky_amount' => $bulkySubtotal,
                            'notes' => $item['notes'] ?? null,
                        ]);
                        $keptIds[] = $existingItem->id;
                    } else {
                        $createdItem = ProgramBudgetItem::create([
                            'training_program_id' => $program->id,
                            'item_type' => $item['item_type'] ?? 'OTHER',
                            'description' => $item['description'] ?? 'Komponen Biaya',
                            'quantity' => $qty,
                            'unit' => $item['unit'] ?? 'Paket',
                            'unit_price' => $unitPrice,
                            'subtotal' => $bulkySubtotal,
                            'bulky_amount' => $bulkySubtotal,
                            'notes' => $item['notes'] ?? null,
                        ]);
                        $keptIds[] = $createdItem->id;
                    }
                }

                if (empty($keptIds)) {
                    $program->budgetItems()->delete();
                } else {
                    $program->budgetItems()->whereNotIn('id', $keptIds)->delete();
                }
            }

            // Perbarui peserta jika diberikan
            if (isset($validated['participants'])) {
                $program->participants()->delete();
                foreach ($validated['participants'] as $p) {
                    if (! empty($p['name'])) {
                        ProgramParticipant::create([
                            'training_program_id' => $program->id,
                            'nik' => $p['nik'] ?? null,
                            'name' => $p['name'],
                            'department' => $p['department'] ?? $program->department,
                            'branch' => $p['branch'] ?? 'Kantor Cabang',
                            'position' => $p['position'] ?? 'Staff',
                            'email' => $p['email'] ?? null,
                            'status' => 'NOMINATED',
                        ]);
                    }
                }
            }

            $isSubmit = $request->boolean('is_submit', false);
            if ($isSubmit) {
                if ($program->approval_type === 'DOCUMENT') {
                    $program->status = 'APPROVED';
                    $program->approval_status_badge = 'Disahkan via Dokumen ('.($program->approval_doc_number ?? 'MEMO').')';
                    $program->approved_by = $user->id;
                    $program->approved_at = now();
                    $program->rejection_notes = null;
                } else {
                    $program->status = 'SUBMITTED';
                    $program->current_step_order = 1;
                    $program->approval_status_badge = 'Menunggu Reviewer 1 (HCBP)';
                    $program->rejection_notes = null;

                    ApprovalHistory::create([
                        'module_code' => 'program',
                        'record_id' => $program->id,
                        'step_order' => 1,
                        'step_name' => 'Pengajuan Ulang Program Kerja Diklat',
                        'approver_id' => $user->id,
                        'approver_name' => $user->name,
                        'approver_nik' => $user->nik,
                        'role_name' => $user->role_name ?? 'Dept Head',
                        'action' => 'SUBMITTED',
                        'notes' => "Program {$program->program_code} diperbaiki dan diajukan ulang ke tahapan verifikasi berjenjang.",
                        'approved_amount' => $program->total_budget,
                        'action_at' => now(),
                    ]);
                }
            }

            $program->save();

            if ($program->isOpenForAll()) {
                // Only ensure an initial unlimited class exists if none was created yet; do not overwrite existing classes' custom materials.
                $this->ensureOpenForAllSingleClass($program, $user, [], false);
            } else {
                TrainingClass::where('program_id', $program->id)
                    ->where('is_unlimited', true)
                    ->whereNull('max_quota')
                    ->update([
                        'is_unlimited' => false,
                        'max_quota' => max(1, (int) ($program->target_participants_count ?? 25)),
                    ]);
            }

            if ($materialsUpdated) {
                $this->materialSync->syncFromProgram($program);
            }

            $freshProgram = $this->budgetSync->recalculateProgramBudgets($program);
            $freshProgram->load([
                'tnaProposal',
                'tnaItem',
                'budgetItems',
                'participants',
                'classes' => fn ($q) => $q->with([
                    'enrollments:id,training_class_id,nik,participant_name,user_id',
                    'sessions' => fn ($sq) => $sq->orderBy('session_number'),
                ])->withCount(['sessions', 'enrollments'])->orderByDesc('id'),
            ]);
            $empPayload = $this->budgetSync->getEmployeeBudgetPayload($freshProgram);

            AuditLog::record('UPDATE_TRAINING_PROGRAM', $freshProgram, $oldProgram, $freshProgram->toArray());

            DB::commit();

            return response()->json([
                'message' => "Program {$freshProgram->program_code} berhasil diperbarui.",
                'program' => $freshProgram,
                'employee_budget_summary' => $empPayload['summary'],
                'employee_budget_schema' => $empPayload['schema'],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memperbarui program kerja: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/programs/{id}/workflow-action
     * Otorisasi berjenjang program pelatihan (APPROVE, REJECT, REQUEST_REVISION)
     */
    public function workflowAction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT,REQUEST_REVISION',
            'notes' => 'required|string|min:5',
        ]);

        $program = TrainingProgram::findOrFail($id);
        $oldStatus = $program->status;
        $oldStep = $program->current_step_order;
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        $mod = ApprovalModule::where('module_code', 'program')->first();
        $flowSteps = $mod ? $mod->flowSteps()->where('is_active', true)->orderBy('step_order')->get() : collect();
        $currentStep = $flowSteps->firstWhere('step_order', $program->current_step_order);

        if (! $isSuperAdmin && (! $currentStep || $currentStep->role_name !== $userRole)) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak otorisasi untuk tahapan approval saat ini ('.($currentStep?->step_name ?? 'N/A').').',
            ], 403);
        }

        try {
            DB::beginTransaction();
            $oldProgram = $program->toArray();

            $decision = $validated['decision'];
            $notes = $validated['notes'];
            $stepOrder = $program->current_step_order;
            $stepName = $currentStep ? $currentStep->step_name : "Tahapan {$stepOrder}";

            if ($decision === 'APPROVE') {
                $nextStep = $flowSteps->firstWhere('step_order', $stepOrder + 1);
                if ($nextStep) {
                    $program->current_step_order = $nextStep->step_order;
                    $program->status = 'SUBMITTED';
                    $program->approval_status_badge = "Menunggu {$nextStep->step_name}";
                } else {
                    $program->status = 'APPROVED';
                    $program->approval_status_badge = 'Disetujui Final (Kadiv HC)';
                    $program->approved_by = $user->id;
                    $program->approved_at = now();
                }

                ApprovalHistory::create([
                    'module_code' => 'program',
                    'record_id' => $program->id,
                    'step_order' => $stepOrder,
                    'step_name' => $stepName,
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $userRole,
                    'action' => 'APPROVED',
                    'notes' => $notes,
                    'approved_amount' => $program->total_budget,
                    'action_at' => now(),
                ]);

                $msg = $nextStep
                    ? "Tahapan '{$stepName}' berhasil disetujui. Berkas diteruskan ke: {$nextStep->step_name}."
                    : "Program {$program->program_code} telah disetujui secara FINAL.";
            } elseif ($decision === 'REJECT') {
                $program->status = 'REJECTED';
                $program->approval_status_badge = 'Program Ditolak';
                $program->rejection_notes = $notes;

                ApprovalHistory::create([
                    'module_code' => 'program',
                    'record_id' => $program->id,
                    'step_order' => $stepOrder,
                    'step_name' => $stepName,
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $userRole,
                    'action' => 'REJECTED',
                    'notes' => $notes,
                    'approved_amount' => 0,
                    'action_at' => now(),
                ]);

                $msg = "Program {$program->program_code} telah DITOLAK pada tahapan {$stepName}.";
            } else { // REQUEST_REVISION
                $program->status = 'REVISED';
                $program->approval_status_badge = 'Perlu Revisi Pengusul';
                $program->rejection_notes = $notes;

                ApprovalHistory::create([
                    'module_code' => 'program',
                    'record_id' => $program->id,
                    'step_order' => $stepOrder,
                    'step_name' => $stepName,
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $userRole,
                    'action' => 'REVISED',
                    'notes' => $notes,
                    'approved_amount' => null,
                    'action_at' => now(),
                ]);

                $msg = 'Permintaan revisi program berhasil dikirimkan kembali kepada pengusul.';
            }

            $program->save();

            if ($program->isOpenForAll()) {
                // Only ensure an initial unlimited class exists if none was created yet; do not overwrite existing classes' custom materials.
                $this->ensureOpenForAllSingleClass($program, $user, [], false);
            } else {
                TrainingClass::where('program_id', $program->id)
                    ->where('is_unlimited', true)
                    ->whereNull('max_quota')
                    ->update([
                        'is_unlimited' => false,
                        'max_quota' => max(1, (int) ($program->target_participants_count ?? 25)),
                    ]);
            }

            AuditLog::record('WORKFLOW_'.$decision.'_PROGRAM', $program, [
                'status' => $oldStatus,
                'current_step_order' => $oldStep,
            ], [
                'program_code' => $program->program_code,
                'decision' => $decision,
                'status' => $program->status,
                'current_step_order' => $program->current_step_order,
                'notes' => $notes,
            ]);

            DB::commit();

            return response()->json([
                'message' => $msg,
                'program' => $program->fresh(['tnaProposal', 'tnaItem', 'budgetItems', 'participants', 'approvalHistories.approver']),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memproses aksi otorisasi: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/programs/{id}/document
     * Unduh dokumen pendukung pengesahan / memo SK program
     */
    public function downloadDocument(int $id): BinaryFileResponse|JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);

        if (! $program->approval_doc_path) {
            return response()->json(['message' => 'Program ini tidak memiliki dokumen lampiran fisik.'], 404);
        }

        $path = PrivateStorage::resolvePath($program->approval_doc_path);
        if ($path) {
            return response()->download($path, $program->approval_doc_name ?: 'Dokumen_Pengesahan_Program.pdf');
        }

        return response()->json(['message' => 'Berkas dokumen fisik program tidak ditemukan di server.'], 404);
    }

    /**
     * DELETE /api/programs/{id}
     * Menghapus program kerja jika masih berstatus DRAFT atau belum final
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);
        $oldStatus = $program->status;
        $oldStep = $program->current_step_order;
        $user = $request->user();
        $isSuperAdmin = ($user?->role_name === 'Super Admin' || ($user?->level && $user->level->is_admin));

        if (! $isSuperAdmin && ! ($user?->hasAccess('program/delete') || $user?->hasAccess('program/edit'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses untuk menghapus program pelatihan.',
            ], 403);
        }

        if ($program->status === 'APPROVED' && ! $isSuperAdmin) {
            return response()->json([
                'message' => 'Program kerja yang telah Disetujui Final tidak dapat dihapus.',
            ], 422);
        }

        // Guard: Check if Program has Classes or dependent inheritance records
        $classIds = $program->classes()->pluck('id');
        $classesCount = $classIds->count();
        $enrollmentsCount = $classesCount > 0 ? ClassEnrollment::whereIn('training_class_id', $classIds)->count() : 0;
        $sessionsCount = $classesCount > 0 ? ClassSession::whereIn('training_class_id', $classIds)->count() : 0;
        $attendancesCount = $classesCount > 0 ? ClassAttendance::whereIn('training_class_id', $classIds)->count() : 0;
        $evaluationsCount = $classesCount > 0 ? ClassEvaluation::whereIn('training_class_id', $classIds)->count() : 0;
        $employeeBudgetsCount = $program->employeeBudgets()->count();
        $transactionsCount = $program->financialTransactions()->count();
        $competencyHistoriesCount = $program->competencyHistories()->count();
        $employeeCompetenciesCount = EmployeeCompetency::where('last_training_program_id', $program->id)->count();

        $dependencies = [];
        if ($classesCount > 0) {
            $classDetail = ["{$classesCount} Kelas/Batch"];
            if ($enrollmentsCount > 0) {
                $classDetail[] = "{$enrollmentsCount} Peserta";
            }
            if ($sessionsCount > 0) {
                $classDetail[] = "{$sessionsCount} Sesi";
            }
            if ($attendancesCount > 0) {
                $classDetail[] = "{$attendancesCount} Presensi";
            }
            if ($evaluationsCount > 0) {
                $classDetail[] = "{$evaluationsCount} Evaluasi";
            }
            $dependencies[] = implode(' / ', $classDetail);
        }
        if ($employeeBudgetsCount > 0) {
            $dependencies[] = "{$employeeBudgetsCount} Alokasi Budget Karyawan";
        }
        if ($transactionsCount > 0) {
            $dependencies[] = "{$transactionsCount} Transaksi Keuangan";
        }
        if ($competencyHistoriesCount > 0 || $employeeCompetenciesCount > 0) {
            $histCount = max($competencyHistoriesCount, $employeeCompetenciesCount);
            $dependencies[] = "{$histCount} Riwayat Kompetensi Karyawan";
        }

        if (! empty($dependencies)) {
            $code = $program->program_code;

            return response()->json([
                'message' => "Program kerja {$code} tidak dapat dihapus karena masih memiliki kelas atau data turunan: ".implode(', ', $dependencies).'. Hapus data turunan tersebut terlebih dahulu.',
                'dependencies' => [
                    'classes_count' => $classesCount,
                    'enrollments_count' => $enrollmentsCount,
                    'sessions_count' => $sessionsCount,
                    'attendances_count' => $attendancesCount,
                    'evaluations_count' => $evaluationsCount,
                    'employee_budgets_count' => $employeeBudgetsCount,
                    'financial_transactions_count' => $transactionsCount,
                    'competency_histories_count' => $competencyHistoriesCount,
                    'employee_competencies_count' => $employeeCompetenciesCount,
                ],
            ], 422);
        }

        $code = $program->program_code;
        $oldProgram = $program->toArray();
        $program->budgetItems()->delete();
        $program->participants()->delete();
        $program->delete();

        AuditLog::record('DELETE_TRAINING_PROGRAM', $program, $oldProgram, null);

        return response()->json([
            'message' => "Program kerja {$code} berhasil dihapus.",
        ]);
    }

    /**
     * GET /api/programs/{id}/employee-budgets
     * Daftar alokasi anggaran per karyawan per batch kelas & ringkasan komposisi Bulky vs Per-Karyawan
     */
    public function getEmployeeBudgets(int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);

        return response()->json($this->budgetSync->getEmployeeBudgetPayload($program));
    }

    /**
     * PUT /api/programs/{id}/employee-budgets
     * Simpan anggaran per karyawan per batch kelas dan hitung ulang summary RAB Program (Tab 1)
     */
    public function saveEmployeeBudgets(Request $request, int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);

        $validated = $request->validate([
            'rows' => 'nullable|array',
            'rows.*.class_enrollment_id' => 'required_with:rows|integer|exists:class_enrollments,id',
            'rows.*.allocation_scope' => 'nullable|in:EMPLOYEE,BULKY',
            'rows.*.budgets' => 'required_with:rows|array',
            'internal_facilitator_rows' => 'nullable|array',
            'internal_facilitator_rows.*.payee_key' => 'required_with:internal_facilitator_rows|string|max:120',
            'internal_facilitator_rows.*.training_class_id' => 'nullable|integer|exists:training_classes,id',
            'internal_facilitator_rows.*.karyawan_id' => 'nullable|integer',
            'internal_facilitator_rows.*.nik' => 'nullable|string|max:50',
            'internal_facilitator_rows.*.employee_name' => 'nullable|string|max:150',
            'internal_facilitator_rows.*.role_type' => 'nullable|string|max:40',
            'internal_facilitator_rows.*.position' => 'nullable|string|max:120',
            'internal_facilitator_rows.*.placement' => 'nullable|string|max:150',
            'internal_facilitator_rows.*.grade' => 'nullable|string|max:50',
            'internal_facilitator_rows.*.notes' => 'nullable|string|max:255',
            'internal_facilitator_rows.*.budgets' => 'required_with:internal_facilitator_rows|array',
            'bulky_rows' => 'nullable|array',
            'bulky_rows.*.payee_key' => 'required_with:bulky_rows|string|max:120',
            'bulky_rows.*.training_class_id' => 'nullable|integer|exists:training_classes,id',
            'bulky_rows.*.karyawan_id' => 'nullable|integer',
            'bulky_rows.*.nik' => 'nullable|string|max:50',
            'bulky_rows.*.employee_name' => 'nullable|string|max:150',
            'bulky_rows.*.role_type' => 'nullable|string|max:40',
            'bulky_rows.*.position' => 'nullable|string|max:120',
            'bulky_rows.*.placement' => 'nullable|string|max:150',
            'bulky_rows.*.grade' => 'nullable|string|max:50',
            'bulky_rows.*.notes' => 'nullable|string|max:255',
            'bulky_rows.*.budgets' => 'required_with:bulky_rows|array',
            'sync_non_enrollment_rows' => 'nullable|boolean',
            'sync_bulky_totals' => 'nullable|boolean',
        ]);

        $schema = collect($this->budgetSync->getBudgetSchema($program))->keyBy('key');
        $enrollments = ClassEnrollment::whereIn('training_class_id', $program->classes()->pluck('id'))
            ->get()
            ->keyBy('id');

        $syncNonEnroll = $request->boolean('sync_non_enrollment_rows', false);
        $syncBulkyTotals = $request->boolean('sync_bulky_totals', false);

        DB::transaction(function () use ($program, $validated, $schema, $enrollments, $syncNonEnroll, $syncBulkyTotals) {
            $bulkySumsByKey = [];
            $keptEnrollmentBulkyIds = [];

            foreach ($validated['rows'] ?? [] as $row) {
                $enrollId = (int) $row['class_enrollment_id'];
                $enrollment = $enrollments->get($enrollId);
                if (! $enrollment) {
                    continue;
                }

                $targetScope = strtoupper((string) ($row['allocation_scope'] ?? 'EMPLOYEE'));
                if (! in_array($targetScope, ['EMPLOYEE', 'BULKY'], true)) {
                    $targetScope = 'EMPLOYEE';
                }
                $oppositeScope = $targetScope === 'BULKY' ? 'EMPLOYEE' : 'BULKY';

                // Clear opposite scope rows when an enrollment switches between Reimburse Mandiri (EMPLOYEE) and Payment via PIC (BULKY)
                ProgramEmployeeBudget::where('class_enrollment_id', $enrollId)
                    ->where('allocation_scope', $oppositeScope)
                    ->delete();

                if ($targetScope === 'BULKY') {
                    $keptEnrollmentBulkyIds[] = $enrollId;
                }

                $kar = ! empty($enrollment->nik)
                    ? Karyawan::where('nik', $enrollment->nik)->first()
                    : null;

                foreach ($row['budgets'] as $budgetKey => $rawAmount) {
                    if (! $schema->has($budgetKey)) {
                        continue;
                    }
                    $colMeta = $schema->get($budgetKey);
                    $amount = max(0, (float) ($rawAmount ?? 0));

                    if ($amount <= 0) {
                        ProgramEmployeeBudget::where('class_enrollment_id', $enrollId)
                            ->where('allocation_scope', $targetScope)
                            ->where('budget_key', $budgetKey)
                            ->delete();
                    } else {
                        if ($targetScope === 'BULKY') {
                            $bulkySumsByKey[$budgetKey] = ($bulkySumsByKey[$budgetKey] ?? 0.0) + $amount;
                        }
                        ProgramEmployeeBudget::updateOrCreate(
                            [
                                'class_enrollment_id' => $enrollId,
                                'allocation_scope' => $targetScope,
                                'budget_key' => $budgetKey,
                            ],
                            [
                                'training_program_id' => $program->id,
                                'training_class_id' => $enrollment->training_class_id,
                                'karyawan_id' => $kar?->karyawan_id,
                                'nik' => $enrollment->nik,
                                'employee_name' => $enrollment->participant_name ?: ($enrollment->nik ?? 'Peserta'),
                                'role_type' => $targetScope === 'BULKY' ? 'PIC_VENDOR' : 'PARTICIPANT',
                                'allocation_scope' => $targetScope,
                                'payee_key' => 'enroll:'.$enrollId,
                                'position' => $kar?->jabatan ?: $enrollment->position,
                                'placement' => $kar?->kantor_cabang ?: $enrollment->branch,
                                'grade' => $kar?->golongan ?: $enrollment->grade,
                                'program_budget_item_id' => $colMeta['program_budget_item_id'] ?? null,
                                'amount' => $amount,
                            ]
                        );
                    }
                }
            }

            $keptNonEnrollPayeeKeys = [];
            $fallbackClassId = $program->classes()->value('id');

            foreach ($validated['internal_facilitator_rows'] ?? [] as $facRow) {
                $payeeKey = (string) $facRow['payee_key'];
                $keptNonEnrollPayeeKeys[] = ['payee_key' => $payeeKey, 'scope' => 'EMPLOYEE'];
                $positiveKeys = [];
                foreach ($facRow['budgets'] as $budgetKey => $rawAmount) {
                    if (! $schema->has($budgetKey)) {
                        continue;
                    }
                    $colMeta = $schema->get($budgetKey);
                    $amount = max(0, (float) ($rawAmount ?? 0));

                    if ($amount <= 0) {
                        ProgramEmployeeBudget::where('training_program_id', $program->id)
                            ->where('payee_key', $payeeKey)
                            ->where('allocation_scope', 'EMPLOYEE')
                            ->where('budget_key', $budgetKey)
                            ->delete();
                    } else {
                        $positiveKeys[] = $budgetKey;
                        ProgramEmployeeBudget::updateOrCreate(
                            [
                                'training_program_id' => $program->id,
                                'payee_key' => $payeeKey,
                                'allocation_scope' => 'EMPLOYEE',
                                'budget_key' => $budgetKey,
                            ],
                            [
                                'training_class_id' => $facRow['training_class_id'] ?? $fallbackClassId,
                                'class_enrollment_id' => null,
                                'karyawan_id' => $facRow['karyawan_id'] ?? null,
                                'nik' => $facRow['nik'] ?? null,
                                'employee_name' => $facRow['employee_name'],
                                'role_type' => $facRow['role_type'] ?? 'INTERNAL_FACILITATOR',
                                'allocation_scope' => 'EMPLOYEE',
                                'payee_key' => $payeeKey,
                                'position' => $facRow['position'] ?? null,
                                'placement' => $facRow['placement'] ?? null,
                                'grade' => $facRow['grade'] ?? null,
                                'notes' => $facRow['notes'] ?? 'Facilitator',
                                'program_budget_item_id' => $colMeta['program_budget_item_id'] ?? null,
                                'amount' => $amount,
                            ]
                        );
                    }
                }
                if ($syncNonEnroll) {
                    $staleQ = ProgramEmployeeBudget::where('training_program_id', $program->id)
                        ->where('payee_key', $payeeKey)
                        ->where('allocation_scope', 'EMPLOYEE');
                    empty($positiveKeys) ? $staleQ->delete() : $staleQ->whereNotIn('budget_key', $positiveKeys)->delete();
                }
            }

            foreach ($validated['bulky_rows'] ?? [] as $bRow) {
                $payeeKey = (string) $bRow['payee_key'];
                $keptNonEnrollPayeeKeys[] = ['payee_key' => $payeeKey, 'scope' => 'BULKY'];
                $positiveKeys = [];
                foreach ($bRow['budgets'] as $budgetKey => $rawAmount) {
                    if (! $schema->has($budgetKey)) {
                        continue;
                    }
                    $colMeta = $schema->get($budgetKey);
                    $amount = max(0, (float) ($rawAmount ?? 0));

                    if ($amount <= 0) {
                        ProgramEmployeeBudget::where('training_program_id', $program->id)
                            ->where('payee_key', $payeeKey)
                            ->where('allocation_scope', 'BULKY')
                            ->where('budget_key', $budgetKey)
                            ->delete();
                    } else {
                        $positiveKeys[] = $budgetKey;
                        $bulkySumsByKey[$budgetKey] = ($bulkySumsByKey[$budgetKey] ?? 0.0) + $amount;
                        ProgramEmployeeBudget::updateOrCreate(
                            [
                                'training_program_id' => $program->id,
                                'payee_key' => $payeeKey,
                                'allocation_scope' => 'BULKY',
                                'budget_key' => $budgetKey,
                            ],
                            [
                                'training_class_id' => $bRow['training_class_id'] ?? $fallbackClassId,
                                'class_enrollment_id' => null,
                                'karyawan_id' => $bRow['karyawan_id'] ?? null,
                                'nik' => $bRow['nik'] ?? null,
                                'employee_name' => trim((string) ($bRow['employee_name'] ?? '')) ?: 'To Be Discuss',
                                'role_type' => $bRow['role_type'] ?? 'PIC_VENDOR',
                                'allocation_scope' => 'BULKY',
                                'payee_key' => $payeeKey,
                                'position' => $bRow['position'] ?? null,
                                'placement' => $bRow['placement'] ?? null,
                                'grade' => $bRow['grade'] ?? null,
                                'notes' => $bRow['notes'] ?? 'PIC / Vendor',
                                'program_budget_item_id' => $colMeta['program_budget_item_id'] ?? null,
                                'amount' => $amount,
                            ]
                        );
                    }
                }
                if ($syncNonEnroll) {
                    $staleQ = ProgramEmployeeBudget::where('training_program_id', $program->id)
                        ->where('payee_key', $payeeKey)
                        ->where('allocation_scope', 'BULKY');
                    empty($positiveKeys) ? $staleQ->delete() : $staleQ->whereNotIn('budget_key', $positiveKeys)->delete();
                }
            }

            if ($syncNonEnroll) {
                $keptEmpKeys = collect($keptNonEnrollPayeeKeys)->where('scope', 'EMPLOYEE')->pluck('payee_key')->all();
                $delEmpQ = ProgramEmployeeBudget::where('training_program_id', $program->id)
                    ->whereNull('class_enrollment_id')
                    ->where('allocation_scope', 'EMPLOYEE');
                if (empty($keptEmpKeys)) {
                    $delEmpQ->delete();
                } else {
                    $delEmpQ->whereNotIn('payee_key', $keptEmpKeys)->delete();
                }

                $keptBulkyKeys = collect($keptNonEnrollPayeeKeys)->where('scope', 'BULKY')->pluck('payee_key')->all();
                $delBulkyQ = ProgramEmployeeBudget::where('training_program_id', $program->id)
                    ->whereNull('class_enrollment_id')
                    ->where('allocation_scope', 'BULKY');
                if (empty($keptBulkyKeys)) {
                    $delBulkyQ->delete();
                } else {
                    $delBulkyQ->whereNotIn('payee_key', $keptBulkyKeys)->delete();
                }
            }

            if ($syncBulkyTotals) {
                $bulkyMap = [];
                foreach (ProgramBudgetSyncService::STANDARD_COMPONENTS as $comp) {
                    $k = $comp['key'];
                    $bulkyMap[$k] = (float) ($bulkySumsByKey[$k] ?? 0.0);
                }
                $program->bulky_budgets = $bulkyMap;
                $program->save();

                foreach ($program->budgetItems()->get() as $bi) {
                    if (($bi->item_type ?? 'OTHER') === 'OTHER' || empty($bi->item_type)) {
                        $bi->bulky_amount = (float) ($bulkySumsByKey['custom_'.$bi->id] ?? 0.0);
                        $bi->save();
                    }
                }
            }
        });

        $freshProgram = $this->budgetSync->recalculateProgramBudgets($program);
        $payload = $this->budgetSync->getEmployeeBudgetPayload($freshProgram);

        AuditLog::record('UPDATE_PROGRAM_EMPLOYEE_BUDGETS', $freshProgram, null, [
            'program_code' => $freshProgram->program_code,
            'bulky_total' => $payload['summary']['bulky_total'],
            'employee_total' => $payload['summary']['employee_total'],
            'grand_total' => $payload['summary']['grand_total'],
        ]);

        return response()->json(array_merge($payload, [
            'message' => 'Alokasi budget berhasil disimpan dan dirangkum ke RAB program.',
            'program' => $freshProgram,
        ]));
    }

    /**
     * POST /api/programs/{id}/import-classes
     * Preview atau commit import Excel Class (3-Sheet: General Info, Materi, Peserta; atau flat rows) dengan validasi Master Karyawan & duplikat batch.
     */
    public function importClasses(Request $request, int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);

        $validated = $request->validate([
            'mode' => 'required|in:preview,commit',
            'class_info' => 'nullable|array',
            'materials' => 'nullable|array',
            'participants' => 'nullable|array',
            'rows' => 'nullable|array',
        ]);

        if (isset($validated['class_info']) || isset($validated['participants'])) {
            $result = $this->excelImport->processStructuredClassImport(
                $program,
                $validated['class_info'] ?? [],
                $validated['materials'] ?? [],
                $validated['participants'] ?? [],
                $validated['mode'],
                $request->user()
            );

            return response()->json($result);
        }

        if (empty($validated['rows'])) {
            return response()->json([
                'message' => 'Data import kelas (class_info / rows) tidak boleh kosong.',
            ], 422);
        }

        $result = $this->excelImport->processClassImport(
            $program,
            $validated['rows'],
            $validated['mode'],
            $request->user()
        );

        return response()->json($result);
    }

    /**
     * POST /api/programs/{id}/import-budgets
     * Preview atau commit import Excel Budget (Reimburse Mandiri EMPLOYEE vs Payment via PIC BULKY).
     */
    public function importBudgets(Request $request, int $id): JsonResponse
    {
        $program = TrainingProgram::findOrFail($id);

        $validated = $request->validate([
            'mode' => 'required|in:preview,commit',
            'replace_strategy' => 'nullable|in:replace,merge',
            'meals_package_target' => 'nullable|in:budget_meals,budget_meeting_package',
            'auto_enroll_missing' => 'nullable|boolean',
            'row_overrides' => 'nullable|array',
            'rows' => 'required|array|min:1',
            'rows.*.amounts' => 'nullable|array',
            'rows.*.amounts.*' => 'nullable|numeric|min:0',
        ]);

        $result = $this->excelImport->processBudgetImport(
            $program,
            $request->input('rows', []),
            $validated['mode'],
            $validated['replace_strategy'] ?? 'replace',
            $validated['meals_package_target'] ?? 'budget_meals',
            (bool) ($validated['auto_enroll_missing'] ?? true),
            $validated['row_overrides'] ?? [],
            $request->user()
        );

        return response()->json($result);
    }

    /**
     * Normalize program materials array with integer day values and optional module link.
     *
     * @param  array<int, array<string, mixed>>  $materials
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeProgramMaterials(array $materials): array
    {
        $enriched = collect($materials)
            ->filter(fn ($m) => ! empty($m['material_name']) || ! empty($m['topic']) || ! empty($m['material_code']))
            ->values()
            ->map(function ($m, $idx) {
                $trainingMaterialId = ! empty($m['training_material_id']) ? (int) $m['training_material_id'] : null;
                $materialCode = trim((string) ($m['material_code'] ?? ('MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT))));
                $materialName = trim((string) ($m['material_name'] ?? $m['topic'] ?? ''));

                if (! $trainingMaterialId && $materialName !== '') {
                    $existing = TrainingMaterial::whereRaw('LOWER(name) = ?', [mb_strtolower($materialName)])->first();
                    if (! $existing) {
                        $codeToUse = $materialCode;
                        if ($codeToUse === '' || TrainingMaterial::withTrashed()->where('code', $codeToUse)->exists()) {
                            $count = TrainingMaterial::withTrashed()->count() + 1;
                            $codeToUse = 'MAT-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT);
                            while (TrainingMaterial::withTrashed()->where('code', $codeToUse)->exists()) {
                                $count++;
                                $codeToUse = 'MAT-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT);
                            }
                        }
                        $existing = TrainingMaterial::create([
                            'code' => $codeToUse,
                            'name' => $materialName,
                            'is_active' => true,
                        ]);
                    }
                    $trainingMaterialId = $existing->id;
                    $materialCode = $existing->code;
                }

                return array_merge($m, [
                    'training_material_id' => $trainingMaterialId,
                    'material_code' => $materialCode,
                    'material_name' => $materialName,
                    'day' => max(1, (int) ($m['day'] ?? 1)),
                    'trainer_name' => ! empty($m['trainer_name']) ? trim((string) $m['trainer_name']) : null,
                ]);
            })
            ->all();

        return $this->materialSync->normalizeProgramMaterials($enriched);
    }

    /**
     * Normalize unique target job positions array.
     *
     * @param  array<int, mixed>  $positions
     * @return array<int, string>
     */
    private function sanitizeTargetPositions(array $positions): array
    {
        return collect($positions)
            ->map(fn ($p) => is_string($p) ? trim($p) : trim((string) ($p['jabatan'] ?? $p['name'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Normalize competencies attached to a program (resolving latest level/name from Master Kompetensi when id is present).
     *
     * @param  array<int, array<string, mixed>>  $competencies
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeCompetencies(array $competencies): array
    {
        $ids = collect($competencies)->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $masterMap = $ids->isNotEmpty()
            ? Competency::whereIn('id', $ids)->get()->keyBy('id')
            : collect();

        return collect($competencies)
            ->filter(fn ($c) => is_array($c) && (! empty($c['id']) || ! empty($c['name']) || ! empty($c['code'])))
            ->map(function ($c) use ($masterMap) {
                $id = ! empty($c['id']) ? (int) $c['id'] : null;
                $master = $id ? $masterMap->get($id) : null;
                $level = (int) ($master?->level ?? $c['level'] ?? 1);
                $level = max(1, min(4, $level));
                $weight = round(max(1.0, min(100.0, (float) ($c['weight'] ?? 100))), 2);

                return [
                    'id' => $id,
                    'code' => trim((string) ($master?->code ?? $c['code'] ?? '')),
                    'name' => trim((string) ($master?->name ?? $c['name'] ?? '')),
                    'level' => $level,
                    'level_label' => trim((string) ($master?->level_label ?? $c['level_label'] ?? Competency::resolveLevelLabel($level))),
                    'cluster' => $master?->cluster ?? ($c['cluster'] ?? null),
                    'weight' => $weight,
                ];
            })
            ->unique(fn ($c) => $c['id'] ? 'id_'.$c['id'] : 'code_'.$c['code'].'_'.$c['name'])
            ->values()
            ->all();
    }

    /**
     * Filter and normalize custom additional budget rows.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeBudgetItems(array $items): array
    {
        return collect($items)
            ->filter(function ($item) {
                if (! is_array($item)) {
                    return false;
                }
                $desc = trim((string) ($item['description'] ?? ''));
                $sub = (float) ($item['subtotal'] ?? 0);
                $qty = (float) ($item['quantity'] ?? 1);
                $unitPrice = (float) ($item['unit_price'] ?? 0);

                return $desc !== '' && ($sub > 0 || ($qty * $unitPrice) > 0);
            })
            ->values()
            ->all();
    }

    /**
     * Auto-create (and optionally sync) the single unlimited class for an Open for All program.
     *
     * @param  array<int, array<string, mixed>>  $participants
     */
    private function ensureOpenForAllSingleClass(
        TrainingProgram $program,
        mixed $user,
        array $participants = [],
        bool $syncExisting = false
    ): TrainingClass {
        $existingClass = TrainingClass::where('program_id', $program->id)
            ->orderBy('id')
            ->first();

        $startDate = $program->start_date ? Carbon::parse($program->start_date)->toDateString() : now()->toDateString();
        $endDate = $program->end_date ? Carbon::parse($program->end_date)->toDateString() : $startDate;
        if (Carbon::parse($endDate)->lt(Carbon::parse($startDate))) {
            $endDate = $startDate;
        }

        if (! $existingClass) {
            $progCodeClean = preg_replace('/[^A-Za-z0-9]/', '', (string) $program->program_code);
            $year = $program->year ?: (int) date('Y');
            $baseCode = 'CLS-'.$year.'-'.substr($progCodeClean, -6).'-ALL';
            $classCode = $baseCode;
            $suffix = 2;
            while (TrainingClass::where('class_code', $classCode)->exists()) {
                $classCode = $baseCode.$suffix++;
            }

            $existingClass = TrainingClass::create([
                'program_id' => $program->id,
                'tna_proposal_id' => $program->tna_proposal_id,
                'class_code' => $classCode,
                'pic_name' => $user?->name ?? 'Staff HC Training',
                'pic_user_ids' => $user?->id ? [(int) $user->id] : null,
                'batch_name' => $program->title,
                'method' => $program->method ?: 'In-Classroom',
                'start_date' => $startDate,
                'end_date' => $endDate,
                'daily_schedule' => '08:30 - 16:30 WIB',
                'duration_hours' => (float) ($program->duration_hours ?? 8),
                'duration_days' => (int) ($program->duration_days ?? max(1, Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) + 1)),
                'location_or_url' => $program->location ?: 'BWS Corporate Learning Center',
                'max_quota' => null,
                'is_unlimited' => true,
                'enrolled_count' => 0,
                'trainer_name' => $program->facilitator ?: 'Tim Fasilitator BWS',
                'passing_grade' => (int) ($program->passing_grade ?? 70),
                'description' => "Kelas Open for All untuk program {$program->title}",
                'documents' => [],
                'documentation_photos' => [],
                'evaluation_config' => [],
                'dual_control_status' => 'PENDING_CHECKER',
                'maker_id' => $user?->id ?? 1,
                'is_attendance_open' => true,
            ]);

            $enrolledCount = 0;
            foreach ($participants as $p) {
                if (empty($p['name'])) {
                    continue;
                }
                ClassEnrollment::create([
                    'participant_code' => $p['participant_code'] ?? app(ParticipantScoringService::class)->generateParticipantCode(),
                    'training_class_id' => $existingClass->id,
                    'user_id' => $p['user_id'] ?? null,
                    'nik' => $p['nik'] ?? null,
                    'participant_name' => $p['name'],
                    'department' => $p['department'] ?? ($program->department ?? 'Operations'),
                    'branch' => $p['branch'] ?? 'Kantor Pusat BWS',
                    'position' => $p['position'] ?? 'Staff',
                    'attendance_status' => 'REGISTERED',
                    'completion_status' => 'NOT_STARTED',
                    'attendance_percentage' => 0,
                ]);
                $enrolledCount++;
            }
            if ($enrolledCount > 0) {
                $existingClass->update(['enrolled_count' => $enrolledCount]);
            }

            $this->syncProgramMaterialsToSingleClass($program, $existingClass);
        } elseif ($syncExisting) {
            $existingClass->update([
                'batch_name' => $existingClass->batch_name ?: $program->title,
                'method' => $program->method ?: $existingClass->method,
                'start_date' => $program->start_date ? $startDate : $existingClass->start_date,
                'end_date' => $program->end_date ? $endDate : $existingClass->end_date,
                'duration_hours' => (float) ($program->duration_hours ?? $existingClass->duration_hours ?? 8),
                'duration_days' => (int) ($program->duration_days ?? $existingClass->duration_days ?? 1),
                'location_or_url' => $program->location ?: $existingClass->location_or_url,
                'trainer_name' => $program->facilitator ?: $existingClass->trainer_name,
                'passing_grade' => (int) ($program->passing_grade ?? $existingClass->passing_grade ?? 70),
                'max_quota' => null,
                'is_unlimited' => true,
            ]);

            $this->syncProgramMaterialsToSingleClass($program, $existingClass);
        }

        return $existingClass;
    }

    /**
     * Sync materials configured at Program level into ClassSession records of its Open-for-All single class.
     */
    private function syncProgramMaterialsToSingleClass(TrainingProgram $program, TrainingClass $class): void
    {
        if ($class->sessions()->exists()) {
            return;
        }
        $progMaterials = is_array($program->materials) ? $program->materials : [];
        $existingSessions = $class->sessions()->orderBy('session_number')->get();

        // Preload default facilitators for referenced materials
        $matIds = collect($progMaterials)->pluck('training_material_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        $masterMaterials = ! empty($matIds)
            ? TrainingMaterial::with('facilitators:id,name')->whereIn('id', $matIds)->get()->keyBy('id')
            : collect();

        $baseDate = $class->start_date ? Carbon::parse($class->start_date) : now();

        $class->sessions()->delete();
        foreach ($progMaterials as $idx => $pm) {
            $matId = ! empty($pm['training_material_id']) ? (int) $pm['training_material_id'] : null;
            $topic = trim((string) ($pm['material_name'] ?? $pm['material_code'] ?? ('Materi '.($idx + 1))));
            $day = max(1, (int) ($pm['day'] ?? 1));

            $matchedExisting = $existingSessions->first(function ($s) use ($matId, $topic) {
                if ($matId && (int) $s->training_material_id === $matId) {
                    return true;
                }

                return $topic !== '' && strcasecmp((string) $s->topic, $topic) === 0;
            });

            $masterFacName = $matId ? $masterMaterials->get($matId)?->facilitators?->first()?->name : null;
            $trainerName = trim((string) ($pm['trainer_name'] ?? ''))
                ?: ($matchedExisting?->trainer_name ?: ($masterFacName ?: ($program->facilitator ?: $class->trainer_name)));

            $sessionDate = $matchedExisting?->session_date
                ? Carbon::parse($matchedExisting->session_date)->toDateString()
                : $baseDate->copy()->addDays($day - 1)->toDateString();

            ClassSession::create([
                'training_class_id' => $class->id,
                'training_material_id' => $matId,
                'session_number' => $idx + 1,
                'session_name' => $topic,
                'session_date' => $sessionDate,
                'start_time' => $matchedExisting?->start_time ?? '08:30',
                'end_time' => $matchedExisting?->end_time ?? '16:30',
                'topic' => $topic,
                'day' => $day,
                'trainer_name' => $trainerName,
                'location_or_url' => $matchedExisting?->location_or_url ?? $class->location_or_url,
            ]);
        }
    }

    /**
     * Ensure program end date is not earlier than start date when both are specified.
     */
    private function validateDatePeriod(?string $startDate, ?string $endDate): void
    {
        if (empty($startDate) || empty($endDate)) {
            return;
        }

        if (Carbon::parse($endDate)->startOfDay()->lt(Carbon::parse($startDate)->startOfDay())) {
            throw ValidationException::withMessages([
                'end_date' => [
                    'Tanggal selesai program tidak boleh lebih awal dari tanggal mulai (Date Period).',
                ],
            ]);
        }
    }
}
