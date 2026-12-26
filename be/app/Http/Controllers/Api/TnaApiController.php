<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApprovalHistory;
use App\Models\ApprovalModule;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ClassEnrollment;
use App\Models\ClassSession;
use App\Models\FinancialTransaction;
use App\Models\FiscalYear;
use App\Models\SubCategory;
use App\Models\TnaBudgetTransfer;
use App\Models\TnaItem;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Support\PrivateStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TnaApiController extends Controller
{
    /**
     * GET /api/tna
     * Mengambil daftar usulan TNA beserta ringkasan status multi-approval
     */
    public function index(Request $request): JsonResponse
    {
        $query = TnaProposal::with(['items.category', 'items.subCategory', 'proposer', 'fiscalYear'])
            ->orderByDesc('year');

        if ($request->filled('year') && $request->year !== 'ALL') {
            $query->where('year', (int) $request->year);
        }

        if ($request->filled('department') && $request->department !== 'ALL') {
            $query->where('department', $request->department);
        }

        if ($request->filled('status') && $request->status !== 'ALL') {
            $query->where('status', $request->status);
        }

        if ($request->filled('tna_status') && $request->tna_status !== 'ALL') {
            $query->where('tna_status', $request->tna_status);
        }

        $proposals = $query->get();

        $stats = [
            'total_proposals' => $proposals->count(),
            'total_requested' => (float) $proposals->sum('total_budget_requested'),
            'total_realization' => (float) $proposals->sum('realization_amount'),
            'total_approved' => (float) $proposals->where('status', 'APPROVED')->sum('total_budget_approved'),
            'total_items_count' => (int) $proposals->sum(fn ($p) => $p->items->count()),
        ];

        return response()->json([
            'proposals' => $proposals,
            'stats' => $stats,
        ]);
    }

    /**
     * GET /api/tna/{id}
     * Mengambil detail lengkap dokumen TNA, rincian kompetensi, dan alur multi-approval
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $proposal = TnaProposal::with(['items.category', 'items.subCategory', 'proposer', 'approver', 'approvalHistories.approver', 'fiscalYear', 'budgetTransfers.transferredBy'])
            ->findOrFail($id);

        $tnaModule = ApprovalModule::where('module_code', 'tna')->first();
        $flowSteps = $tnaModule ? $tnaModule->flowSteps()->where('is_active', true)->orderBy('step_order')->get() : collect();

        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        // Cari step aktif saat ini
        $currentStep = $flowSteps->firstWhere('step_order', $proposal->current_step_order);

        // Apakah user saat ini berhak melakukan approval pada step ini?
        $canApprove = false;
        if (in_array($proposal->status, ['SUBMITTED', 'CHECKER_REVIEW', 'APPROVER_REVIEW'])) {
            if ($isSuperAdmin) {
                $canApprove = true;
            } elseif ($currentStep && $currentStep->role_name === $userRole) {
                $canApprove = true;
            } elseif ($user?->hasAccess('tna/approve') || ($currentStep && (int) $currentStep->step_order === 1 && $user?->hasAccess('tna/review'))) {
                $canApprove = true;
            }
        }

        $isProposer = ($user && $user->id === $proposal->proposed_by);

        return response()->json([
            'proposal' => $proposal,
            'flowSteps' => $flowSteps,
            'currentStep' => $currentStep,
            'canApprove' => $canApprove,
            'isProposer' => $isProposer,
        ]);
    }

    /**
     * POST /api/tna
     * Menyimpan usulan TNA baru (DRAFT atau diajukan langsung ke Multi-Approval)
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'department' => 'nullable|string|max:100',
            'year' => 'required|integer|min:2020|max:2040',
            'tna_status' => 'nullable|in:Aktif,Closed',
            'minimum_regulator_investment' => 'nullable|numeric|min:0',
            'realization_amount' => 'nullable|numeric|min:0',
            'priority' => 'nullable|in:Critical,High,Medium,Low',
            'target_quarter' => 'nullable|string|max:50',
            'strategic_objective' => 'nullable|string',
            'is_submit' => 'nullable|boolean',
            'attachment' => 'nullable|file|max:15360',
            'attachment_name' => 'nullable|string|max:255',
            'attachment_size' => 'nullable|integer',
            'items' => 'required|array|min:1',
            'items.*.category_id' => 'nullable|exists:categories,id',
            'items.*.category_name' => 'nullable|string',
            'items.*.sub_category_id' => 'nullable|exists:sub_categories,id',
            'items.*.sub_category_name' => 'nullable|string',
            'items.*.budget' => 'nullable|numeric|min:0',
            'items.*.realization_amount' => 'nullable|numeric|min:0',
            'items.*.execution_quarter' => 'nullable|string|max:50',
            'items.*.target_participants_count' => 'nullable|integer|min:1',
            'items.*.job_family' => 'nullable|string|max:100',
            'items.*.competency_gap' => 'nullable|string',
            'items.*.recommended_program' => 'nullable|string',
            'items.*.training_type' => 'nullable|string|max:100',
            'items.*.target_audience' => 'nullable|string',
            'items.*.cost_per_participant' => 'nullable|numeric|min:0',
            'items.*.urgency' => 'nullable|in:Critical,High,Medium,Low',
            'items.*.impact_kpi' => 'nullable|string',
        ]);

        $year = (int) $validated['year'];
        $existing = TnaProposal::where('year', $year)->first();
        if ($existing) {
            return response()->json([
                'message' => "TNA untuk Tahun Anggaran {$year} sudah terdaftar ({$existing->proposal_code}). Dalam 1 tahun anggaran hanya terdapat 1 dokumen TNA Induk.",
                'proposal_id' => $existing->id,
            ], 422);
        }

        $user = $request->user();
        $department = $validated['department'] ?? 'Human Capital & Corporate Academy';
        $strategicObjective = $validated['strategic_objective'] ?? "Rencana Induk Kebutuhan Diklat & Kompetensi Perbankan Tahun {$year}";

        // Handle File Attachment
        $attachmentPath = null;
        $attachmentName = $validated['attachment_name'] ?? null;
        $attachmentSize = $validated['attachment_size'] ?? null;

        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            $attachmentName = $file->getClientOriginalName();
            $attachmentSize = $file->getSize();
            $attachmentPath = PrivateStorage::store($file, 'attachments/tna');
        } elseif ($attachmentName && ! $attachmentPath) {
            $attachmentPath = 'attachments/tna/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $attachmentName);
        }

        // Find fiscal year and ensure it is active/open
        $fiscalYear = FiscalYear::where('year', $year)->first();
        if ($fiscalYear && $fiscalYear->status === 'TUTUP_BUKU') {
            return response()->json([
                'message' => "Tahun Anggaran {$year} berstatus Non-Aktif / Tutup Buku dan tidak dapat dipanggil di usulan TNA.",
            ], 422);
        }

        // Validate that no inactive Master Category is used
        if ($inactiveName = $this->findInactiveCategoryInItems($validated['items'])) {
            return response()->json([
                'message' => "Kategori '{$inactiveName}' berstatus Non-Aktif di Master Kategori dan tidak dapat dipilih pada usulan TNA.",
            ], 422);
        }

        // Hitung total anggaran
        $totalRequested = 0;
        foreach ($validated['items'] as &$item) {
            $budget = isset($item['budget']) ? (float) $item['budget'] : (float) ($item['estimated_cost'] ?? (($item['target_participants_count'] ?? 1) * ($item['cost_per_participant'] ?? 0)));
            $item['budget'] = $budget;
            $item['estimated_cost'] = $budget;
            $totalRequested += $budget;
        }

        $proposalCode = 'TNA-'.$year.'-BWS';
        $isSubmit = $request->boolean('is_submit', true);
        $status = $isSubmit ? 'SUBMITTED' : 'DRAFT';
        $badge = $isSubmit ? 'Menunggu Review HCBP' : 'Draft Usulan';
        $priority = $validated['priority'] ?? 'High';
        $targetQuarter = $validated['target_quarter'] ?? 'Q1 - Q4 '.$year;

        try {
            DB::beginTransaction();

            $proposal = TnaProposal::create([
                'proposal_code' => $proposalCode,
                'department' => $department,
                'year' => $year,
                'fiscal_year_id' => $fiscalYear?->id,
                'proposed_by' => $user?->id ?? 1,
                'priority' => $priority,
                'total_budget_requested' => $totalRequested,
                'total_budget_approved' => null,
                'minimum_regulator_investment' => $validated['minimum_regulator_investment'] ?? 0,
                'realization_amount' => $validated['realization_amount'] ?? 0,
                'status' => $status,
                'tna_status' => $validated['tna_status'] ?? 'Aktif',
                'strategic_objective' => $strategicObjective,
                'target_quarter' => $targetQuarter,
                'current_step_order' => 1,
                'approval_status_badge' => $badge,
                'revision_count' => 0,
                'attachment_path' => $attachmentPath,
                'attachment_name' => $attachmentName,
                'attachment_size' => $attachmentSize,
            ]);

            // Cache Category & SubCategory lookups
            $allCats = Category::all()->keyBy('id');
            $allSubs = SubCategory::all()->keyBy('id');

            foreach ($validated['items'] as $item) {
                $catId = $item['category_id'] ?? null;
                $subId = $item['sub_category_id'] ?? null;

                $catObj = $catId ? $allCats->get($catId) : null;
                $subObj = $subId ? $allSubs->get($subId) : null;

                $catName = $item['category_name'] ?? ($catObj?->name ?? 'Operasional & Perbankan');
                if (! $catId && $catName) {
                    $matchedCat = $allCats->firstWhere('name', $catName);
                    if ($matchedCat) {
                        $catId = $matchedCat->id;
                    }
                }
                if (! $catId && $catName) {
                    $matchedCat = $allCats->firstWhere('name', $catName);
                    if ($matchedCat) {
                        $catId = $matchedCat->id;
                    }
                }
                $subName = $item['sub_category_name'] ?? ($subObj?->name ?? ($item['recommended_program'] ?? 'Program Diklat'));
                $compGap = $item['competency_gap'] ?? ($subObj?->target_competency ?? $subObj?->description ?? $subName);
                $execQ = $item['execution_quarter'] ?? 'Q1';
                $partCount = $item['target_participants_count'] ?? 10;
                $budget = $item['budget'] ?? 0;
                $costPerPart = $partCount > 0 ? round($budget / $partCount, 2) : $budget;

                TnaItem::create([
                    'tna_proposal_id' => $proposal->id,
                    'category_id' => $catId,
                    'category_name' => $catName,
                    'sub_category_id' => $subId,
                    'sub_category_name' => $subName,
                    'budget' => $budget,
                    'realization_amount' => (float) ($item['realization_amount'] ?? 0),
                    'job_family' => $item['job_family'] ?? $catName,
                    'competency_gap' => $compGap,
                    'recommended_program' => $item['recommended_program'] ?? $subName,
                    'training_type' => $item['training_type'] ?? 'In-House Training (Internal Academy)',
                    'target_audience' => $item['target_audience'] ?? 'Staff & Officer Divisi '.$proposal->department,
                    'target_participants_count' => $partCount,
                    'cost_per_participant' => $costPerPart,
                    'estimated_cost' => $budget,
                    'execution_quarter' => $execQ,
                    'urgency' => $item['urgency'] ?? $priority,
                    'impact_kpi' => $item['impact_kpi'] ?? 'Mendukung target kinerja divisi & audit regulasi',
                ]);
            }

            // Catat history jika langsung diajukan ke Multi-Approval
            if ($isSubmit) {
                ApprovalHistory::create([
                    'module_code' => 'tna',
                    'record_id' => $proposal->id,
                    'step_order' => 1,
                    'step_name' => "Pengajuan Dokumen TNA Divisi {$proposal->department}",
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $user->role_name ?? 'Dept Head',
                    'action' => 'SUBMITTED',
                    'notes' => "Usulan TNA resmi diajukan dengan {$proposal->items()->count()} kebutuhan diklat. Sasaran: {$proposal->strategic_objective}",
                    'approved_amount' => $totalRequested,
                    'action_at' => now(),
                ]);
            }

            AuditLog::record($isSubmit ? 'SUBMIT_TNA_PROPOSAL' : 'DRAFT_TNA_PROPOSAL', $proposal, null, $proposal->toArray());

            DB::commit();

            return response()->json([
                'message' => $isSubmit
                    ? "Usulan TNA {$proposalCode} berhasil diajukan ke Alur Multi-Approval (Step 1 HCBP)."
                    : "Draft usulan TNA {$proposalCode} berhasil disimpan.",
                'proposal' => $proposal->load('items'),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memproses usulan TNA: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Check if any item references an inactive Master Category.
     */
    private function findInactiveCategoryInItems(array $items, array $allowedExistingIds = [], array $allowedExistingNames = []): ?string
    {
        $allCats = Category::with('mainCategoryRef')->get();

        foreach ($items as $item) {
            $catId = $item['category_id'] ?? null;
            $catName = $item['category_name'] ?? null;

            $cat = $catId
                ? $allCats->firstWhere('id', (int) $catId)
                : ($catName ? $allCats->firstWhere('name', $catName) : null);

            if (! $cat) {
                continue;
            }

            $isCategoryActive = (bool) $cat->is_active && (! $cat->mainCategoryRef || (bool) $cat->mainCategoryRef->is_active);
            if ($isCategoryActive) {
                continue;
            }

            if (in_array($cat->id, $allowedExistingIds, true) || in_array($cat->name, $allowedExistingNames, true)) {
                continue;
            }

            return $cat->name;
        }

        return null;
    }

    /**
     * POST /api/tna/{id}/workflow-action
     * Otorisasi berjenjang TNA (APPROVE, REJECT, REQUEST_REVISION)
     */
    public function workflowAction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT,REQUEST_REVISION',
            'notes' => 'required|string|min:5',
            'approved_budget' => 'nullable|numeric|min:0',
        ]);

        $proposal = TnaProposal::with('items')->findOrFail($id);
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        $tnaModule = ApprovalModule::where('module_code', 'tna')->first();
        $flowSteps = $tnaModule ? $tnaModule->flowSteps()->where('is_active', true)->orderBy('step_order')->get() : collect();
        $currentStep = $flowSteps->firstWhere('step_order', $proposal->current_step_order);

        $hasRbacTnaApprove = $user && ($user->hasAccess('tna/approve') || ($currentStep && (int) $currentStep->step_order === 1 && $user->hasAccess('tna/review')));

        // Validasi otorisasi peran atau RBAC
        if (! $isSuperAdmin && ! $hasRbacTnaApprove && (! $currentStep || $currentStep->role_name !== $userRole)) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses otorisasi untuk tahapan approval saat ini ('.($currentStep?->step_name ?? 'N/A').').',
            ], 403);
        }

        try {
            DB::beginTransaction();

            $oldStatus = $proposal->status;
            $oldStep = $proposal->current_step_order;
            $decision = $validated['decision'];
            $notes = $validated['notes'];
            $stepOrder = $proposal->current_step_order;
            $stepName = $currentStep ? $currentStep->step_name : "Tahapan {$stepOrder}";

            if ($decision === 'APPROVE') {
                $approvedBudget = $validated['approved_budget'] ?? $proposal->total_budget_approved ?? $proposal->total_budget_requested;
                $proposal->total_budget_approved = $approvedBudget;

                // Cek apakah ada tahapan berikutnya
                $nextStep = $flowSteps->firstWhere('step_order', $stepOrder + 1);

                if ($nextStep) {
                    // Maju ke tahapan berikutnya
                    $proposal->current_step_order = $nextStep->step_order;
                    $proposal->status = 'CHECKER_REVIEW';
                    $proposal->approval_status_badge = "Menunggu {$nextStep->step_name}";
                } else {
                    // Tahapan Terakhir: FINAL APPROVED
                    $proposal->status = 'APPROVED';
                    $proposal->approval_status_badge = 'Disetujui Final (Kadiv HC)';
                    $proposal->approved_by = $user->id;
                    $proposal->approved_at = now();
                }

                ApprovalHistory::create([
                    'module_code' => 'tna',
                    'record_id' => $proposal->id,
                    'step_order' => $stepOrder,
                    'step_name' => $stepName,
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $userRole,
                    'action' => 'APPROVED',
                    'notes' => $notes,
                    'approved_amount' => $approvedBudget,
                    'action_at' => now(),
                ]);

                $msg = $nextStep
                    ? "Tahapan '{$stepName}' berhasil disetujui. Berkas diteruskan ke: {$nextStep->step_name}."
                    : "Usulan TNA {$proposal->proposal_code} telah disetujui secara FINAL dan resmi disahkan ke Annual Training Plan.";

            } elseif ($decision === 'REJECT') {
                $proposal->status = 'REJECTED';
                $proposal->approval_status_badge = 'Usulan Ditolak';
                $proposal->rejection_notes = $notes;

                ApprovalHistory::create([
                    'module_code' => 'tna',
                    'record_id' => $proposal->id,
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

                $msg = "Usulan TNA {$proposal->proposal_code} telah DITOLAK pada tahapan {$stepName}.";

            } else { // REQUEST_REVISION
                $proposal->status = 'REVISED';
                $proposal->approval_status_badge = 'Perlu Revisi Pengusul';
                $proposal->revision_count += 1;
                $proposal->rejection_notes = $notes;

                ApprovalHistory::create([
                    'module_code' => 'tna',
                    'record_id' => $proposal->id,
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

                $msg = "Permintaan revisi berhasil dikirimkan kembali kepada pengusul ({$proposal->department}).";
            }

            $proposal->save();

            AuditLog::record('WORKFLOW_'.$decision.'_TNA', $proposal, [
                'status' => $oldStatus,
                'current_step_order' => $oldStep,
            ], [
                'proposal_code' => $proposal->proposal_code,
                'step' => $stepName,
                'decision' => $decision,
                'status' => $proposal->status,
                'current_step_order' => $proposal->current_step_order,
                'notes' => $notes,
            ]);

            DB::commit();

            return response()->json([
                'message' => $msg,
                'proposal' => $proposal->fresh(['items', 'proposer', 'approver', 'approvalHistories.approver']),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memproses aksi otorisasi: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * PUT/POST /api/tna/{id}
     * Memperbarui / merevisi dokumen usulan TNA dan rincian tabel kebutuhannya
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $proposal = TnaProposal::findOrFail($id);
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        // Hanya boleh diedit jika belum APPROVED final, atau oleh Super Admin
        if ($proposal->status === 'APPROVED' && ! $isSuperAdmin) {
            return response()->json([
                'message' => 'Dokumen TNA yang telah berstatus Disetujui Final (APPROVED) tidak dapat diubah.',
            ], 422);
        }

        $validated = $request->validate([
            'department' => 'sometimes|required|string|max:100',
            'year' => 'sometimes|required|integer|min:2020|max:2040',
            'tna_status' => 'nullable|in:Aktif,Closed',
            'minimum_regulator_investment' => 'nullable|numeric|min:0',
            'priority' => 'nullable|in:Critical,High,Medium,Low',
            'target_quarter' => 'nullable|string|max:50',
            'strategic_objective' => 'sometimes|required|string',
            'is_submit' => 'nullable|boolean',
            'attachment' => 'nullable|file|max:15360',
            'attachment_name' => 'nullable|string|max:255',
            'attachment_size' => 'nullable|integer',
            'items' => 'required|array|min:1',
            'items.*.category_id' => 'nullable|exists:categories,id',
            'items.*.category_name' => 'nullable|string',
            'items.*.sub_category_id' => 'nullable|exists:sub_categories,id',
            'items.*.sub_category_name' => 'nullable|string',
            'items.*.budget' => 'nullable|numeric|min:0',
            'items.*.realization_amount' => 'nullable|numeric|min:0',
            'items.*.recommended_program' => 'nullable|string',
            'items.*.job_family' => 'nullable|string|max:100',
            'items.*.competency_gap' => 'nullable|string',
            'items.*.training_type' => 'nullable|string|max:100',
            'items.*.target_audience' => 'nullable|string',
            'items.*.cost_per_participant' => 'nullable|numeric|min:0',
            'items.*.urgency' => 'nullable|in:Critical,High,Medium,Low',
            'items.*.impact_kpi' => 'nullable|string',
            'items.*.execution_quarter' => 'nullable|string|max:50',
            'items.*.target_participants_count' => 'nullable|integer|min:1',
        ]);

        try {
            DB::beginTransaction();

            $oldProposal = $proposal->toArray();
            $isSubmit = $request->boolean('is_submit', false);

            // Reject newly added or newly selected inactive Master Categories
            $existingCatIds = $proposal->items()->pluck('category_id')->filter()->all();
            $existingCatNames = $proposal->items()->pluck('category_name')->filter()->all();
            if ($inactiveName = $this->findInactiveCategoryInItems($validated['items'], $existingCatIds, $existingCatNames)) {
                return response()->json([
                    'message' => "Kategori '{$inactiveName}' berstatus Non-Aktif di Master Kategori dan tidak dapat dipanggil di TNA.",
                ], 422);
            }

            if (isset($validated['department'])) {
                $proposal->department = $validated['department'];
            }
            if (isset($validated['year'])) {
                $proposal->year = $validated['year'];
            }
            if (isset($validated['priority'])) {
                $proposal->priority = $validated['priority'];
            }
            if (isset($validated['target_quarter'])) {
                $proposal->target_quarter = $validated['target_quarter'];
            }
            if (isset($validated['strategic_objective'])) {
                $proposal->strategic_objective = $validated['strategic_objective'];
            }
            if (isset($validated['tna_status'])) {
                $proposal->tna_status = $validated['tna_status'];
            }
            if (array_key_exists('minimum_regulator_investment', $validated)) {
                $proposal->minimum_regulator_investment = (float) ($validated['minimum_regulator_investment'] ?? 0);
            }

            // Handle Fiscal Year
            if (isset($validated['year'])) {
                $fy = FiscalYear::where('year', $validated['year'])->first();
                if ($fy) {
                    $proposal->fiscal_year_id = $fy->id;
                }
            }

            // Handle File Attachment
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $proposal->attachment_name = $file->getClientOriginalName();
                $proposal->attachment_size = $file->getSize();
                $proposal->attachment_path = PrivateStorage::store($file, 'attachments/tna');
            } elseif (! empty($validated['attachment_name']) && ! $proposal->attachment_path) {
                $proposal->attachment_name = $validated['attachment_name'];
                $proposal->attachment_size = $validated['attachment_size'] ?? 102400;
                $proposal->attachment_path = 'attachments/tna/'.uniqid().'_'.preg_replace('/[^A-Za-z0-9_\-\.]/', '', $validated['attachment_name']);
            }

            // Hitung ulang total budget requested & realization dari item baru
            $totalRequested = collect($validated['items'])->sum(function ($i) {
                return (float) ($i['budget'] ?? 0);
            });
            $totalRealization = collect($validated['items'])->sum(function ($i) {
                return (float) ($i['realization_amount'] ?? 0);
            });
            $proposal->total_budget_requested = $totalRequested;
            if ($totalRealization > 0) {
                $proposal->realization_amount = $totalRealization;
            } elseif (isset($validated['realization_amount'])) {
                $proposal->realization_amount = (float) $validated['realization_amount'];
            }

            // Jika diajukan ulang (re-submit setelah revisi)
            if ($isSubmit) {
                $proposal->status = 'SUBMITTED';
                $proposal->current_step_order = 1;
                $proposal->approval_status_badge = 'Diajukan Ulang (Menunggu Reviewer 1 HCBP)';
                $proposal->rejection_notes = null; // Clear catatan penolakan lama setelah diperbaiki
            }

            $proposal->save();

            // Re-populate Items: Delete old items and insert updated items
            $proposal->items()->delete();

            $allCats = Category::all()->keyBy('id');
            $allSubs = SubCategory::all()->keyBy('id');

            foreach ($validated['items'] as $item) {
                $catId = $item['category_id'] ?? null;
                $subId = $item['sub_category_id'] ?? null;

                $catObj = $catId ? $allCats->get($catId) : null;
                $subObj = $subId ? $allSubs->get($subId) : null;

                $catName = $item['category_name'] ?? ($catObj?->name ?? 'Operasional & Perbankan');
                if (! $catId && $catName) {
                    $matchedCat = $allCats->firstWhere('name', $catName);
                    if ($matchedCat) {
                        $catId = $matchedCat->id;
                    }
                }
                $subName = $item['sub_category_name'] ?? ($subObj?->name ?? 'Program Diklat');
                $compGap = $item['competency_gap'] ?? ($subObj?->target_competency ?? $subObj?->description ?? $subName);
                $execQ = $item['execution_quarter'] ?? 'Q1';
                $partCount = $item['target_participants_count'] ?? 10;
                $budget = $item['budget'] ?? 0;
                $costPerPart = $partCount > 0 ? round($budget / $partCount, 2) : $budget;

                TnaItem::create([
                    'tna_proposal_id' => $proposal->id,
                    'category_id' => $catId,
                    'category_name' => $catName,
                    'sub_category_id' => $subId,
                    'sub_category_name' => $subName,
                    'budget' => $budget,
                    'realization_amount' => (float) ($item['realization_amount'] ?? 0),
                    'job_family' => $item['job_family'] ?? $catName,
                    'competency_gap' => $compGap,
                    'recommended_program' => $item['recommended_program'] ?? $subName,
                    'training_type' => $item['training_type'] ?? 'In-House Training (Internal Academy)',
                    'target_audience' => $item['target_audience'] ?? 'Staff & Officer Divisi '.$proposal->department,
                    'target_participants_count' => $partCount,
                    'cost_per_participant' => $costPerPart,
                    'estimated_cost' => $budget,
                    'execution_quarter' => $execQ,
                    'urgency' => $item['urgency'] ?? $proposal->priority,
                    'impact_kpi' => $item['impact_kpi'] ?? 'Mendukung target kinerja divisi & audit regulasi',
                ]);
            }

            // Catat history jika diajukan ulang
            if ($isSubmit) {
                ApprovalHistory::create([
                    'module_code' => 'tna',
                    'record_id' => $proposal->id,
                    'step_order' => 1,
                    'step_name' => "Pengajuan Ulang Dokumen TNA Divisi {$proposal->department}",
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_nik' => $user->nik,
                    'role_name' => $userRole ?: 'Dept Head',
                    'action' => 'RESUBMITTED',
                    'notes' => "Revisi usulan telah diperbaiki dengan {$proposal->items()->count()} rincian program diklat. Diajukan kembali ke alur Multi-Approval.",
                    'approved_amount' => $totalRequested,
                    'action_at' => now(),
                ]);
            }

            AuditLog::record($isSubmit ? 'RESUBMIT_TNA_PROPOSAL' : 'UPDATE_TNA_PROPOSAL', $proposal, $oldProposal, $proposal->fresh()->toArray());

            DB::commit();

            return response()->json([
                'message' => $isSubmit
                    ? "Usulan TNA {$proposal->proposal_code} berhasil diperbaiki dan diajukan ulang ke alur Multi-Approval."
                    : "Perubahan rincian usulan TNA {$proposal->proposal_code} berhasil disimpan.",
                'proposal' => $proposal->fresh(['items.category', 'items.subCategory', 'approvalHistories']),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal memperbarui usulan TNA: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * DELETE /api/tna/{id}
     * Menghapus (soft delete) dokumen usulan TNA
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));

        if (! $isSuperAdmin && ! ($user?->hasAccess('tna/delete') || $user?->hasAccess('tna/approve'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses untuk menghapus dokumen TNA.',
            ], 403);
        }

        $proposal = TnaProposal::findOrFail($id);

        try {
            DB::beginTransaction();

            $oldProposal = $proposal->toArray();
            $code = $proposal->proposal_code;
            $year = $proposal->year;

            // Delete items dan proposal
            $proposal->items()->forceDelete();
            $proposal->forceDelete();

            AuditLog::record('DELETE_TNA_PROPOSAL', $proposal, $oldProposal, null);

            DB::commit();

            return response()->json([
                'message' => "Dokumen TNA Tahun Anggaran {$year} ({$code}) berhasil dihapus.",
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menghapus usulan TNA: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/tna/{id}/attachment
     * Mengunduh / melihat dokumen lampiran pendukung usulan TNA
     */
    public function downloadAttachment(Request $request, int $id)
    {
        $proposal = TnaProposal::findOrFail($id);

        $filePath = PrivateStorage::resolvePath($proposal->attachment_path);
        if (! $filePath) {
            return response()->json(['message' => 'Berkas lampiran fisik TNA belum diunggah atau tidak ditemukan.'], 404);
        }

        $fileName = $proposal->attachment_name ?: basename($filePath);
        $mime = 'application/pdf';

        if ($request->query('download') === '1') {
            return response()->download($filePath, $fileName, [
                'Content-Type' => $mime,
            ]);
        }

        return response()->file($filePath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
        ]);
    }

    /**
     * POST /api/tna/{id}/status
     * Memperbarui status siklus TNA (Aktif / Closed)
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));

        if (! $isSuperAdmin && ! ($user?->hasAccess('tna/approve') || $user?->hasAccess('tna/review'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses Checker/Reviewer untuk mengubah status siklus TNA.',
            ], 403);
        }

        $proposal = TnaProposal::findOrFail($id);

        $validated = $request->validate([
            'tna_status' => 'required|in:Aktif,Closed',
        ]);

        $oldStatus = $proposal->tna_status;
        $proposal->tna_status = $validated['tna_status'];
        $proposal->save();

        AuditLog::record('UPDATE_TNA_STATUS', $proposal, ['tna_status' => $oldStatus], [
            'proposal_code' => $proposal->proposal_code,
            'tna_status' => $proposal->tna_status,
        ]);

        return response()->json([
            'message' => "Status TNA {$proposal->proposal_code} berhasil diubah menjadi {$proposal->tna_status}.",
            'proposal' => $proposal,
        ]);
    }

    /**
     * GET /api/tna/history-options
     * Daftar ringkas dokumen TNA untuk pemilih pada menu Riwayat TNA.
     */
    public function historyOptions(): JsonResponse
    {
        $options = TnaProposal::withCount('items')
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get([
                'id',
                'proposal_code',
                'year',
                'department',
                'status',
                'tna_status',
                'total_budget_requested',
                'total_budget_approved',
                'realization_amount',
                'created_at',
            ]);

        return response()->json([
            'proposals' => $options,
        ]);
    }

    /**
     * GET /api/tna/{id}/history
     * Menarik riwayat TNA hulu ke hilir dengan mode lazy-load per section/program:
     * ?section=overview|program_node|classes|participants|finance|timeline|all
     */
    public function history(Request $request, int $id): JsonResponse
    {
        $section = (string) $request->query('section', 'overview');
        $programId = $request->integer('program_id') ?: null;

        if ($section === 'program_node' && $programId) {
            return response()->json($this->buildProgramNodeHistory($id, $programId));
        }

        $includeAll = ($section === 'all');
        $isOverview = ($section === 'overview' || $includeAll);

        $proposalQuery = TnaProposal::with([
            'proposer:id,name,nik,department',
            'approver:id,name,nik,department',
            'fiscalYear:id,year,status,is_active',
        ]);

        if ($isOverview || $includeAll) {
            $proposalQuery->with(['items.category:id,name', 'items.subCategory:id,name']);
        }
        if ($section === 'timeline' || $includeAll) {
            $proposalQuery->with(['approvalHistories.approver:id,name,nik']);
        }

        $proposal = $proposalQuery->findOrFail($id);

        $programSelect = [
            'id',
            'program_code',
            'title',
            'category',
            'bi_category',
            'program_type',
            'execution_type',
            'facilitator',
            'start_date',
            'end_date',
            'total_budget',
            'realization_amount',
            'status',
            'tna_proposal_id',
            'tna_item_id',
            'created_by',
            'created_at',
        ];

        $programsQuery = TrainingProgram::query()
            ->select($programSelect)
            ->withCount('classes')
            ->where('tna_proposal_id', $id)
            ->orderBy('id');

        if ($section === 'timeline' || $includeAll) {
            $programsQuery->with([
                'creator:id,name,nik',
                'approvalHistories.approver:id,name,nik',
            ]);
        }

        $programs = $programsQuery->get();
        $programIds = $programs->pluck('id')->all();

        $classBaseQuery = TrainingClass::query()
            ->where(function ($q) use ($id, $programIds) {
                $q->where('tna_proposal_id', $id);
                if (! empty($programIds)) {
                    $q->orWhereIn('program_id', $programIds);
                }
            });

        $classIds = (clone $classBaseQuery)->pluck('id')->all();

        $payload = [];

        if ($isOverview) {
            $payload['proposal'] = $proposal;
            $payload['programs'] = $programs;
            $payload['summary'] = $this->buildHistorySummary($proposal, $id, $programs, $programIds, $classIds);
        }

        if ($section === 'classes' || $includeAll) {
            $classes = (clone $classBaseQuery)
                ->select([
                    'id',
                    'program_id',
                    'tna_proposal_id',
                    'class_code',
                    'batch_name',
                    'pic_name',
                    'trainer_name',
                    'method',
                    'location_or_url',
                    'start_date',
                    'end_date',
                    'max_quota',
                    'is_unlimited',
                    'dual_control_status',
                    'maker_id',
                    'created_at',
                ])
                ->with(['program:id,program_code,title,tna_item_id,execution_type'])
                ->withCount(['sessions', 'enrollments'])
                ->orderBy('id')
                ->get()
                ->each->setAppends([]);

            $payload['classes'] = $classes;
        }

        if ($section === 'participants' || $includeAll) {
            $enrollments = ! empty($classIds)
                ? ClassEnrollment::query()
                    ->select([
                        'id',
                        'training_class_id',
                        'participant_code',
                        'nik',
                        'participant_name',
                        'department',
                        'position',
                        'attendance_percentage',
                        'pre_test_score',
                        'post_test_score',
                        'task_score',
                        'final_score',
                        'completion_status',
                        'certificate_number',
                        'certificate_issued_at',
                    ])
                    ->with([
                        'trainingClass:id,class_code,batch_name,program_id',
                        'trainingClass.program:id,program_code,title',
                    ])
                    ->whereIn('training_class_id', $classIds)
                    ->orderBy('training_class_id')
                    ->orderBy('participant_name')
                    ->get()
                : collect();

            $payload['enrollments'] = $enrollments;
        }

        if ($section === 'finance' || $includeAll || $section === 'timeline') {
            $budgetTransfers = TnaBudgetTransfer::with([
                'transferredBy:id,name,nik',
                'approvedBy:id,name,nik',
            ])
                ->where('tna_proposal_id', $id)
                ->orderByDesc('id')
                ->get();

            $transactions = FinancialTransaction::query()
                ->select([
                    'id',
                    'trx_number',
                    'training_program_id',
                    'training_class_id',
                    'tna_proposal_id',
                    'category',
                    'claim_scope',
                    'description',
                    'amount',
                    'status',
                    'maker_id',
                    'created_at',
                ])
                ->with([
                    'trainingProgram:id,program_code,title',
                    'trainingClass:id,class_code,batch_name,program_id',
                    'maker:id,name,nik',
                ])
                ->where(function ($q) use ($id, $programIds, $classIds) {
                    $q->where('tna_proposal_id', $id);
                    if (! empty($programIds)) {
                        $q->orWhereIn('training_program_id', $programIds);
                    }
                    if (! empty($classIds)) {
                        $q->orWhereIn('training_class_id', $classIds);
                    }
                })
                ->orderByDesc('id')
                ->get();

            if ($section === 'finance' || $includeAll) {
                $payload['budget_transfers'] = $budgetTransfers;
                $payload['transactions'] = $transactions;
            }
        }

        if ($section === 'timeline' || $includeAll) {
            $timelineClasses = $payload['classes'] ?? (clone $classBaseQuery)
                ->select([
                    'id',
                    'program_id',
                    'class_code',
                    'batch_name',
                    'method',
                    'max_quota',
                    'is_unlimited',
                    'pic_name',
                    'dual_control_status',
                    'maker_id',
                    'created_at',
                ])
                ->with(['maker:id,name,nik'])
                ->withCount(['enrollments'])
                ->orderBy('id')
                ->get()
                ->each->setAppends([]);

            $payload['milestones'] = $this->buildHistoryMilestones(
                $proposal,
                $budgetTransfers ?? collect(),
                $programs,
                $timelineClasses,
                $transactions ?? collect()
            );
        }

        return response()->json($payload);
    }

    /**
     * Lazy-load classes, participants, and transactions for a single Program node.
     *
     * @return array<string, mixed>
     */
    private function buildProgramNodeHistory(int $tnaId, int $programId): array
    {
        $classes = TrainingClass::query()
            ->select([
                'id',
                'program_id',
                'tna_proposal_id',
                'class_code',
                'batch_name',
                'pic_name',
                'trainer_name',
                'method',
                'location_or_url',
                'start_date',
                'end_date',
                'max_quota',
                'is_unlimited',
                'dual_control_status',
            ])
            ->where('program_id', $programId)
            ->withCount(['sessions', 'enrollments'])
            ->orderBy('id')
            ->get()
            ->each->setAppends([]);

        $classIds = $classes->pluck('id')->all();

        $enrollments = ! empty($classIds)
            ? ClassEnrollment::query()
                ->select([
                    'id',
                    'training_class_id',
                    'participant_code',
                    'nik',
                    'participant_name',
                    'department',
                    'position',
                    'attendance_percentage',
                    'pre_test_score',
                    'post_test_score',
                    'task_score',
                    'final_score',
                    'completion_status',
                    'certificate_number',
                    'certificate_issued_at',
                ])
                ->whereIn('training_class_id', $classIds)
                ->orderBy('training_class_id')
                ->orderBy('participant_name')
                ->get()
            : collect();

        $transactions = FinancialTransaction::query()
            ->select([
                'id',
                'trx_number',
                'training_program_id',
                'training_class_id',
                'category',
                'claim_scope',
                'description',
                'amount',
                'status',
                'created_at',
            ])
            ->where(function ($q) use ($programId, $classIds) {
                $q->where('training_program_id', $programId);
                if (! empty($classIds)) {
                    $q->orWhereIn('training_class_id', $classIds);
                }
            })
            ->orderByDesc('id')
            ->get();

        return [
            'program_id' => $programId,
            'classes' => $classes,
            'enrollments' => $enrollments,
            'transactions' => $transactions,
        ];
    }

    /**
     * Compute overview KPI totals using fast aggregate queries without loading full child collections.
     *
     * @param  Collection<int, TrainingProgram>  $programs
     * @param  array<int, int>  $programIds
     * @param  array<int, int>  $classIds
     * @return array<string, int|float>
     */
    private function buildHistorySummary(TnaProposal $proposal, int $tnaId, $programs, array $programIds, array $classIds): array
    {
        $transfersQuery = TnaBudgetTransfer::where('tna_proposal_id', $tnaId);
        $transfersCount = (clone $transfersQuery)->count();
        $transferredTotal = (float) (clone $transfersQuery)->where('status', 'APPROVED')->sum('transfer_amount');

        $classesQuery = TrainingClass::whereIn('id', ! empty($classIds) ? $classIds : [0]);
        $approvedClassesCount = ! empty($classIds)
            ? (clone $classesQuery)->where('dual_control_status', 'APPROVED')->count()
            : 0;
        $sessionsCount = ! empty($classIds)
            ? ClassSession::whereIn('training_class_id', $classIds)->count()
            : 0;

        $participantsCount = 0;
        $passedCount = 0;
        $certIssuedCount = 0;
        if (! empty($classIds)) {
            $enrollQuery = ClassEnrollment::whereIn('training_class_id', $classIds);
            $participantsCount = (clone $enrollQuery)->count();
            $passedCount = (clone $enrollQuery)->where('completion_status', 'PASSED')->count();
            $certIssuedCount = (clone $enrollQuery)->whereNotNull('certificate_number')->where('certificate_number', '!=', '')->count();
        }

        $trxQuery = FinancialTransaction::where(function ($q) use ($tnaId, $programIds, $classIds) {
            $q->where('tna_proposal_id', $tnaId);
            if (! empty($programIds)) {
                $q->orWhereIn('training_program_id', $programIds);
            }
            if (! empty($classIds)) {
                $q->orWhereIn('training_class_id', $classIds);
            }
        });
        $transactionsCount = (clone $trxQuery)->count();
        $transactionsTotalAmount = (float) (clone $trxQuery)->sum('amount');
        $approvedTransactionsTotal = (float) (clone $trxQuery)->whereIn('status', ['APPROVED', 'DISBURSED'])->sum('amount');

        return [
            'tna_items_count' => $proposal->items->count(),
            'tna_budget_requested' => (float) ($proposal->total_budget_requested ?? 0),
            'tna_budget_approved' => (float) ($proposal->total_budget_approved ?? 0),
            'tna_realization_amount' => (float) ($proposal->realization_amount ?? 0),
            'tna_remaining_budget' => (float) $proposal->remaining_budget,
            'minimum_regulator_investment' => (float) ($proposal->minimum_regulator_investment ?? 0),
            'budget_transfers_count' => $transfersCount,
            'budget_transferred_total' => $transferredTotal,
            'programs_count' => $programs->count(),
            'approved_programs_count' => $programs->where('status', 'APPROVED')->count(),
            'programs_budget_total' => (float) $programs->sum('total_budget'),
            'programs_realization_total' => (float) $programs->sum('realization_amount'),
            'classes_count' => count($classIds),
            'approved_classes_count' => $approvedClassesCount,
            'sessions_count' => $sessionsCount,
            'participants_count' => $participantsCount,
            'passed_participants_count' => $passedCount,
            'certificates_issued_count' => $certIssuedCount,
            'transactions_count' => $transactionsCount,
            'transactions_total_amount' => $transactionsTotalAmount,
            'transactions_approved_total' => $approvedTransactionsTotal,
        ];
    }

    /**
     * Build chronological upstream-to-downstream milestones.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildHistoryMilestones(
        TnaProposal $proposal,
        $budgetTransfers,
        $programs,
        $classes,
        $transactions
    ): array {
        $milestones = [];

        $milestones[] = [
            'stage' => 'TNA',
            'code' => $proposal->proposal_code,
            'title_en' => "TNA Document Created ({$proposal->year})",
            'title_id' => "Dokumen TNA Dibuat (Tahun {$proposal->year})",
            'detail_en' => 'Budget projection: Rp '.number_format((float) $proposal->total_budget_requested, 0, ',', '.')." ({$proposal->items->count()} planned items)",
            'detail_id' => 'Proyeksi anggaran: Rp '.number_format((float) $proposal->total_budget_requested, 0, ',', '.')." ({$proposal->items->count()} item rencana)",
            'actor' => $proposal->proposer?->name ?? 'System',
            'status' => $proposal->status,
            'timestamp' => optional($proposal->created_at)->toIso8601String(),
        ];

        foreach ($proposal->approvalHistories as $ah) {
            $milestones[] = [
                'stage' => 'TNA_APPROVAL',
                'code' => $proposal->proposal_code,
                'title_en' => "TNA Workflow: {$ah->step_name} ({$ah->action})",
                'title_id' => "Alur Persetujuan TNA: {$ah->step_name} ({$ah->action})",
                'detail_en' => $ah->notes ?: 'Processed in TNA multi-approval workflow.',
                'detail_id' => $ah->notes ?: 'Diproses dalam alur persetujuan berjenjang TNA.',
                'actor' => $ah->approver_name ?: ($ah->approver?->name ?? 'Approver'),
                'status' => $ah->action,
                'timestamp' => optional($ah->action_at ?? $ah->created_at)->toIso8601String(),
            ];
        }

        foreach ($budgetTransfers as $bt) {
            $amtFmt = number_format((float) $bt->transfer_amount, 0, ',', '.');
            $milestones[] = [
                'stage' => 'BUDGET_TRANSFER',
                'code' => $bt->transfer_code,
                'title_en' => "Budget Transfer {$bt->source_program_name} -> {$bt->destination_program_name}",
                'title_id' => "Transfer Anggaran {$bt->source_program_name} -> {$bt->destination_program_name}",
                'detail_en' => "Amount: Rp {$amtFmt}".($bt->reason ? " • {$bt->reason}" : ''),
                'detail_id' => "Nominal: Rp {$amtFmt}".($bt->reason ? " • {$bt->reason}" : ''),
                'actor' => $bt->transferredBy?->name ?? 'Admin',
                'status' => $bt->status ?? 'APPROVED',
                'timestamp' => optional($bt->transferred_at ?? $bt->created_at)->toIso8601String(),
            ];
        }

        foreach ($programs as $prog) {
            $progAmt = number_format((float) $prog->total_budget, 0, ',', '.');
            $milestones[] = [
                'stage' => 'PROGRAM',
                'code' => $prog->program_code,
                'title_en' => "Training Program Created: {$prog->title}",
                'title_id' => "Program Pelatihan Dibuat: {$prog->title}",
                'detail_en' => "Budget ceiling: Rp {$progAmt} • Facilitator: ".($prog->facilitator ?: '-'),
                'detail_id' => "Pagu anggaran: Rp {$progAmt} • Fasilitator: ".($prog->facilitator ?: '-'),
                'actor' => $prog->creator?->name ?? 'Maker',
                'status' => $prog->status,
                'timestamp' => optional($prog->created_at)->toIso8601String(),
            ];

            foreach ($prog->approvalHistories as $pah) {
                $milestones[] = [
                    'stage' => 'PROGRAM_APPROVAL',
                    'code' => $prog->program_code,
                    'title_en' => "Program Authorization ({$prog->program_code}): {$pah->action}",
                    'title_id' => "Otorisasi Program ({$prog->program_code}): {$pah->action}",
                    'detail_en' => $pah->notes ?: $pah->step_name,
                    'detail_id' => $pah->notes ?: $pah->step_name,
                    'actor' => $pah->approver_name ?: ($pah->approver?->name ?? 'Approver'),
                    'status' => $pah->action,
                    'timestamp' => optional($pah->action_at ?? $pah->created_at)->toIso8601String(),
                ];
            }
        }

        foreach ($classes as $cls) {
            $quotaEn = ($cls->is_unlimited || ! $cls->max_quota) ? 'Unlimited' : $cls->max_quota;
            $quotaId = ($cls->is_unlimited || ! $cls->max_quota) ? 'Tanpa Batas' : $cls->max_quota;
            $milestones[] = [
                'stage' => 'CLASS',
                'code' => $cls->class_code,
                'title_en' => "Training Class Opened: {$cls->batch_name}",
                'title_id' => "Kelas Pelatihan Dibuka: {$cls->batch_name}",
                'detail_en' => "Method: {$cls->method} • Enrolled: {$cls->enrollments_count}/{$quotaEn} • Person in Charge: ".($cls->pic_name ?: '-'),
                'detail_id' => "Metode: {$cls->method} • Peserta: {$cls->enrollments_count}/{$quotaId} • Penanggung Jawab: ".($cls->pic_name ?: '-'),
                'actor' => $cls->maker?->name ?? ($cls->pic_name ?: 'Maker'),
                'status' => $cls->dual_control_status,
                'timestamp' => optional($cls->created_at)->toIso8601String(),
            ];
        }

        foreach ($transactions as $trx) {
            $trxAmt = number_format((float) $trx->amount, 0, ',', '.');
            $milestones[] = [
                'stage' => 'FINANCE',
                'code' => $trx->trx_number,
                'title_en' => "Financial Claim / Voucher: {$trx->description}",
                'title_id' => "Klaim Biaya / Voucher: {$trx->description}",
                'detail_en' => "Category: {$trx->category} • Amount: Rp {$trxAmt}",
                'detail_id' => "Kategori: {$trx->category} • Nominal: Rp {$trxAmt}",
                'actor' => $trx->maker?->name ?? 'Maker',
                'status' => $trx->status,
                'timestamp' => optional($trx->created_at)->toIso8601String(),
            ];
        }

        usort($milestones, fn (array $a, array $b) => strcmp((string) ($b['timestamp'] ?? ''), (string) ($a['timestamp'] ?? '')));

        return $milestones;
    }
}
