<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApprovalHistory;
use App\Models\ApprovalModule;
use App\Models\AuditLog;
use App\Models\BiCategory;
use App\Models\Category;
use App\Models\ClassEnrollment;
use App\Models\ClassSession;
use App\Models\Competency;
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
use App\Services\ProgramBudgetSyncService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProgramApiController extends Controller
{
    public function __construct(private readonly ProgramBudgetSyncService $budgetSync) {}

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
            ->withCount(['budgetItems', 'participants', 'classes'])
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
                $q->withCount(['sessions', 'enrollments'])->orderByDesc('id');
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
            'competencies' => 'nullable|array',
            'competencies.*.id' => 'nullable|integer',
            'competencies.*.code' => 'nullable|string|max:50',
            'competencies.*.name' => 'nullable|string|max:180',
            'competencies.*.level' => 'nullable|integer|min:1|max:4',
            'competencies.*.level_label' => 'nullable|string|max:80',
        ]);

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
            $docPath = $file->store('attachments/programs', 'public');
        } elseif (! empty($docName)) {
            $docPath = 'attachments/programs/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $docName);
        }

        $doc1Path = null;
        $doc1Name = $validated['doc1_name'] ?? null;
        if ($request->hasFile('doc1')) {
            $file = $request->file('doc1');
            $doc1Name = $file->getClientOriginalName();
            $doc1Path = $file->store('attachments/programs', 'public');
        } elseif ($doc1Name) {
            $doc1Path = 'attachments/programs/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $doc1Name);
        }

        $doc2Path = null;
        $doc2Name = $validated['doc2_name'] ?? null;
        if ($request->hasFile('doc2')) {
            $file = $request->file('doc2');
            $doc2Name = $file->getClientOriginalName();
            $doc2Path = $file->store('attachments/programs', 'public');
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
                    'classes' => fn ($q) => $q->withCount(['sessions', 'enrollments'])->orderByDesc('id'),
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
            'has_competencies' => 'nullable',
            'competencies' => 'nullable|array',
            'competencies.*.id' => 'nullable|integer',
            'competencies.*.code' => 'nullable|string|max:50',
            'competencies.*.name' => 'nullable|string|max:180',
            'competencies.*.level' => 'nullable|integer|min:1|max:4',
            'competencies.*.level_label' => 'nullable|string|max:80',
        ]);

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
                $program->approval_doc_path = $file->store('attachments/programs', 'public');
            }
            if ($request->hasFile('doc1')) {
                $file = $request->file('doc1');
                $program->doc1_name = $file->getClientOriginalName();
                $program->doc1_path = $file->store('attachments/programs', 'public');
            }
            if ($request->has('doc1_remarks')) {
                $program->doc1_remarks = $request->input('doc1_remarks');
            }
            if ($request->hasFile('doc2')) {
                $file = $request->file('doc2');
                $program->doc2_name = $file->getClientOriginalName();
                $program->doc2_path = $file->store('attachments/programs', 'public');
            }

            if ($request->has('materials')) {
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
                $this->ensureOpenForAllSingleClass($program, $user, [], true);
            } else {
                TrainingClass::where('program_id', $program->id)
                    ->where('is_unlimited', true)
                    ->whereNull('max_quota')
                    ->update([
                        'is_unlimited' => false,
                        'max_quota' => max(1, (int) ($program->target_participants_count ?? 25)),
                    ]);
            }

            $freshProgram = $this->budgetSync->recalculateProgramBudgets($program);
            $freshProgram->load([
                'tnaProposal',
                'tnaItem',
                'budgetItems',
                'participants',
                'classes' => fn ($q) => $q->withCount(['sessions', 'enrollments'])->orderByDesc('id'),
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
                $this->ensureOpenForAllSingleClass($program, $user, [], true);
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
        $oldStatus = $program->status;
        $oldStep = $program->current_step_order;

        if (! $program->approval_doc_path) {
            return response()->json(['message' => 'Program ini tidak memiliki dokumen lampiran fisik.'], 404);
        }

        if (Storage::disk('public')->exists($program->approval_doc_path)) {
            $path = Storage::disk('public')->path($program->approval_doc_path);

            return response()->download($path, $program->approval_doc_name ?: 'Dokumen_Pengesahan_Program.pdf');
        }

        // Dummy generated stream jika berkas simulasi
        $safeName = preg_replace('/[^A-Za-z0-9_\-\.]/', '', $program->approval_doc_name ?: 'Dokumen_Pengesahan_Program.pdf');
        $dummyDir = storage_path('app/public/attachments/programs');
        if (! file_exists($dummyDir)) {
            mkdir($dummyDir, 0755, true);
        }
        $fallbackPath = $dummyDir.'/'.$safeName;
        if (! file_exists($fallbackPath)) {
            $content = "%PDF-1.4\n%BWS Learning Integrated System (LIS) - Official Approval Document\nProgram: {$program->program_code}\nTitle: {$program->title}\nBudget: Rp ".number_format((float) $program->total_budget, 0, ',', '.')."\nSigner: {$program->approval_doc_signer}\nStatus: {$program->status}\n%%EOF";
            file_put_contents($fallbackPath, $content);
        }

        return response()->download($fallbackPath, $safeName);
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

        if ($program->status === 'APPROVED' && ! $isSuperAdmin) {
            return response()->json([
                'message' => 'Program kerja yang telah Disetujui Final tidak dapat dihapus.',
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
            'rows' => 'required|array',
            'rows.*.class_enrollment_id' => 'required|integer|exists:class_enrollments,id',
            'rows.*.budgets' => 'required|array',
        ]);

        $schema = collect($this->budgetSync->getBudgetSchema($program))->keyBy('key');
        $enrollments = ClassEnrollment::whereIn('training_class_id', $program->classes()->pluck('id'))
            ->get()
            ->keyBy('id');

        DB::transaction(function () use ($program, $validated, $schema, $enrollments) {
            foreach ($validated['rows'] as $row) {
                $enrollId = (int) $row['class_enrollment_id'];
                $enrollment = $enrollments->get($enrollId);
                if (! $enrollment) {
                    continue;
                }

                $karyawanId = null;
                if (! empty($enrollment->nik)) {
                    $karyawanId = Karyawan::where('nik', $enrollment->nik)->value('karyawan_id');
                }

                foreach ($row['budgets'] as $budgetKey => $rawAmount) {
                    if (! $schema->has($budgetKey)) {
                        continue;
                    }
                    $colMeta = $schema->get($budgetKey);
                    $amount = max(0, (float) ($rawAmount ?? 0));

                    if ($amount <= 0) {
                        ProgramEmployeeBudget::where('class_enrollment_id', $enrollId)
                            ->where('budget_key', $budgetKey)
                            ->delete();
                    } else {
                        ProgramEmployeeBudget::updateOrCreate(
                            [
                                'class_enrollment_id' => $enrollId,
                                'budget_key' => $budgetKey,
                            ],
                            [
                                'training_program_id' => $program->id,
                                'training_class_id' => $enrollment->training_class_id,
                                'karyawan_id' => $karyawanId,
                                'nik' => $enrollment->nik,
                                'employee_name' => $enrollment->participant_name ?: ($enrollment->nik ?? 'Peserta'),
                                'program_budget_item_id' => $colMeta['program_budget_item_id'] ?? null,
                                'amount' => $amount,
                            ]
                        );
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
            'message' => 'Anggaran per karyawan berhasil disimpan dan dirangkum ke RAB program.',
            'program' => $freshProgram,
        ]));
    }

    /**
     * Normalize program materials array with integer day values.
     *
     * @param  array<int, array<string, mixed>>  $materials
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeProgramMaterials(array $materials): array
    {
        return collect($materials)
            ->filter(fn ($m) => ! empty($m['material_name']) || ! empty($m['material_code']))
            ->values()
            ->map(function ($m, $idx) {
                $trainingMaterialId = ! empty($m['training_material_id']) ? (int) $m['training_material_id'] : null;
                $materialCode = trim((string) ($m['material_code'] ?? ('MAT-'.str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT))));
                $materialName = trim((string) ($m['material_name'] ?? ''));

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

                return [
                    'training_material_id' => $trainingMaterialId,
                    'material_code' => $materialCode,
                    'material_name' => $materialName,
                    'day' => max(1, (int) ($m['day'] ?? 1)),
                    'trainer_name' => ! empty($m['trainer_name']) ? trim((string) $m['trainer_name']) : null,
                ];
            })
            ->all();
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

                return [
                    'id' => $id,
                    'code' => trim((string) ($master?->code ?? $c['code'] ?? '')),
                    'name' => trim((string) ($master?->name ?? $c['name'] ?? '')),
                    'level' => $level,
                    'level_label' => trim((string) ($master?->level_label ?? $c['level_label'] ?? Competency::resolveLevelLabel($level))),
                    'cluster' => $master?->cluster ?? ($c['cluster'] ?? null),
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
}
