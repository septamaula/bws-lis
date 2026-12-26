<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApprovalHistory;
use App\Models\ApprovalModule;
use App\Models\AuditLog;
use App\Models\ClassEnrollment;
use App\Models\Facilitator;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\TnaItem;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\TrainingTask;
use App\Services\ParticipantScoringService;
use App\Services\PaymentWorkflowService;
use App\Services\ProgramBudgetSyncService;
use App\Support\PrivateStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OperationApiController extends Controller
{
    public function __construct(
        private readonly ParticipantScoringService $scoring,
        private readonly ProgramBudgetSyncService $budgetSync,
        private readonly PaymentWorkflowService $paymentWorkflow,
    ) {}

    public function storeTna(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'department' => 'required|string|max:100',
            'year' => 'required|integer|min:2025|max:2030',
            'priority' => 'required|in:Critical,High,Medium,Low',
            'items' => 'required|array|min:1',
            'items.*.competency_gap' => 'required|string',
            'items.*.recommended_program' => 'required|string',
            'items.*.target_audience' => 'required|string',
            'items.*.target_participants_count' => 'required|integer|min:1',
            'items.*.estimated_cost' => 'required|numeric|min:0',
            'items.*.urgency' => 'required|in:Critical,High,Medium,Low',
        ]);

        $code = 'TNA-'.$validated['year'].'-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $validated['department']), 0, 3)).'-'.str_pad(TnaProposal::count() + 1, 3, '0', STR_PAD_LEFT);
        $totalRequested = collect($validated['items'])->sum('estimated_cost');

        $proposal = TnaProposal::create([
            'proposal_code' => $code,
            'department' => $validated['department'],
            'year' => $validated['year'],
            'proposed_by' => $request->user()->id,
            'priority' => $validated['priority'],
            'total_budget_requested' => $totalRequested,
            'status' => 'SUBMITTED',
        ]);

        foreach ($validated['items'] as $item) {
            TnaItem::create([
                'tna_proposal_id' => $proposal->id,
                'competency_gap' => $item['competency_gap'],
                'recommended_program' => $item['recommended_program'],
                'target_audience' => $item['target_audience'],
                'target_participants_count' => $item['target_participants_count'],
                'estimated_cost' => $item['estimated_cost'],
                'urgency' => $item['urgency'],
            ]);
        }

        AuditLog::record('SUBMIT_TNA_PROPOSAL', $proposal, null, [
            'proposal_code' => $code,
            'department' => $proposal->department,
            'total_budget' => $totalRequested,
        ]);

        return response()->json([
            'message' => "Usulan TNA {$code} berhasil diajukan dan diteruskan ke HCBP untuk verifikasi.",
            'proposal' => $proposal->load(['items', 'proposer']),
        ], 201);
    }

    public function approveTna(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'decision' => 'required|in:APPROVED,REJECTED',
            'approved_budget' => 'nullable|numeric|min:0',
            'hcbp_notes' => 'nullable|string',
        ]);

        $proposal = TnaProposal::findOrFail($id);
        $user = $request->user();

        $proposal->update([
            'status' => $request->decision,
            'total_budget_approved' => $request->decision === 'APPROVED' ? ($request->approved_budget ?? $proposal->total_budget_requested) : 0,
            'hcbp_notes' => $request->hcbp_notes,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        AuditLog::record('HCBP_DECISION_TNA', $proposal, null, [
            'decision' => $request->decision,
            'proposal_code' => $proposal->proposal_code,
            'approved_budget' => $proposal->total_budget_approved,
            'hcbp' => $user->nik,
        ]);

        return response()->json([
            'message' => "Usulan TNA {$proposal->proposal_code} telah diperbarui: {$request->decision}",
            'proposal' => $proposal->fresh(['items', 'proposer', 'approver']),
        ]);
    }

    public function storeClass(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'program_id' => 'required|exists:training_programs,id',
            'batch_name' => 'required|string|max:255',
            'method' => 'required|string|max:50',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'max_quota' => 'required|integer|min:5|max:100',
            'location_or_url' => 'required|string',
            'facilitator_id' => 'nullable|exists:users,id',
        ]);

        $code = 'CLS-'.date('Y').'-'.str_pad(TrainingClass::count() + 1, 3, '0', STR_PAD_LEFT);

        $class = TrainingClass::create([
            ...$validated,
            'class_code' => $code,
            'enrolled_count' => 0,
            'dual_control_status' => 'PENDING_CHECKER',
            'maker_id' => $request->user()->id,
            'checker_id' => null,
            'approved_at' => null,
        ]);

        AuditLog::record('MAKER_CREATE_CLASS', $class, null, [
            'class_code' => $code,
            'batch_name' => $class->batch_name,
            'dual_control' => 'Submitted to HC Learning Head for review',
        ]);

        return response()->json([
            'message' => "Batch {$code} berhasil didaftarkan oleh Maker dan menunggu Dual-Control Checker approval.",
            'trainingClass' => $class->load(['program', 'maker']),
        ], 201);
    }

    public function approveClass(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'decision' => 'required|in:APPROVED,REJECTED',
            'checker_notes' => 'nullable|string',
        ]);

        $class = TrainingClass::findOrFail($id);
        $user = $request->user();

        if ($class->maker_id === $user->id) {
            return response()->json([
                'message' => 'Pelanggaran Dual Control Perbankan: Maker dilarang menyetujui transaksi yang dibuat sendiri!',
            ], 403);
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
            'message' => "Status Dual Control untuk {$class->class_code} berhasil diperbarui: {$request->decision}",
            'trainingClass' => $class->fresh(['program', 'maker', 'checker']),
        ]);
    }

    /**
     * GET /api/transactions/claimable?program_id=...
     * Daftar program beserta sisa budget Bulky & Per-Karyawan yang masih dapat diklaim (anti double-claim)
     */
    public function claimableBudgets(Request $request): JsonResponse
    {
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isAdminAll = $user && (in_array($userRole, ['Super Admin', 'Admin'], true) || ($user->level && $user->level->is_admin));

        $picClassIds = collect();
        if ($user && ! $isAdminAll) {
            $picClassIds = TrainingClass::query()
                ->select(['id', 'pic_user_ids', 'pic_name'])
                ->get()
                ->filter(function (TrainingClass $cls) use ($user) {
                    $ids = is_array($cls->pic_user_ids) ? array_map('intval', $cls->pic_user_ids) : [];
                    if (in_array((int) $user->id, $ids, true)) {
                        return true;
                    }

                    return ! empty($user->name) && strcasecmp(trim((string) $cls->pic_name), trim((string) $user->name)) === 0;
                })
                ->pluck('id')
                ->values();
        }

        $isPicScoped = ! $isAdminAll && ($picClassIds->isNotEmpty() || str_contains(strtolower($userRole), 'pic'));

        $programsQuery = TrainingProgram::withCount('classes')
            ->orderByDesc('year')
            ->orderByDesc('id');

        if ($isPicScoped) {
            $programsQuery->whereHas('classes', fn ($q) => $q->whereIn('id', $picClassIds->isNotEmpty() ? $picClassIds->all() : [-1]));
        }

        $programs = $programsQuery->get(['id', 'program_code', 'title', 'total_budget', 'realization_amount', 'status', 'year']);

        $vendors = Facilitator::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'bank_name', 'account_number', 'account_name']);

        $selectedSummary = null;
        if ($request->filled('program_id')) {
            $program = TrainingProgram::findOrFail((int) $request->input('program_id'));
            $excludeId = $request->filled('exclude_transaction_id') ? (int) $request->input('exclude_transaction_id') : null;
            $classId = $request->filled('class_id') ? (int) $request->input('class_id') : null;
            $selectedSummary = $this->budgetSync->getClaimableSummary($program, $excludeId);
            $empPayload = $this->budgetSync->getEmployeeBudgetPayload($program);

            if ($isPicScoped) {
                $allowedSet = $picClassIds->flip();
                $selectedSummary['employee_classes'] = collect($selectedSummary['employee_classes'] ?? [])
                    ->filter(fn ($cls) => $allowedSet->has((int) ($cls['id'] ?? 0)))
                    ->values()
                    ->all();
            }

            $overall = $this->paymentWorkflow->buildOverallClassProgramSummary($program, $classId, $excludeId);
            $classesList = $program->classes()
                ->orderBy('id')
                ->get(['id', 'class_code', 'batch_name', 'start_date', 'end_date', 'pic_name', 'pic_user_ids'])
                ->filter(fn ($cls) => ! $isPicScoped || $picClassIds->contains((int) $cls->id))
                ->values()
                ->all();

            $programVendors = $this->resolveProgramVendors($program, $empPayload, $vendors, $classId);

            $selectedSummary = array_merge($selectedSummary, [
                'classes' => $classesList,
                'overall_rows' => $overall['overall_rows'],
                'overall_totals' => $overall['overall_totals'],
                'payment_history' => $overall['payment_history'],
                'existing_check_keys' => $overall['existing_check_keys'],
                'program_vendors' => $programVendors,
                'pic_scoped' => $isPicScoped,
            ]);
        }

        $karyawansBank = Karyawan::query()
            ->orderBy('nama')
            ->get(['karyawan_id', 'nik', 'nama', 'jabatan', 'kantor_cabang', 'bank_name', 'account_number', 'account_name']);

        return response()->json([
            'programs' => $programs,
            'claimable' => $selectedSummary,
            'flow_steps' => $this->getActiveTransactionFlowSteps(),
            'vendors' => $vendors,
            'karyawans_bank' => $karyawansBank,
            'is_admin_all' => $isAdminAll,
            'pic_scoped' => $isPicScoped,
        ]);
    }

    /**
     * Resolve vendors/facilitators explicitly configured in a Program's budget or program/class setup.
     *
     * @param  array<string, mixed>  $empPayload
     * @param  Collection<int, Facilitator>  $masterVendors
     * @return array<int, array<string, mixed>>
     */
    private function resolveProgramVendors(TrainingProgram $program, array $empPayload, $masterVendors, ?int $classId = null): array
    {
        $byName = $masterVendors->keyBy(fn ($v) => strtolower(trim((string) $v->name)));
        $byCode = $masterVendors->keyBy(fn ($v) => strtolower(trim((string) $v->code)));
        $tbdNames = ['tbd', 'to be discuss', 'to be discussed', 'tobediscuss', 'to be discuss (vendor/pic)'];

        $resolved = [];
        $seen = [];

        $addEntry = function (array $entry) use (&$resolved, &$seen) {
            $k = strtolower(trim((string) ($entry['vendor_key'] ?? $entry['name'])));
            if (isset($seen[$k])) {
                // Accumulate budgets if multiple rows share same vendor
                $idx = $seen[$k];
                if (! empty($entry['budgets'])) {
                    foreach ($entry['budgets'] as $bk => $bv) {
                        $resolved[$idx]['budgets'][$bk] = ($resolved[$idx]['budgets'][$bk] ?? 0.0) + (float) $bv;
                    }
                    $resolved[$idx]['total'] = array_sum($resolved[$idx]['budgets']);
                }

                return;
            }
            $seen[$k] = count($resolved);
            $resolved[] = $entry;
        };

        // 1. From Budget Vendor (BULKY) rows on the program
        foreach ($empPayload['bulky_allocations'] ?? [] as $row) {
            if ($classId && ! empty($row['training_class_id']) && (int) $row['training_class_id'] !== $classId) {
                continue;
            }
            $rawName = trim((string) ($row['employee_name'] ?? ''));
            $rawNik = trim((string) ($row['nik'] ?? ''));
            $lowName = strtolower($rawName);
            $lowNik = strtolower($rawNik);
            $isTbd = $rawName === '' || in_array($lowName, $tbdNames, true);

            $matched = ! $isTbd
                ? ($byName->get($lowName) ?: ($rawNik !== '' ? $byCode->get($lowNik) : null))
                : null;

            if ($matched) {
                $addEntry([
                    'vendor_key' => 'fac:'.$matched->id,
                    'facilitator_id' => $matched->id,
                    'code' => $matched->code,
                    'name' => $matched->name,
                    'type' => $matched->type,
                    'bank_name' => $matched->bank_name,
                    'account_number' => $matched->account_number,
                    'account_name' => $matched->account_name,
                    'budgets' => $row['budgets'] ?? [],
                    'total' => (float) ($row['total'] ?? 0),
                    'is_tbd' => false,
                ]);
            } else {
                $label = $isTbd ? 'To Be Discuss (Budget Vendor)' : $rawName;
                $addEntry([
                    'vendor_key' => ($isTbd ? 'tbd:' : 'custom:').strtolower($label),
                    'facilitator_id' => null,
                    'code' => $rawNik ?: ($isTbd ? 'TBD' : 'VENDOR'),
                    'name' => $label,
                    'type' => $row['role_type'] ?? 'PIC_VENDOR',
                    'bank_name' => '',
                    'account_number' => '',
                    'account_name' => $isTbd ? '' : $rawName,
                    'budgets' => $row['budgets'] ?? [],
                    'total' => (float) ($row['total'] ?? 0),
                    'is_tbd' => $isTbd,
                ]);
            }
        }

        // 2. From Program facilitator field & class session trainer names
        $sessionFacs = $program->classes()
            ->with('sessions:id,training_class_id,trainer_name')
            ->get()
            ->flatMap(fn ($c) => $c->sessions->pluck('trainer_name'));

        $facNames = collect([$program->facilitator])
            ->merge($sessionFacs)
            ->filter()
            ->flatMap(fn ($s) => preg_split('/[,;]+/', (string) $s))
            ->map(fn ($s) => trim((string) $s))
            ->filter();

        foreach ($facNames as $fName) {
            $low = strtolower($fName);
            if (in_array($low, $tbdNames, true)) {
                continue;
            }
            $matched = $byName->get($low) ?: $byCode->get($low);
            if ($matched) {
                $addEntry([
                    'vendor_key' => 'fac:'.$matched->id,
                    'facilitator_id' => $matched->id,
                    'code' => $matched->code,
                    'name' => $matched->name,
                    'type' => $matched->type,
                    'bank_name' => $matched->bank_name,
                    'account_number' => $matched->account_number,
                    'account_name' => $matched->account_name,
                    'budgets' => [],
                    'total' => 0.0,
                    'is_tbd' => false,
                ]);
            }
        }

        return $resolved;
    }

    /**
     * GET /api/transactions/{id}
     * Detail transaksi lengkap dengan daftar termin pembayaran, file bukti & riwayat multi-approval.
     */
    public function showTransaction(Request $request, int $id): JsonResponse
    {
        $trx = FinancialTransaction::with([
            'trainingProgram',
            'trainingClass.program',
            'enrollment',
            'maker',
            'checker',
            'approvalHistories.approver',
        ])->findOrFail($id);

        if (! Gate::forUser($request->user())->allows('view', $trx)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses untuk melihat transaksi ini.',
            ], 403);
        }

        return response()->json([
            'transaction' => $trx,
            'flow_steps' => $this->getActiveTransactionFlowSteps(),
            'approval_histories' => $trx->approvalHistories,
        ]);
    }

    /**
     * GET /api/transactions/{id}/receipt?line_index=...
     * Mengunduh berkas bukti kwitansi transaksi utama atau termin pembayaran tertentu.
     */
    public function downloadReceipt(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $trx = FinancialTransaction::findOrFail($id);

        if (! Gate::forUser($request->user())->allows('downloadReceipt', $trx)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses untuk mengunduh kwitansi transaksi ini.',
            ], 403);
        }

        $filePath = $trx->receipt_file_path;
        $fileName = $trx->receipt_file_name;

        if ($request->filled('line_index') && is_array($trx->claim_lines)) {
            $idx = (int) $request->query('line_index');
            if (isset($trx->claim_lines[$idx]) && ! empty($trx->claim_lines[$idx]['receipt_file_path'])) {
                $filePath = $trx->claim_lines[$idx]['receipt_file_path'];
                $fileName = $trx->claim_lines[$idx]['receipt_file_name'] ?? null;
            }
        }

        $disk = PrivateStorage::resolveDisk($filePath);
        if (! $disk) {
            return response()->json([
                'message' => 'Berkas bukti kwitansi tidak ditemukan di penyimpanan.',
            ], 404);
        }

        return Storage::disk($disk)->download(
            $filePath,
            $fileName ?: basename($filePath)
        );
    }

    public function storeTransaction(Request $request): JsonResponse
    {
        [$claimScope, $validated, $isSubmit] = $this->validateTransactionRequest($request);
        $flowSteps = $this->getActiveTransactionFlowSteps();
        $firstStep = $flowSteps->first();

        try {
            $trx = DB::transaction(function () use ($request, $validated, $claimScope, $isSubmit, $firstStep) {
                $payload = $this->prepareTransactionPayload($request, $validated, $claimScope);
                $trxNumber = $this->generateNextTrxNumber();

                $status = $isSubmit ? 'PENDING_APPROVAL' : 'DRAFT';
                $badge = $isSubmit
                    ? 'Disposisi -> Payment Details (CF)'
                    : 'Draft (Belum Diajukan)';

                $created = FinancialTransaction::create(array_merge($payload, [
                    'trx_number' => $trxNumber,
                    'maker_id' => $request->user()->id,
                    'checker_id' => null,
                    'status' => $status,
                    'current_step_order' => $firstStep?->step_order ?? 1,
                    'approval_status_badge' => $badge,
                    'submitted_at' => $isSubmit ? now() : null,
                ]));

                if ($isSubmit) {
                    $lineCount = is_array($created->claim_lines) ? count($created->claim_lines) : 1;
                    $this->recordTransactionHistory(
                        $created,
                        $request->user(),
                        1,
                        $claimScope === 'GENERAL' ? 'Pengajuan Transaksi' : "Pengajuan Pembayaran / Klaim ({$lineCount} Termin)",
                        'SUBMITTED',
                        $created->description,
                        (float) $created->amount
                    );
                }

                return $created;
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        AuditLog::record($isSubmit ? 'MAKER_SUBMIT_FINANCIAL' : 'MAKER_SAVE_DRAFT_FINANCIAL', $trx, null, [
            'trx_number' => $trx->trx_number,
            'claim_scope' => $trx->claim_scope,
            'status' => $trx->status,
            'training_program_id' => $trx->training_program_id,
            'class_enrollment_id' => $trx->class_enrollment_id,
            'amount' => $trx->amount,
            'category' => $trx->category,
        ]);

        if ($isSubmit) {
            $this->paymentWorkflow->syncTransactionToPaymentDetails($trx);
        }

        return response()->json([
            'message' => $isSubmit
                ? "Pengajuan pembayaran/klaim {$trx->trx_number} berhasil dikirim ke alur Multi-Approval."
                : "Draft transaksi {$trx->trx_number} berhasil disimpan (belum diajukan ke approval).",
            'transaction' => $trx->load(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker', 'approvalHistories']),
        ], 201);
    }

    /**
     * PUT /api/transactions/{id}
     * Update transaksi (Draft, Revisi, atau sebelum final approval) serta opsional langsung ajukan approval.
     */
    public function updateTransaction(Request $request, int $id): JsonResponse
    {
        $trx = FinancialTransaction::findOrFail($id);
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        if ((int) $trx->maker_id !== (int) $user->id && ! $isSuperAdmin) {
            return response()->json([
                'message' => 'Anda tidak memiliki otorisasi untuk mengubah transaksi ini.',
            ], 403);
        }

        if (in_array($trx->status, ['APPROVED', 'REJECTED'], true)) {
            return response()->json([
                'message' => "Transaksi {$trx->trx_number} sudah berstatus final ({$trx->status}) dan tidak dapat diedit.",
            ], 422);
        }

        [$claimScope, $validated, $isSubmit] = $this->validateTransactionRequest($request);
        $flowSteps = $this->getActiveTransactionFlowSteps();
        $firstStep = $flowSteps->first();
        $oldStatus = $trx->status;

        try {
            $updated = DB::transaction(function () use ($request, $trx, $validated, $claimScope, $isSubmit, $firstStep, $user, $oldStatus) {
                $payload = $this->prepareTransactionPayload($request, $validated, $claimScope, $trx->id);

                if ($isSubmit) {
                    $status = 'PENDING_APPROVAL';
                    $stepOrder = $firstStep?->step_order ?? 1;
                    $badge = 'Disposisi -> Payment Details (CF)';
                    $submittedAt = now();
                } else {
                    $status = 'DRAFT';
                    $stepOrder = 1;
                    $badge = 'Draft (Belum Diajukan)';
                    $submittedAt = null;
                }

                $trx->update(array_merge($payload, [
                    'status' => $status,
                    'current_step_order' => $stepOrder,
                    'approval_status_badge' => $badge,
                    'submitted_at' => $submittedAt,
                ]));

                if ($isSubmit && in_array($oldStatus, ['DRAFT', 'REVISED'], true)) {
                    $lineCount = is_array($trx->claim_lines) ? count($trx->claim_lines) : 1;
                    $this->recordTransactionHistory(
                        $trx,
                        $user,
                        1,
                        $oldStatus === 'REVISED' ? 'Pengajuan Ulang Pembayaran / Klaim' : "Pengajuan Pembayaran / Klaim ({$lineCount} Termin)",
                        'SUBMITTED',
                        $trx->description,
                        (float) $trx->amount
                    );
                }

                return $trx->fresh(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker', 'checker', 'approvalHistories.approver']);
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        AuditLog::record($isSubmit ? 'MAKER_SUBMIT_FINANCIAL' : 'MAKER_UPDATE_DRAFT_FINANCIAL', $updated, ['status' => $oldStatus], [
            'trx_number' => $updated->trx_number,
            'status' => $updated->status,
            'amount' => $updated->amount,
        ]);

        if ($isSubmit) {
            $this->paymentWorkflow->syncTransactionToPaymentDetails($updated);
        }

        return response()->json([
            'message' => $isSubmit
                ? "Transaksi {$updated->trx_number} berhasil diperbarui dan diajukan ke alur Multi-Approval."
                : "Perubahan draft {$updated->trx_number} berhasil disimpan.",
            'transaction' => $updated,
        ]);
    }

    /**
     * POST /api/transactions/{id}/submit
     * Ajukan draft / revisi transaksi yang sudah tersimpan ke alur Multi-Approval.
     */
    public function submitTransaction(Request $request, int $id): JsonResponse
    {
        $trx = FinancialTransaction::findOrFail($id);
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        if ((int) $trx->maker_id !== (int) $user->id && ! $isSuperAdmin) {
            return response()->json([
                'message' => 'Anda tidak memiliki otorisasi untuk mengajukan transaksi ini.',
            ], 403);
        }

        if (! in_array($trx->status, ['DRAFT', 'REVISED'], true)) {
            return response()->json([
                'message' => "Transaksi {$trx->trx_number} sudah dalam status {$trx->status}.",
            ], 422);
        }

        $flowSteps = $this->getActiveTransactionFlowSteps();
        $firstStep = $flowSteps->first();
        $oldStatus = $trx->status;

        DB::transaction(function () use ($trx, $user, $firstStep, $oldStatus) {
            $trx->update([
                'status' => 'PENDING_APPROVAL',
                'current_step_order' => $firstStep?->step_order ?? 1,
                'approval_status_badge' => 'Disposisi -> Payment Details (CF)',
                'submitted_at' => now(),
            ]);

            $lineCount = is_array($trx->claim_lines) ? count($trx->claim_lines) : 1;
            $this->recordTransactionHistory(
                $trx,
                $user,
                1,
                $oldStatus === 'REVISED' ? 'Pengajuan Ulang Pembayaran / Klaim' : "Pengajuan Pembayaran / Klaim ({$lineCount} Termin)",
                'SUBMITTED',
                $trx->description,
                (float) $trx->amount
            );
        });

        AuditLog::record('MAKER_SUBMIT_FINANCIAL', $trx, ['status' => $oldStatus], [
            'trx_number' => $trx->trx_number,
            'status' => 'PENDING_APPROVAL',
            'amount' => $trx->amount,
        ]);

        $this->paymentWorkflow->syncTransactionToPaymentDetails($trx);

        return response()->json([
            'message' => "Transaksi {$trx->trx_number} berhasil diajukan ke alur Multi-Approval.",
            'transaction' => $trx->fresh(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker', 'checker', 'approvalHistories.approver']),
            'flow_steps' => $flowSteps,
            'approval_histories' => $trx->approvalHistories()->with('approver')->get(),
        ]);
    }

    /**
     * Validate request parameters for both storing and updating a transaction.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: bool}
     */
    private function validateTransactionRequest(Request $request): array
    {
        $claimScope = strtoupper((string) $request->input('claim_scope', 'GENERAL'));
        if (! in_array($claimScope, ['BULKY', 'EMPLOYEE', 'GENERAL'], true)) {
            abort(response()->json(['message' => 'Tipe klaim (claim_scope) tidak valid.'], 422));
        }

        $rawLines = $request->input('claim_lines');
        if (is_string($rawLines)) {
            $decoded = json_decode($rawLines, true);
            if (is_array($decoded)) {
                $request->merge(['claim_lines' => $decoded]);
            }
        }

        if ($claimScope === 'GENERAL') {
            $validated = $request->validate([
                'training_class_id' => 'nullable|exists:training_classes,id',
                'training_program_id' => 'nullable|exists:training_programs,id',
                'category' => 'required|string|max:100',
                'description' => 'required|string',
                'amount' => 'required|numeric|min:1000',
                'receipt_attachment_url' => 'nullable|string|max:255',
                'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:15360',
                'is_submit' => 'nullable',
            ]);
        } else {
            $validated = $request->validate([
                'training_program_id' => 'required|exists:training_programs,id',
                'training_class_id' => 'nullable|exists:training_classes,id',
                'class_enrollment_id' => 'nullable|exists:class_enrollments,id',
                'description' => 'nullable|string',
                'budget_key' => 'nullable|string|max:80',
                'amount' => 'nullable|numeric|min:0',
                'claim_lines' => 'nullable|array',
                'claim_lines.*.budget_key' => 'required_with:claim_lines|string|max:80',
                'claim_lines.*.class_enrollment_id' => 'nullable|integer|exists:class_enrollments,id',
                'claim_lines.*.training_class_id' => 'nullable|integer|exists:training_classes,id',
                'claim_lines.*.term_label' => 'nullable|string|max:100',
                'claim_lines.*.notes' => 'nullable|string|max:500',
                'claim_lines.*.file_index' => 'nullable|integer|min:0',
                'claim_lines.*.existing_file_path' => 'nullable|string|max:255',
                'claim_lines.*.existing_file_name' => 'nullable|string|max:255',
                'claim_lines.*.amount' => 'required_with:claim_lines|numeric|min:0',
                'claim_lines.*.dpp_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.ppn_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.pph_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.total_transfer' => 'nullable|numeric|min:0',
                'claim_lines.*.nik_or_acc_no' => 'nullable|string|max:120',
                'claim_lines.*.acc_name' => 'nullable|string|max:200',
                'claim_lines.*.bank_name' => 'nullable|string|max:100',
                'claim_lines.*.invoice_number' => 'nullable|string|max:120',
                'claim_lines.*.payment_code' => 'nullable|string|max:80',
                'claim_lines.*.payee_type' => 'nullable|string|in:VENDOR,PARTICIPANT,PIC',
                'claim_lines.*.split_participants' => 'nullable|array',
                'claim_lines.*.split_participants.*.class_enrollment_id' => 'nullable|integer',
                'claim_lines.*.split_participants.*.nik' => 'nullable|string|max:80',
                'claim_lines.*.split_participants.*.participant_name' => 'nullable|string|max:200',
                'claim_lines.*.split_participants.*.nik_or_acc_no' => 'nullable|string|max:120',
                'claim_lines.*.split_participants.*.acc_name' => 'nullable|string|max:200',
                'claim_lines.*.split_participants.*.bank_name' => 'nullable|string|max:100',
                'claim_lines.*.split_participants.*.amount' => 'nullable|numeric|min:0',
                'claim_lines.*.split_participants.*.dpp_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.split_participants.*.ppn_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.split_participants.*.pph_amount' => 'nullable|numeric|min:0',
                'claim_lines.*.split_participants.*.total_transfer' => 'nullable|numeric|min:0',
                'termin_files' => 'nullable|array',
                'termin_files.*' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:15360',
                'receipt_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:15360',
                'receipt_attachment_url' => 'nullable|string|max:255',
                'is_submit' => 'nullable',
            ]);
        }

        $isSubmit = $request->has('is_submit') ? $request->boolean('is_submit', true) : true;

        return [$claimScope, $validated, $isSubmit];
    }

    /**
     * Resolve and build normalized payload attributes (lines, files, budget variance) for store/update.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function prepareTransactionPayload(Request $request, array $validated, string $claimScope, ?int $excludeTransactionId = null): array
    {
        $receiptFilePath = null;
        $receiptFileName = null;
        $receiptUrl = $validated['receipt_attachment_url'] ?? null;

        if ($request->hasFile('receipt_file')) {
            $file = $request->file('receipt_file');
            $receiptFileName = $file->getClientOriginalName();
            $receiptFilePath = PrivateStorage::store($file, 'attachments/transactions');
            $receiptUrl = '/storage/'.$receiptFilePath;
        }

        $programId = $validated['training_program_id'] ?? null;
        $classId = $validated['training_class_id'] ?? null;
        $enrollmentId = $validated['class_enrollment_id'] ?? null;

        if ($claimScope === 'GENERAL') {
            if (! $programId && $classId) {
                $programId = TrainingClass::where('id', $classId)->value('program_id');
            }

            return [
                'training_class_id' => $classId,
                'training_program_id' => $programId,
                'claim_scope' => 'GENERAL',
                'class_enrollment_id' => null,
                'budget_key' => null,
                'category' => $validated['category'],
                'description' => $validated['description'],
                'amount' => (float) $validated['amount'],
                'claim_lines' => null,
                'receipt_attachment_url' => $receiptUrl,
                'receipt_file_path' => $receiptFilePath,
                'receipt_file_name' => $receiptFileName,
            ];
        }

        $program = TrainingProgram::lockForUpdate()->findOrFail((int) $programId);
        $summary = $this->budgetSync->getClaimableSummary($program, $excludeTransactionId);

        $requestedLines = collect($validated['claim_lines'] ?? [])
            ->filter(fn ($l) => ! empty($l['budget_key']) && (float) ($l['amount'] ?? 0) > 0)
            ->values();

        if ($requestedLines->isEmpty() && ! empty($validated['budget_key']) && (float) ($validated['amount'] ?? 0) > 0) {
            $requestedLines = collect([[
                'budget_key' => $validated['budget_key'],
                'class_enrollment_id' => $enrollmentId,
                'training_class_id' => $classId,
                'term_label' => 'Pembayaran',
                'notes' => $validated['description'] ?? '',
                'amount' => (float) $validated['amount'],
            ]]);
        }

        if ($requestedLines->isEmpty()) {
            throw new \RuntimeException('Minimal 1 termin pembayaran dan nominal lebih dari Rp 0 harus diisi.', 422);
        }

        $availableByKey = collect($summary['bulky_claims'])->keyBy('key');
        $enrollmentsById = [];
        if ($claimScope === 'BULKY') {
            $missingLabelFn = fn (string $k) => "Komponen budget '{$k}' tidak ditemukan pada program {$program->program_code}.";
        } else {
            foreach ($summary['employee_classes'] as $cls) {
                foreach ($cls['enrollments'] as $enr) {
                    $enrollmentsById[(int) $enr['class_enrollment_id']] = [
                        'class_id' => (int) $cls['id'],
                        'class_code' => $cls['class_code'] ?? '',
                        'batch_name' => $cls['batch_name'] ?? '',
                        'class_enrollment_id' => (int) $enr['class_enrollment_id'],
                        'participant_name' => $enr['participant_name'] ?? '',
                        'nik' => $enr['nik'] ?? '',
                        'items_by_key' => collect($enr['items'])->keyBy('key'),
                    ];
                }
            }
            $missingLabelFn = fn (string $k) => "Komponen budget '{$k}' tidak ditemukan pada program {$program->program_code}.";
        }

        $storedTerminFiles = [];
        $uploadedTerminFiles = $request->file('termin_files', []);
        if (is_array($uploadedTerminFiles)) {
            foreach ($uploadedTerminFiles as $fIdx => $uploadedFile) {
                if ($uploadedFile) {
                    $storedPath = PrivateStorage::store($uploadedFile, 'attachments/transactions');
                    $storedTerminFiles[$fIdx] = [
                        'path' => $storedPath,
                        'name' => $uploadedFile->getClientOriginalName(),
                        'url' => '/storage/'.$storedPath,
                    ];
                }
            }
        }

        $fallbackReceipt = $receiptFilePath ? [
            'path' => $receiptFilePath,
            'name' => $receiptFileName,
            'url' => $receiptUrl,
        ] : null;

        [$enrichedLines, $totalAmount] = $this->buildEnrichedClaimLines(
            $requestedLines,
            $availableByKey,
            $missingLabelFn,
            $storedTerminFiles,
            $fallbackReceipt,
            trim((string) ($validated['description'] ?? '')),
            ! empty($receiptUrl),
            $claimScope,
            $enrollmentsById,
            $enrollmentId ? (int) $enrollmentId : null
        );

        if ($claimScope === 'EMPLOYEE') {
            $usedEnrollIds = collect($enrichedLines)->pluck('class_enrollment_id')->filter()->unique()->values();
            $usedClassIds = collect($enrichedLines)->pluck('training_class_id')->filter()->unique()->values();
            $enrollmentId = $usedEnrollIds->count() === 1 ? (int) $usedEnrollIds->first() : null;
            $classId = $usedClassIds->count() === 1 ? (int) $usedClassIds->first() : null;
        }

        if (! $receiptFilePath && ! empty($enrichedLines[0]['receipt_file_path'])) {
            $receiptFilePath = $enrichedLines[0]['receipt_file_path'];
            $receiptFileName = $enrichedLines[0]['receipt_file_name'] ?? basename($receiptFilePath);
            $receiptUrl = '/storage/'.$receiptFilePath;
        }

        $categorySummary = collect($enrichedLines)->pluck('label')->unique()->implode(', ');
        if (strlen($categorySummary) > 95) {
            $categorySummary = substr($categorySummary, 0, 92).'...';
        }

        $description = trim((string) ($validated['description'] ?? ''));
        if ($description === '') {
            $description = collect($enrichedLines)
                ->map(function ($cl) {
                    $prefix = ! empty($cl['participant_name']) ? ($cl['participant_name'].' • ') : '';

                    return $prefix.($cl['label'] ?? $cl['budget_key']).' ('.($cl['term_label'] ?? 'Termin').')';
                })
                ->implode('; ');
        }

        return [
            'training_class_id' => $classId,
            'training_program_id' => $program->id,
            'claim_scope' => $claimScope,
            'class_enrollment_id' => $enrollmentId,
            'budget_key' => count($enrichedLines) === 1 ? $enrichedLines[0]['budget_key'] : 'MULTI',
            'tna_proposal_id' => $program->tna_proposal_id,
            'category' => $categorySummary,
            'description' => $description,
            'amount' => $totalAmount,
            'claim_lines' => $enrichedLines,
            'receipt_attachment_url' => $receiptUrl,
            'receipt_file_path' => $receiptFilePath,
            'receipt_file_name' => $receiptFileName,
        ];
    }

    /**
     * Build enriched claim/payment termin lines with cumulative over-budget variance and per-termin files/notes.
     *
     * @param  Collection<int, array<string, mixed>>  $requestedLines
     * @param  Collection<string, array<string, mixed>>  $availableByKey
     * @param  array<int|string, array<string, string>>  $storedTerminFiles
     * @param  array<string, ?string>|null  $fallbackReceipt
     * @param  array<int, array<string, mixed>>  $enrollmentsById
     * @return array{0: array<int, array<string, mixed>>, 1: float}
     */
    private function buildEnrichedClaimLines(
        $requestedLines,
        $availableByKey,
        callable $missingMessageFn,
        array $storedTerminFiles = [],
        ?array $fallbackReceipt = null,
        string $fallbackDescription = '',
        bool $hasExternalReceiptUrl = false,
        string $claimScope = 'BULKY',
        array $enrollmentsById = [],
        ?int $defaultEnrollmentId = null
    ): array {
        $enrichedLines = [];
        $totalAmount = 0.0;
        $runningClaimedByKey = [];

        foreach ($requestedLines as $idx => $line) {
            $k = $line['budget_key'];
            $amt = (float) $line['amount'];
            $enrInfo = null;
            $lineEnrollId = null;

            if ($claimScope === 'EMPLOYEE') {
                $lineEnrollId = (int) ($line['class_enrollment_id'] ?? $defaultEnrollmentId ?? 0);
                if ($lineEnrollId <= 0 || ! isset($enrollmentsById[$lineEnrollId])) {
                    throw new \RuntimeException('Karyawan yang dipilih tidak terdaftar di batch kelas program ini.', 422);
                }
                $enrInfo = $enrollmentsById[$lineEnrollId];
                $available = $enrInfo['items_by_key']->get($k);
                if (! $available) {
                    $schemaRow = $availableByKey->get($k);
                    if (! $schemaRow) {
                        throw new \RuntimeException($missingMessageFn($k), 422);
                    }
                    $available = [
                        'key' => $k,
                        'label_en' => $schemaRow['label_en'] ?? $k,
                        'label_id' => $schemaRow['label_id'] ?? $k,
                        'base_budget' => 0.0,
                        'total_claimed' => 0.0,
                    ];
                }
                $runningKey = "{$lineEnrollId}::{$k}";
            } else {
                $available = $availableByKey->get($k);
                if (! $available) {
                    throw new \RuntimeException($missingMessageFn($k), 422);
                }
                $runningKey = $k;
            }

            $participantPrefix = $enrInfo ? ($enrInfo['participant_name'].' • ') : '';

            $fileIdx = $line['file_index'] ?? null;
            $lineFile = ($fileIdx !== null && isset($storedTerminFiles[$fileIdx]))
                ? $storedTerminFiles[$fileIdx]
                : null;
            if (! $lineFile && ! empty($line['existing_file_path'])) {
                $lineFile = [
                    'path' => (string) $line['existing_file_path'],
                    'name' => ! empty($line['existing_file_name'])
                        ? (string) $line['existing_file_name']
                        : basename((string) $line['existing_file_path']),
                ];
            }
            if (! $lineFile) {
                $lineFile = $fallbackReceipt;
            }
            if (! $lineFile && ! $hasExternalReceiptUrl) {
                $label = $available['label_id'] ?? $available['label_en'] ?? $k;
                $termLabel = trim((string) ($line['term_label'] ?? ('Termin '.($idx + 1))));
                throw new \RuntimeException("Setiap termin pembayaran wajib mengunggah file bukti ({$participantPrefix}{$label} — {$termLabel}).", 422);
            }

            $notes = trim((string) ($line['notes'] ?? ''));
            if ($notes === '') {
                $notes = $fallbackDescription;
            }
            if ($notes === '') {
                $label = $available['label_id'] ?? $available['label_en'] ?? $k;
                $termLabel = trim((string) ($line['term_label'] ?? ('Termin '.($idx + 1))));
                throw new \RuntimeException("Setiap termin pembayaran wajib mengisi keterangan ({$participantPrefix}{$label} — {$termLabel}).", 422);
            }

            $baseBudget = (float) $available['base_budget'];
            if (! array_key_exists($runningKey, $runningClaimedByKey)) {
                $runningClaimedByKey[$runningKey] = (float) $available['total_claimed'];
            }
            $alreadyClaimed = $runningClaimedByKey[$runningKey];
            $remainingAfter = ($baseBudget - $alreadyClaimed) - $amt;
            $runningClaimedByKey[$runningKey] = $alreadyClaimed + $amt;

            $totalAmount += $amt;
            $lineEntry = [
                'budget_key' => $k,
                'label' => $available['label_id'] ?? $available['label_en'] ?? $k,
                'term_label' => trim((string) ($line['term_label'] ?? ('Termin '.($idx + 1)))) ?: 'Pembayaran',
                'notes' => $notes,
                'receipt_file_path' => $lineFile['path'] ?? null,
                'receipt_file_name' => $lineFile['name'] ?? null,
                'base_budget' => $baseBudget,
                'already_claimed_before' => $alreadyClaimed,
                'claim_amount' => $amt,
                'remaining_after' => $remainingAfter,
                'over_budget_amount' => max(0.0, -$remainingAfter),
            ];

            if (! empty($line['training_class_id'])) {
                $lineEntry['training_class_id'] = (int) $line['training_class_id'];
            }
            if (! empty($line['payee_type'])) {
                $lineEntry['payee_type'] = $line['payee_type'];
            }
            foreach (['dpp_amount', 'ppn_amount', 'pph_amount', 'total_transfer'] as $taxKey) {
                if (array_key_exists($taxKey, $line) && $line[$taxKey] !== null && $line[$taxKey] !== '') {
                    $lineEntry[$taxKey] = (float) $line[$taxKey];
                }
            }
            foreach (['nik_or_acc_no', 'acc_name', 'bank_name', 'invoice_number', 'payment_code'] as $metaKey) {
                if (! empty($line[$metaKey])) {
                    $lineEntry[$metaKey] = (string) $line[$metaKey];
                }
            }
            if (! empty($line['split_participants']) && is_array($line['split_participants'])) {
                $lineEntry['split_participants'] = $line['split_participants'];
            }

            if ($enrInfo) {
                $lineEntry['class_enrollment_id'] = $lineEnrollId;
                $lineEntry['training_class_id'] = $enrInfo['class_id'];
                $lineEntry['class_code'] = $enrInfo['class_code'];
                $lineEntry['participant_name'] = $enrInfo['participant_name'];
                $lineEntry['participant_nik'] = $enrInfo['nik'];
            }

            $enrichedLines[] = $lineEntry;
        }

        return [$enrichedLines, $totalAmount];
    }

    private function getActiveTransactionFlowSteps()
    {
        $mod = ApprovalModule::where('module_code', 'transaction')->first();

        return $mod
            ? $mod->flowSteps()->where('is_active', true)->orderBy('step_order')->get()
            : collect();
    }

    private function recordTransactionHistory(
        FinancialTransaction $trx,
        $user,
        int $stepOrder,
        string $stepName,
        string $action,
        ?string $notes,
        ?float $approvedAmount = null
    ): void {
        ApprovalHistory::create([
            'module_code' => 'transaction',
            'record_id' => $trx->id,
            'step_order' => $stepOrder,
            'step_name' => $stepName,
            'approver_id' => $user?->id,
            'approver_name' => $user?->name ?? 'System',
            'approver_nik' => $user?->nik,
            'role_name' => $user?->role_name ?? 'Admin',
            'action' => $action,
            'notes' => $notes,
            'approved_amount' => $approvedAmount,
            'action_at' => now(),
        ]);
    }

    private function generateNextTrxNumber(): string
    {
        return FinancialTransaction::generateNextTrxNumber();
    }

    /**
     * POST /api/transactions/{id}/workflow-action
     * Multi-Approval berjenjang untuk Pembayaran & Klaim Anggaran (APPROVE, REJECT, REQUEST_REVISION).
     */
    public function workflowAction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,APPROVED,REJECT,REJECTED,REQUEST_REVISION',
            'notes' => 'required|string|min:3',
        ]);

        return $this->processTransactionApproval($request, $id, $validated['decision'], trim($validated['notes']));
    }

    /**
     * POST /api/transactions/{id}/approve
     * Alias kompatibel yang tetap mendukung multi-approval berjenjang + Dual-Control.
     */
    public function approveTransaction(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,APPROVED,REJECT,REJECTED,REQUEST_REVISION',
            'checker_notes' => 'nullable|string',
            'notes' => 'nullable|string',
        ]);

        $notes = trim((string) ($validated['notes'] ?? $validated['checker_notes'] ?? ''));
        if ($notes === '') {
            $notes = str_starts_with($validated['decision'], 'REJECT')
                ? 'Ditolak oleh verifikator.'
                : ($validated['decision'] === 'REQUEST_REVISION' ? 'Diminta revisi oleh verifikator.' : 'Disetujui sesuai dokumen bukti.');
        }

        return $this->processTransactionApproval($request, $id, $validated['decision'], $notes);
    }

    private function processTransactionApproval(Request $request, int $id, string $rawDecision, string $notes): JsonResponse
    {
        $trx = FinancialTransaction::with('trainingClass')->findOrFail($id);
        $user = $request->user();
        $userRole = $user?->role_name ?? '';
        $isSuperAdmin = ($userRole === 'Super Admin' || ($user?->level && $user->level->is_admin));

        // Dual-Control Perbankan: Maker dilarang menyetujui / memproses transaksi miliknya sendiri
        if ((int) $trx->maker_id === (int) $user->id) {
            return response()->json([
                'message' => 'Pelanggaran Standar Keuangan Perbankan: Maker dilarang menyetujui voucher dana miliknya!',
            ], 403);
        }

        if (! in_array($trx->status, ['PENDING_APPROVAL', 'REVISED'], true)) {
            return response()->json([
                'message' => "Transaksi {$trx->trx_number} sudah berstatus {$trx->status}.",
            ], 422);
        }

        $flowSteps = $this->getActiveTransactionFlowSteps();
        if ($flowSteps->isEmpty()) {
            return response()->json([
                'message' => 'Konfigurasi tahapan persetujuan transaksi tidak ditemukan.',
            ], 422);
        }

        $stepOrder = (int) ($trx->current_step_order ?: 1);
        $currentStep = $flowSteps->firstWhere('step_order', $stepOrder);

        if (! $currentStep) {
            return response()->json([
                'message' => "Tahapan persetujuan ke-{$stepOrder} tidak ditemukan dalam konfigurasi workflow aktif.",
            ], 422);
        }

        if (! $isSuperAdmin && $currentStep->role_name !== $userRole) {
            return response()->json([
                'message' => "Anda tidak memiliki hak otorisasi untuk tahapan saat ini ({$currentStep->step_name}).",
            ], 403);
        }

        $stepName = $currentStep->step_name;
        $oldStatus = $trx->status;

        $normalizedDecision = match ($rawDecision) {
            'APPROVED' => 'APPROVE',
            'REJECTED' => 'REJECT',
            default => $rawDecision,
        };

        $msg = '';
        DB::transaction(function () use ($trx, $user, $normalizedDecision, $notes, $flowSteps, $stepOrder, $stepName, &$msg) {
            if ($normalizedDecision === 'APPROVE') {
                $nextStep = $flowSteps->first(fn ($s) => (int) $s->step_order > $stepOrder);

                $this->recordTransactionHistory($trx, $user, $stepOrder, $stepName, 'APPROVED', $notes, (float) $trx->amount);

                if ($nextStep) {
                    $trx->update([
                        'status' => 'PENDING_APPROVAL',
                        'current_step_order' => $nextStep->step_order,
                        'approval_status_badge' => "Menunggu {$nextStep->step_name}",
                        'checker_id' => $user->id,
                        'checker_notes' => $notes,
                    ]);
                    $msg = "Tahapan '{$stepName}' disetujui. Transaksi {$trx->trx_number} diteruskan ke: {$nextStep->step_name}.";
                } else {
                    $trx->update([
                        'status' => 'APPROVED',
                        'current_step_order' => $stepOrder,
                        'approval_status_badge' => 'Disetujui Final',
                        'checker_id' => $user->id,
                        'checker_notes' => $notes,
                        'approved_at' => now(),
                        'disbursed_at' => now(),
                    ]);
                    $msg = "Transaksi {$trx->trx_number} telah disetujui secara FINAL.";
                }
            } elseif ($normalizedDecision === 'REJECT') {
                $this->recordTransactionHistory($trx, $user, $stepOrder, $stepName, 'REJECTED', $notes, 0);
                $trx->update([
                    'status' => 'REJECTED',
                    'approval_status_badge' => "Ditolak ({$stepName})",
                    'checker_id' => $user->id,
                    'checker_notes' => $notes,
                    'approved_at' => now(),
                    'disbursed_at' => null,
                ]);
                $msg = "Transaksi {$trx->trx_number} DITOLAK pada tahapan {$stepName}.";
            } else {
                // REQUEST_REVISION
                $this->recordTransactionHistory($trx, $user, $stepOrder, $stepName, 'REVISED', $notes, null);
                $trx->update([
                    'status' => 'REVISED',
                    'approval_status_badge' => 'Perlu Revisi Pengusul',
                    'checker_id' => $user->id,
                    'checker_notes' => $notes,
                ]);
                $msg = "Transaksi {$trx->trx_number} dikembalikan untuk revisi pada tahapan {$stepName}.";
            }

            $programId = $trx->training_program_id ?: $trx->trainingClass?->program_id;
            if ($programId && ($program = TrainingProgram::find($programId))) {
                $this->budgetSync->recalculateProgramRealization($program);
            }
        });

        AuditLog::record('CHECKER_DECISION_FINANCIAL', $trx, ['status' => $oldStatus], [
            'decision' => $normalizedDecision,
            'trx_number' => $trx->trx_number,
            'step_order' => $stepOrder,
            'amount' => $trx->amount,
            'checker' => $user->nik,
        ]);

        return response()->json([
            'message' => $msg,
            'transaction' => $trx->fresh(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker', 'checker', 'approvalHistories.approver']),
            'flow_steps' => $flowSteps,
            'approval_histories' => $trx->approvalHistories()->with('approver')->get(),
        ]);
    }

    /**
     * GET /api/tasks
     * List all tasks (both class-linked and standalone/non-class tasks).
     */
    public function indexTasks(): JsonResponse
    {
        $tasks = TrainingTask::with(['trainingClass.program', 'enrollment', 'karyawan', 'creator', 'grader'])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'tasks' => $tasks,
        ]);
    }

    /**
     * POST /api/tasks
     * Create / submit a task (supports both with-class enrollment OR without-class / standalone employee).
     */
    public function storeTask(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'training_class_id' => 'nullable|exists:training_classes,id',
            'class_enrollment_id' => 'nullable|exists:class_enrollments,id',
            'karyawan_id' => 'nullable|integer',
            'participant_name' => 'nullable|string|max:150',
            'participant_nik' => 'nullable|string|max:50',
            'deadline' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'file' => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png|max:10240',
        ]);

        if (! $request->hasFile('file') && empty(trim((string) ($validated['notes'] ?? '')))) {
            return response()->json([
                'message' => 'Silakan unggah dokumen tugas atau isi catatan/rencana aksi terlebih dahulu.',
            ], 422);
        }

        $user = $request->user();
        $class = ! empty($validated['training_class_id'])
            ? TrainingClass::with('program')->find((int) $validated['training_class_id'])
            : null;
        $enrollment = ! empty($validated['class_enrollment_id'])
            ? ClassEnrollment::with(['trainingClass.program', 'user'])->find((int) $validated['class_enrollment_id'])
            : null;
        if ($enrollment && ! $class) {
            $class = $enrollment->trainingClass;
        }
        $karyawan = ! empty($validated['karyawan_id'])
            ? Karyawan::with('user')->find((int) $validated['karyawan_id'])
            : null;

        $participantName = trim((string) (
            $enrollment?->participant_name
            ?? $karyawan?->nama
            ?? $validated['participant_name']
            ?? $user?->name
            ?? ''
        ));
        $participantNik = $enrollment?->nik
            ?? $karyawan?->nik
            ?? ($validated['participant_nik'] ?? $user?->nik);
        $targetUserId = $enrollment?->user_id ?? $karyawan?->user?->id ?? null;

        if ($participantName === '') {
            return response()->json([
                'message' => 'Nama peserta / karyawan pelaksana tugas wajib diisi.',
            ], 422);
        }

        $filePath = null;
        $fileName = null;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $filePath = PrivateStorage::store($file, 'attachments/tasks');
        }

        $defaultTitle = $class?->program?->title
            ? "Action Learning Plan: {$class->program->title}"
            : 'Penugasan & Rencana Aksi Mandiri';
        $title = trim((string) ($validated['title'] ?? '')) ?: $defaultTitle;

        $seq = TrainingTask::count() + 1;
        $taskCode = 'TSK-'.date('Y').'-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (TrainingTask::where('task_code', $taskCode)->exists()) {
            $seq++;
            $taskCode = 'TSK-'.date('Y').'-'.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $task = TrainingTask::create([
            'task_code' => $taskCode,
            'training_class_id' => $class?->id,
            'class_enrollment_id' => $enrollment?->id,
            'karyawan_id' => $karyawan?->karyawan_id,
            'user_id' => $targetUserId,
            'participant_name' => $participantName,
            'participant_nik' => $participantNik,
            'title' => $title,
            'notes' => $validated['notes'] ?? null,
            'file_path' => $filePath,
            'file_name' => $fileName,
            'deadline' => $validated['deadline'] ?? $class?->end_date,
            'status' => 'SUBMITTED',
            'created_by' => $user?->id,
        ]);

        if ($enrollment) {
            $submissionUrl = $filePath ? '/storage/'.$filePath : $enrollment->task_submission_url;
            $enrollment->update([
                'task_submission_url' => $submissionUrl,
                'task_submitted_at' => now(),
                'elapse_progress_pct' => max((int) ($enrollment->elapse_progress_pct ?? 0), 90),
            ]);
        }

        AuditLog::record('CREATE_TRAINING_TASK', $task, null, [
            'task_code' => $task->task_code,
            'training_class_id' => $task->training_class_id,
            'participant_name' => $task->participant_name,
            'title' => $task->title,
        ]);

        return response()->json([
            'message' => "Tugas {$task->task_code} berhasil disimpan.",
            'task' => $task->fresh(['trainingClass.program', 'enrollment', 'karyawan', 'creator']),
        ], 201);
    }

    /**
     * GET /api/tasks/{id}/file
     * Download attached task document.
     */
    public function downloadTaskFile(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $task = TrainingTask::with(['enrollment', 'trainingClass'])->findOrFail($id);

        if (! Gate::forUser($request->user())->allows('downloadFile', $task)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses untuk mengunduh berkas tugas ini.',
            ], 403);
        }

        $disk = PrivateStorage::resolveDisk($task->file_path);
        if (! $disk) {
            return response()->json([
                'message' => 'Berkas lampiran tugas tidak ditemukan.',
            ], 404);
        }

        return Storage::disk($disk)->download(
            $task->file_path,
            $task->file_name ?: basename($task->file_path)
        );
    }

    /**
     * POST /api/tasks/{id}/grade
     * Grade a task (both standalone or class-linked, updating linked enrollment if present).
     */
    public function gradeTask(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'task_score' => 'required|numeric|min:0|max:100',
            'post_test_score' => 'nullable|numeric|min:0|max:100',
            'task_feedback' => 'nullable|string|max:2000',
        ]);

        $task = TrainingTask::with(['enrollment.trainingClass.program'])->findOrFail($id);
        $user = $request->user();

        $taskScore = (float) $validated['task_score'];
        $task->update([
            'score' => $taskScore,
            'feedback' => $validated['task_feedback'] ?? null,
            'status' => 'GRADED',
            'graded_by' => $user?->id,
            'graded_at' => now(),
        ]);

        if ($task->enrollment) {
            $enrollment = $task->enrollment;
            $passingGrade = $this->scoring->resolvePassingGrade($enrollment->trainingClass);
            $preScore = $enrollment->pre_test_score !== null ? (float) $enrollment->pre_test_score : null;
            $postScore = isset($validated['post_test_score'])
                ? (float) $validated['post_test_score']
                : ($enrollment->post_test_score !== null ? (float) $enrollment->post_test_score : $taskScore);

            $eval = $this->scoring->evaluateScores($preScore, $postScore, $taskScore, $passingGrade, $enrollment->completion_status ?? 'ONGOING');
            $enrollment->update([
                'post_test_score' => $postScore,
                'task_score' => $taskScore,
                'final_score' => $eval['final_score'],
                'grade' => $eval['grade'],
                'task_feedback' => $validated['task_feedback'] ?? null,
                'completion_status' => $eval['completion_status'],
                'elapse_progress_pct' => 100,
            ]);
            $this->scoring->issueCertificateIfEligible($enrollment->fresh(['trainingClass.program']));
        }

        AuditLog::record('GRADE_TRAINING_TASK', $task, null, [
            'task_code' => $task->task_code,
            'score' => $taskScore,
        ]);

        return response()->json([
            'message' => "Penilaian tugas {$task->task_code} berhasil disimpan ({$taskScore}/100).",
            'task' => $task->fresh(['trainingClass.program', 'enrollment', 'karyawan', 'creator', 'grader']),
        ]);
    }

    public function submitTask(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'notes' => 'nullable|string|max:2000',
            'file' => 'nullable|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,jpg,jpeg,png|max:10240',
        ]);

        $enrollment = ClassEnrollment::findOrFail($id);
        $user = $request->user();

        $isAdminOrFacilitator = in_array(
            $user->role_name ?? '',
            ['Super Admin', 'HC Learning Head (Checker)', 'HC Training (Maker)', 'Staff HC Training (Maker)', 'Facilitator / Trainer', 'Facilitator'],
            true
        );

        if ((int) $enrollment->user_id !== (int) $user->id && ! $isAdminOrFacilitator) {
            return response()->json([
                'message' => 'Anda tidak memiliki otorisasi untuk mengumpulkan tugas peserta lain.',
            ], 403);
        }

        $submissionUrl = $enrollment->task_submission_url;
        $storedFileName = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $storedPath = PrivateStorage::store($file, 'attachments/tasks');
            $submissionUrl = '/storage/'.$storedPath;
            $storedFileName = $file->getClientOriginalName();
        } elseif (! empty($validated['notes'])) {
            $nikClean = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($user->nik ?? 'bws'));
            $notePath = "attachments/tasks/action_plan_{$nikClean}_{$enrollment->id}_".time().'.txt';
            PrivateStorage::put($notePath, $validated['notes']);
            $submissionUrl = '/storage/'.$notePath;
            $storedFileName = basename($notePath);
        } else {
            return response()->json([
                'message' => 'Silakan unggah berkas Action Plan atau isi catatan implementasi terlebih dahulu.',
            ], 422);
        }

        $enrollment->update([
            'task_submission_url' => $submissionUrl,
            'task_submitted_at' => now(),
            'elapse_progress_pct' => max((int) ($enrollment->elapse_progress_pct ?? 0), 90),
        ]);

        AuditLog::record('PARTICIPANT_SUBMIT_TASK', $enrollment, null, [
            'class_id' => $enrollment->training_class_id,
            'file' => $storedFileName,
            'url' => $submissionUrl,
        ]);

        return response()->json([
            'message' => 'Tugas Paska Pelatihan / Action Plan berhasil disubmit ke Facilitator.',
            'enrollment' => $enrollment->fresh(['trainingClass.program', 'user']),
        ]);
    }

    public function gradeParticipant(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'post_test_score' => 'required|numeric|min:0|max:100',
            'task_score' => 'required|numeric|min:0|max:100',
            'task_feedback' => 'nullable|string',
        ]);

        $enrollment = ClassEnrollment::with(['trainingClass.program'])->findOrFail($id);
        $passingGrade = $this->scoring->resolvePassingGrade($enrollment->trainingClass);

        $preScore = $enrollment->pre_test_score !== null ? (float) $enrollment->pre_test_score : null;
        $postScore = (float) $request->post_test_score;
        $taskScore = (float) $request->task_score;

        $eval = $this->scoring->evaluateScores($preScore, $postScore, $taskScore, $passingGrade, $enrollment->completion_status ?? 'ONGOING');

        $enrollment->update([
            'post_test_score' => $postScore,
            'task_score' => $taskScore,
            'final_score' => $eval['final_score'],
            'grade' => $eval['grade'],
            'task_feedback' => $request->task_feedback,
            'completion_status' => $eval['completion_status'],
            'elapse_progress_pct' => 100,
        ]);

        $certId = $this->scoring->issueCertificateIfEligible($enrollment->fresh(['trainingClass.program']));

        AuditLog::record('FACILITATOR_GRADE_PARTICIPANT', $enrollment, null, [
            'final_score' => $eval['final_score'],
            'passed' => $eval['completion_status'] === 'PASSED',
            'certificate_id' => $certId,
        ]);

        return response()->json([
            'message' => "Penilaian peserta berhasil disimpan. Nilai akhir: {$eval['final_score']} (".($eval['completion_status'] === 'PASSED' ? 'LULUS' : 'REMEDIAL').')',
            'enrollment' => $enrollment->fresh(['trainingClass.program', 'user']),
        ]);
    }
}
