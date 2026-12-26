<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\PaymentDetail;
use App\Models\PaymentForm;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Services\PaymentWorkflowService;
use App\Services\ProgramBudgetSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentFlowApiController extends Controller
{
    public function __construct(
        private readonly PaymentWorkflowService $paymentWorkflow,
        private readonly ProgramBudgetSyncService $budgetSync,
    ) {}

    /**
     * GET /api/transactions/monitoring
     * Aggregated analytics for Monitoring Transactions (KPIs, Component Pie Chart, Status Pie Chart,
     * Program Budget vs Realization Bar Chart, Monthly Vendor vs Participant Trend Bar Chart).
     */
    public function monitoring(Request $request): JsonResponse
    {
        $yearFilter = $request->filled('year') && $request->year !== 'ALL' ? (int) $request->year : null;
        $progFilter = $request->filled('training_program_id') && $request->training_program_id !== 'ALL'
            ? (int) $request->training_program_id
            : null;

        $years = TrainingProgram::whereNotNull('year')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year')
            ->values()
            ->all();

        $programsQuery = TrainingProgram::orderByDesc('year')->orderByDesc('id');
        if ($yearFilter) {
            $programsQuery->where('year', $yearFilter);
        }
        $allProgramsInYear = $programsQuery->get(['id', 'program_code', 'title', 'year', 'total_budget', 'realization_amount', 'status']);

        $filteredPrograms = $progFilter
            ? $allProgramsInYear->where('id', $progFilter)->values()
            : $allProgramsInYear;

        $progIds = $filteredPrograms->pluck('id')->all();

        $detailsQuery = PaymentDetail::query();
        if ($yearFilter || $progFilter) {
            $detailsQuery->whereIn('training_program_id', count($progIds) > 0 ? $progIds : [-1]);
        }
        $details = $detailsQuery->get();

        $trxQuery = FinancialTransaction::query();
        if ($yearFilter || $progFilter) {
            $trxQuery->whereIn('training_program_id', count($progIds) > 0 ? $progIds : [-1]);
        }
        $transactions = $trxQuery->get();

        $totalBudget = (float) $filteredPrograms->sum('total_budget');
        $activeDetails = $details->where('validation_status', '!=', 'REJECTED');
        $finalDetailsAmount = (float) $details->where('validation_status', 'APPROVED_FINAL')->sum('total_transfer');
        $activeDetailsAmount = (float) $activeDetails->sum('total_transfer');
        $progRealization = (float) $filteredPrograms->sum('realization_amount');
        $totalRealization = max($progRealization, $finalDetailsAmount);
        $pendingAmount = (float) $details->whereIn('validation_status', ['PENDING_LND', 'APPROVED_1', 'IN_PAYMENT_FORM'])->sum('total_transfer');

        // 1. Pie Chart 1: Spending Composition by Cost Component
        $palette = [
            '#0067AC', '#0EA5E9', '#10B981', '#F59E0B', '#8B5CF6',
            '#EC4899', '#14B8A6', '#F97316', '#6366F1', '#64748B',
        ];
        $compColumns = PaymentWorkflowService::COMPONENT_COLUMNS;
        $componentPie = [];
        $compGrand = 0.0;
        $idxColor = 0;

        foreach ($compColumns as $key => $label) {
            $rows = $activeDetails->where('budget_key', $key);
            $amt = (float) $rows->sum(fn ($d) => $d->total_transfer > 0 ? $d->total_transfer : $d->amount);
            if ($amt <= 0) {
                $idxColor++;

                continue;
            }
            $compGrand += $amt;
            $componentPie[] = [
                'key' => $key,
                'label' => $label,
                'amount' => $amt,
                'count' => $rows->count(),
                'color' => $palette[$idxColor % count($palette)],
            ];
            $idxColor++;
        }

        // Fallback if details are empty but FinancialTransactions exist
        if (empty($componentPie) && $transactions->where('status', '!=', 'REJECTED')->count() > 0) {
            $byCat = $transactions->where('status', '!=', 'REJECTED')->groupBy('category');
            $cIdx = 0;
            foreach ($byCat as $cat => $grp) {
                $amt = (float) $grp->sum('amount');
                $compGrand += $amt;
                $componentPie[] = [
                    'key' => (string) $cat,
                    'label' => (string) ($cat ?: 'General'),
                    'amount' => $amt,
                    'count' => $grp->count(),
                    'color' => $palette[$cIdx % count($palette)],
                ];
                $cIdx++;
            }
        }

        $componentPie = collect($componentPie)->map(function ($item) use ($compGrand) {
            $item['pct'] = $compGrand > 0 ? round(($item['amount'] / $compGrand) * 100, 1) : 0;

            return $item;
        })->sortByDesc('amount')->values()->all();

        // 2. Pie Chart 2: Payment Detail Validation & Approval Pipeline Status
        $statusMeta = [
            'PENDING_LND' => ['label' => 'Pending L&D (App 1)', 'color' => '#F59E0B'],
            'APPROVED_1' => ['label' => 'Validated L&D (Ready PF)', 'color' => '#0EA5E9'],
            'IN_PAYMENT_FORM' => ['label' => 'In Payment Form (PF)', 'color' => '#6366F1'],
            'APPROVED_FINAL' => ['label' => 'Final Approved (Kadiv)', 'color' => '#10B981'],
            'REJECTED' => ['label' => 'Rejected', 'color' => '#EF4444'],
        ];
        $statusTotalAmt = max(1.0, (float) $details->sum(fn ($d) => $d->total_transfer > 0 ? $d->total_transfer : $d->amount));
        $statusPie = [];
        foreach ($statusMeta as $stKey => $meta) {
            $grp = $details->where('validation_status', $stKey);
            $amt = (float) $grp->sum(fn ($d) => $d->total_transfer > 0 ? $d->total_transfer : $d->amount);
            $statusPie[] = [
                'status' => $stKey,
                'label' => $meta['label'],
                'count' => $grp->count(),
                'amount' => $amt,
                'color' => $meta['color'],
                'pct' => $details->count() > 0 ? round(($amt / $statusTotalAmt) * 100, 1) : 0,
            ];
        }

        // 3. Bar Chart 1: Program Budget vs Realization vs Pending
        $detailsByProg = $activeDetails->groupBy('training_program_id');
        $programBars = $filteredPrograms->map(function (TrainingProgram $p) use ($detailsByProg) {
            $pDetails = $detailsByProg->get($p->id, collect());
            $realizedFromDetails = (float) $pDetails->where('validation_status', 'APPROVED_FINAL')->sum('total_transfer');
            $pendingInFlow = (float) $pDetails->whereIn('validation_status', ['PENDING_LND', 'APPROVED_1', 'IN_PAYMENT_FORM'])->sum('total_transfer');
            $budget = (float) $p->total_budget;
            $realized = max((float) $p->realization_amount, $realizedFromDetails);
            $totalCommitted = $realized + $pendingInFlow;

            return [
                'id' => $p->id,
                'program_code' => $p->program_code,
                'title' => $p->title,
                'budget' => $budget,
                'realization' => $realized,
                'pending' => $pendingInFlow,
                'remaining' => $budget - $totalCommitted,
                'pct' => $budget > 0 ? round(($totalCommitted / $budget) * 100, 1) : ($totalCommitted > 0 ? 100 : 0),
                'is_over_budget' => $budget > 0 && $totalCommitted > $budget,
            ];
        })->sortByDesc(fn ($row) => max($row['budget'], $row['realization'] + $row['pending']))
            ->take(8)
            ->values()
            ->all();

        // 4. Bar Chart 2: Monthly Payment Flow (Vendor vs Participant)
        $monthNames = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];
        $monthlyBars = [];
        for ($m = 1; $m <= 12; $m++) {
            $mRows = $activeDetails->filter(function ($d) use ($m) {
                $dt = $d->transaction_date ?: $d->created_at;

                return $dt && (int) date('n', strtotime((string) $dt)) === $m;
            });
            $vendorAmt = (float) $mRows->where('payee_type', 'VENDOR')->sum('total_transfer');
            $partAmt = (float) $mRows->where('payee_type', '!=', 'VENDOR')->sum('total_transfer');
            $monthlyBars[] = [
                'month_num' => $m,
                'month_label' => $monthNames[$m],
                'vendor_amount' => $vendorAmt,
                'participant_amount' => $partAmt,
                'total_amount' => $vendorAmt + $partAmt,
                'count' => $mRows->count(),
            ];
        }

        $pfQuery = PaymentForm::orderByDesc('id');
        if ($yearFilter) {
            $pfQuery->whereYear('form_date', $yearFilter);
        }
        $paymentForms = $pfQuery->get();

        return response()->json([
            'years' => $years,
            'programs' => $allProgramsInYear->map(fn ($p) => [
                'id' => $p->id,
                'program_code' => $p->program_code,
                'title' => $p->title,
                'year' => $p->year,
            ])->values(),
            'kpis' => [
                'total_budget' => $totalBudget,
                'total_realization' => $totalRealization,
                'active_submitted_amount' => $activeDetailsAmount,
                'pending_validation_amount' => $pendingAmount,
                'remaining_budget' => $totalBudget - ($totalRealization + $pendingAmount),
                'absorption_pct' => $totalBudget > 0 ? round((($totalRealization + $pendingAmount) / $totalBudget) * 100, 1) : 0,
                'transactions_count' => $transactions->count(),
                'details_count' => $details->count(),
                'pending_lnd_count' => $details->where('validation_status', 'PENDING_LND')->count(),
                'approved_1_count' => $details->where('validation_status', 'APPROVED_1')->count(),
                'in_pf_count' => $details->where('validation_status', 'IN_PAYMENT_FORM')->count(),
                'final_approved_count' => $details->where('validation_status', 'APPROVED_FINAL')->count(),
                'rejected_count' => $details->where('validation_status', 'REJECTED')->count(),
                'payment_forms_count' => $paymentForms->count(),
                'payment_forms_amount' => (float) $paymentForms->where('status', '!=', 'REJECTED')->sum('total_amount'),
                'vendor_amount' => (float) $activeDetails->where('payee_type', 'VENDOR')->sum('total_transfer'),
                'participant_amount' => (float) $activeDetails->where('payee_type', '!=', 'VENDOR')->sum('total_transfer'),
            ],
            'component_pie' => $componentPie,
            'status_pie' => $statusPie,
            'program_bars' => $programBars,
            'monthly_bars' => $monthlyBars,
            'recent_details' => $details->sortByDesc('id')->take(6)->values(),
            'recent_forms' => $paymentForms->take(5)->values(),
        ]);
    }

    /**
     * GET /api/payment-details
     * Listing satu per satu rincian item pembayaran (Tab CF Excel) dengan status Approval 1 L&D & deteksi anti-double Check Key.
     */
    public function indexDetails(Request $request): JsonResponse
    {
        $query = PaymentDetail::with([
            'trainingProgram:id,program_code,title',
            'trainingClass:id,class_code,batch_name',
            'paymentForm:id,form_number,status',
            'validator:id,name',
            'transaction:id,trx_number,status',
        ])->orderByDesc('id');

        if ($request->filled('validation_status') && $request->validation_status !== 'ALL') {
            $query->where('validation_status', $request->validation_status);
        }
        if ($request->filled('training_program_id')) {
            $query->where('training_program_id', (int) $request->training_program_id);
        }
        if ($request->filled('payment_form_id')) {
            $query->where('payment_form_id', (int) $request->payment_form_id);
        }
        if ($request->filled('search')) {
            $s = '%'.trim((string) $request->search).'%';
            $query->where(function ($q) use ($s) {
                $q->where('detail_number', 'like', $s)
                    ->orWhere('payment_id_code', 'like', $s)
                    ->orWhere('pic_name', 'like', $s)
                    ->orWhere('cls_code', 'like', $s)
                    ->orWhere('program_code', 'like', $s)
                    ->orWhere('program_name', 'like', $s)
                    ->orWhere('category', 'like', $s)
                    ->orWhere('nik_or_acc_no', 'like', $s)
                    ->orWhere('acc_name', 'like', $s)
                    ->orWhere('payment_code', 'like', $s);
            });
        }

        $details = $query->get();

        // Compute duplicate count per check_key across non-rejected records
        $checkCounts = PaymentDetail::where('validation_status', '!=', 'REJECTED')
            ->whereNotNull('check_key')
            ->selectRaw('check_key, COUNT(*) as cnt')
            ->groupBy('check_key')
            ->pluck('cnt', 'check_key');

        $details->each(function ($d) use ($checkCounts) {
            $d->duplicate_count = (int) ($checkCounts[$d->check_key] ?? 0);
        });

        return response()->json([
            'details' => $details,
            'stats' => [
                'total_count' => $details->count(),
                'pending_lnd_count' => $details->where('validation_status', 'PENDING_LND')->count(),
                'approved_1_count' => $details->where('validation_status', 'APPROVED_1')->count(),
                'in_payment_form_count' => $details->where('validation_status', 'IN_PAYMENT_FORM')->count(),
                'approved_final_count' => $details->where('validation_status', 'APPROVED_FINAL')->count(),
                'rejected_count' => $details->where('validation_status', 'REJECTED')->count(),
                'total_transfer_sum' => (float) $details->where('validation_status', '!=', 'REJECTED')->sum('total_transfer'),
                'ready_for_pf_sum' => (float) $details->where('validation_status', 'APPROVED_1')->sum('total_transfer'),
            ],
        ]);
    }

    /**
     * PUT /api/payment-details/{id}
     * Update rincian pajak (Harga Dasar / DPP, PPN, PPh, Total Transfer), NIK/Acc No, Acc Name, Payment Code.
     */
    public function updateDetail(Request $request, int $id): JsonResponse
    {
        $detail = PaymentDetail::findOrFail($id);

        if (in_array($detail->validation_status, ['APPROVED_FINAL'], true)) {
            return response()->json([
                'message' => 'Baris pembayaran yang sudah Final Approved tidak dapat diubah.',
            ], 422);
        }

        $validated = $request->validate([
            'category' => 'nullable|string|max:120',
            'budget_key' => 'nullable|string|max:80',
            'amount' => 'nullable|numeric|min:0',
            'nik_or_acc_no' => 'nullable|string|max:80',
            'acc_name' => 'nullable|string|max:150',
            'bank_name' => 'nullable|string|max:80',
            'invoice_number' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
            'dpp_amount' => 'nullable|numeric|min:0',
            'ppn_amount' => 'nullable|numeric|min:0',
            'pph_amount' => 'nullable|numeric|min:0',
            'total_transfer' => 'nullable|numeric|min:0',
            'payment_code' => 'nullable|string|max:40',
        ]);

        $dpp = array_key_exists('dpp_amount', $validated) ? (float) $validated['dpp_amount'] : (float) $detail->dpp_amount;
        $ppn = array_key_exists('ppn_amount', $validated) ? (float) $validated['ppn_amount'] : (float) $detail->ppn_amount;
        $pph = array_key_exists('pph_amount', $validated) ? (float) $validated['pph_amount'] : (float) $detail->pph_amount;
        $totalTransfer = array_key_exists('total_transfer', $validated)
            ? (float) $validated['total_transfer']
            : max(0.0, $dpp + $ppn - $pph);

        $nikAcc = array_key_exists('nik_or_acc_no', $validated) ? ($validated['nik_or_acc_no'] ?? '') : ($detail->nik_or_acc_no ?? '');
        $cat = $validated['category'] ?? $detail->category ?? '';

        $detail->update(array_merge($validated, [
            'dpp_amount' => $dpp,
            'ppn_amount' => $ppn,
            'pph_amount' => $pph,
            'total_transfer' => $totalTransfer,
            'check_key' => $this->paymentWorkflow->buildCheckKey((string) $detail->cls_code, (string) $cat, (string) $nikAcc),
        ]));

        if ($detail->paymentForm) {
            $detail->paymentForm->update([
                'total_amount' => (float) $detail->paymentForm->details()->sum('total_transfer'),
            ]);
        }

        return response()->json([
            'message' => "Detail pembayaran #{$detail->detail_number} berhasil diperbarui.",
            'detail' => $detail->fresh(['trainingProgram', 'trainingClass', 'paymentForm', 'validator']),
        ]);
    }

    /**
     * POST /api/payment-details/{id}/validate
     * Approval 1 (L&D): validasi satu per satu item payment detail (APPROVE -> APPROVED_1 | REJECT -> REJECTED).
     */
    public function validateDetail(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));
        if (! $isSuperAdmin && ! ($user?->hasAccess('approvals/payment_l1') || $user?->hasAccess('transaction/checker_approve'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses RBAC untuk melakukan Approval 1 L&D pada Detail Pembayaran.',
            ], 403);
        }

        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT',
            'notes' => 'nullable|string|max:500',
        ]);

        $detail = PaymentDetail::findOrFail($id);
        if (in_array($detail->validation_status, ['IN_PAYMENT_FORM', 'APPROVED_FINAL'], true)) {
            return response()->json([
                'message' => 'Item sudah masuk Payment Form atau disetujui final.',
            ], 422);
        }

        $user = $request->user();
        $isApprove = $validated['decision'] === 'APPROVE';

        $detail->update([
            'validation_status' => $isApprove ? 'APPROVED_1' : 'REJECTED',
            'validated_by' => $user->id,
            'validated_at' => now(),
            'validation_notes' => $validated['notes'] ?? ($isApprove ? 'Tervalidasi L&D (Approval 1).' : 'Ditolak oleh L&D.'),
        ]);

        AuditLog::record($isApprove ? 'LND_APPROVE_1_PAYMENT_DETAIL' : 'LND_REJECT_PAYMENT_DETAIL', $detail, null, [
            'detail_number' => $detail->detail_number,
            'amount' => $detail->amount,
            'total_transfer' => $detail->total_transfer,
        ]);

        return response()->json([
            'message' => $isApprove
                ? "Item #{$detail->detail_number} disetujui (Approval 1 L&D) dan siap dimasukkan ke Payment Form."
                : "Item #{$detail->detail_number} ditolak.",
            'detail' => $detail->fresh(['trainingProgram', 'trainingClass', 'paymentForm', 'validator']),
        ]);
    }

    /**
     * POST /api/payment-details/bulk-validate
     * Approval 1 L&D massal untuk item yang dicentang (tetap mencatat validator & validasi per item).
     */
    public function bulkValidateDetails(Request $request): JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));
        if (! $isSuperAdmin && ! ($user?->hasAccess('approvals/payment_l1') || $user?->hasAccess('transaction/checker_approve'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses RBAC untuk melakukan Approval 1 L&D massal.',
            ], 403);
        }

        $validated = $request->validate([
            'detail_ids' => 'required|array|min:1',
            'detail_ids.*' => 'integer|exists:payment_details,id',
            'decision' => 'required|in:APPROVE,REJECT',
            'notes' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        $isApprove = $validated['decision'] === 'APPROVE';
        $count = 0;

        DB::transaction(function () use ($validated, $user, $isApprove, &$count) {
            $items = PaymentDetail::whereIn('id', $validated['detail_ids'])
                ->whereNotIn('validation_status', ['IN_PAYMENT_FORM', 'APPROVED_FINAL'])
                ->get();

            foreach ($items as $item) {
                $item->update([
                    'validation_status' => $isApprove ? 'APPROVED_1' : 'REJECTED',
                    'validated_by' => $user->id,
                    'validated_at' => now(),
                    'validation_notes' => $validated['notes'] ?? ($isApprove ? 'Tervalidasi L&D (Approval 1).' : 'Ditolak L&D.'),
                ]);
                $count++;
            }
        });

        return response()->json([
            'message' => "{$count} item pembayaran berhasil di-".($isApprove ? 'validasi (Approval 1 L&D)' : 'tolak').'.',
            'processed_count' => $count,
        ]);
    }

    /**
     * POST /api/payment-details/import
     * Import Excel Payment Details (Format CF: No, Payment ID, PIC, Date, CLS ID, Program ID, Category, Amount, NIK/Acc No, Acc Name, Harga Dasar, PPN, PPh, Total Transfer, Payment Code).
     */
    public function importDetails(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mode' => 'required|in:preview,commit',
            'rows' => 'required|array|min:1',
        ]);

        $classes = TrainingClass::with('program')->get();
        $clsByCode = $classes->keyBy(fn ($c) => strtolower(trim((string) $c->class_code)));
        $progs = TrainingProgram::all();
        $progByCode = $progs->keyBy(fn ($p) => strtolower(trim((string) $p->program_code)));
        $karByNik = Karyawan::all()->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));

        $existingCheckKeys = PaymentDetail::where('validation_status', '!=', 'REJECTED')
            ->whereNotNull('check_key')
            ->pluck('check_key')
            ->map(fn ($k) => strtolower($k))
            ->flip()
            ->all();

        $previewRows = [];
        $validCount = 0;
        $duplicateCount = 0;
        $validationErrors = [];
        $seenCheckKeysInBatch = [];

        foreach ($validated['rows'] as $idx => $raw) {
            $rowNo = (int) ($raw['row_no'] ?? ($idx + 2));
            $clsIdent = trim((string) ($raw['cls_code'] ?? ''));
            $progIdent = trim((string) ($raw['program_code'] ?? ''));
            $cat = trim((string) ($raw['category'] ?? 'Miscellaneous'));
            $nikAcc = trim((string) ($raw['nik_or_acc_no'] ?? ''));
            $accName = trim((string) ($raw['acc_name'] ?? ''));
            $rawAmount = (float) ($raw['amount'] ?? 0);
            $rawDpp = isset($raw['dpp_amount']) ? (float) $raw['dpp_amount'] : null;
            $rawPpn = isset($raw['ppn_amount']) ? (float) $raw['ppn_amount'] : 0.0;
            $rawPph = isset($raw['pph_amount']) ? (float) $raw['pph_amount'] : 0.0;
            $rawTransfer = isset($raw['total_transfer']) ? (float) $raw['total_transfer'] : null;

            if ($clsIdent === '' && $progIdent === '' && $rawAmount === 0.0 && ($rawTransfer ?? 0.0) === 0.0) {
                continue;
            }

            if ($rawAmount < 0 || ($rawDpp !== null && $rawDpp < 0) || $rawPpn < 0 || $rawPph < 0 || ($rawTransfer !== null && $rawTransfer < 0)) {
                $validationErrors[] = "Baris {$rowNo}: nominal tidak boleh bernilai negatif.";
            }

            $amount = max(0.0, $rawAmount);
            $dpp = ($rawDpp !== null && $rawDpp > 0) ? $rawDpp : $amount;
            $ppn = max(0.0, $rawPpn);
            $pph = max(0.0, $rawPph);
            $transfer = ($rawTransfer !== null && $rawTransfer > 0)
                ? $rawTransfer
                : max(0.0, $dpp + $ppn - $pph);

            if ($amount <= 0 && $transfer <= 0) {
                $validationErrors[] = "Baris {$rowNo}: nominal (amount / total_transfer) harus lebih besar dari 0.";
            }

            $cls = $clsIdent !== '' ? $clsByCode->get(strtolower($clsIdent)) : null;
            $prog = $cls?->program ?: ($progIdent !== '' ? $progByCode->get(strtolower($progIdent)) : null);
            $kar = $nikAcc !== '' ? $karByNik->get(strtolower($nikAcc)) : null;

            $missingRef = false;
            if ($clsIdent !== '' && ! $cls) {
                $missingRef = true;
                $validationErrors[] = "Baris {$rowNo}: cls_code \"{$clsIdent}\" tidak ditemukan di database.";
            }
            if ($progIdent !== '' && ! $prog) {
                $missingRef = true;
                $validationErrors[] = "Baris {$rowNo}: program_code \"{$progIdent}\" tidak ditemukan di database.";
            }

            if ($kar && $accName === '') {
                $accName = $kar->account_name ?: $kar->nama;
            }
            if ($kar && ! empty($kar->account_number)) {
                $nikAcc = $kar->account_number;
            }

            $checkKey = trim((string) ($raw['check_key'] ?? '')) ?: $this->paymentWorkflow->buildCheckKey($clsIdent ?: ($progIdent ?: '-'), $cat, $nikAcc);
            $normalizedCheckKey = strtolower($checkKey);
            $isDuplicate = $checkKey !== '' && (isset($existingCheckKeys[$normalizedCheckKey]) || isset($seenCheckKeysInBatch[$normalizedCheckKey]));
            if ($isDuplicate) {
                $duplicateCount++;
                if ($validated['mode'] === 'commit') {
                    $validationErrors[] = "Baris {$rowNo}: duplikat check_key \"{$checkKey}\".";
                }
            }
            if ($checkKey !== '') {
                $seenCheckKeysInBatch[$normalizedCheckKey] = true;
            }

            $budgetKey = $this->paymentWorkflow->guessBudgetKeyFromText($cat);
            if (! $missingRef && ($amount > 0 || $transfer > 0) && ! $isDuplicate) {
                $validCount++;
            }

            $previewRows[] = [
                'row_no' => $rowNo,
                'detail_number' => trim((string) ($raw['detail_number'] ?? '')),
                'payment_id_code' => trim((string) ($raw['payment_id_code'] ?? '')),
                'pic_name' => trim((string) ($raw['pic_name'] ?? '')) ?: $request->user()->name,
                'transaction_date' => ! empty($raw['transaction_date']) ? substr((string) $raw['transaction_date'], 0, 10) : now()->toDateString(),
                'training_program_id' => $prog?->id,
                'training_class_id' => $cls?->id,
                'cls_code' => $clsIdent ?: ($cls?->class_code ?? '-'),
                'program_code' => $progIdent ?: ($prog?->program_code ?? '-'),
                'program_name' => trim((string) ($raw['program_name'] ?? '')) ?: ($prog?->title ?? 'Training Program'),
                'budget_key' => $budgetKey,
                'category' => $cat,
                'amount' => $amount > 0 ? $amount : $transfer,
                'nik_or_acc_no' => $nikAcc ?: 'xxxx',
                'acc_name' => $accName ?: 'Penerima',
                'remarks' => trim((string) ($raw['remarks'] ?? '')),
                'dpp_amount' => $dpp,
                'ppn_amount' => $ppn,
                'pph_amount' => $pph,
                'total_transfer' => $transfer,
                'payment_code' => trim((string) ($raw['payment_code'] ?? '')),
                'check_key' => $checkKey,
                'is_duplicate_warning' => $isDuplicate,
                'is_missing_reference' => $missingRef,
            ];
        }

        if ($validated['mode'] !== 'commit') {
            return response()->json([
                'mode' => 'preview',
                'summary' => [
                    'total_rows' => count($previewRows),
                    'valid_rows' => $validCount,
                    'duplicate_warnings' => $duplicateCount,
                    'validation_errors' => $validationErrors,
                    'total_transfer' => collect($previewRows)->sum('total_transfer'),
                ],
                'rows_preview' => $previewRows,
            ]);
        }

        if (! empty($validationErrors)) {
            return response()->json([
                'message' => 'Import Payment Details ditolak karena terdapat baris tidak valid.',
                'errors' => $validationErrors,
            ], 422);
        }

        $nextSeq = $this->paymentWorkflow->getNextDetailSequence();
        $created = 0;

        DB::transaction(function () use ($previewRows, $request, &$nextSeq, &$created) {
            foreach ($previewRows as $r) {
                $detailNum = $r['detail_number'] !== '' ? $r['detail_number'] : str_pad((string) ($nextSeq++), 5, '0', STR_PAD_LEFT);
                PaymentDetail::create([
                    'detail_number' => $detailNum,
                    'training_program_id' => $r['training_program_id'],
                    'training_class_id' => $r['training_class_id'],
                    'pic_user_id' => $request->user()->id,
                    'pic_name' => $r['pic_name'],
                    'transaction_date' => $r['transaction_date'],
                    'cls_code' => $r['cls_code'],
                    'program_code' => $r['program_code'],
                    'program_name' => $r['program_name'],
                    'budget_key' => $r['budget_key'],
                    'category' => $r['category'],
                    'payee_type' => 'PARTICIPANT',
                    'amount' => $r['amount'],
                    'nik_or_acc_no' => $r['nik_or_acc_no'],
                    'acc_name' => $r['acc_name'],
                    'remarks' => $r['remarks'],
                    'dpp_amount' => $r['dpp_amount'],
                    'ppn_amount' => $r['ppn_amount'],
                    'pph_amount' => $r['pph_amount'],
                    'total_transfer' => $r['total_transfer'],
                    'payment_code' => $r['payment_code'] ?: null,
                    'check_key' => $r['check_key'],
                    'validation_status' => 'PENDING_LND',
                ]);
                $created++;
            }
        });

        return response()->json([
            'mode' => 'commit',
            'message' => "{$created} baris Payment Detail berhasil di-import dan siap divalidasi oleh L&D (Approval 1).",
            'imported_count' => $created,
        ]);
    }

    /**
     * GET /api/payment-forms
     */
    public function indexForms(Request $request): JsonResponse
    {
        $query = PaymentForm::with(['maker:id,name', 'checker:id,name', 'approver:id,name'])
            ->withCount('details')
            ->orderByDesc('id');

        if ($request->filled('status') && $request->status !== 'ALL') {
            $query->where('status', $request->status);
        }

        $forms = $query->get();

        return response()->json([
            'forms' => $forms,
            'stats' => [
                'total_count' => $forms->count(),
                'submitted_count' => $forms->where('status', 'SUBMITTED')->count(),
                'approved_final_count' => $forms->whereIn('status', ['APPROVED_FINAL', 'DISBURSED'])->count(),
                'total_amount' => (float) $forms->whereNotIn('status', ['REJECTED'])->sum('total_amount'),
                'approved_amount' => (float) $forms->whereIn('status', ['APPROVED_FINAL', 'DISBURSED'])->sum('total_amount'),
            ],
        ]);
    }

    /**
     * POST /api/payment-forms
     * Membuat Payment Form (PF26xxx) dari kumpulan Payment Details yang sudah divalidasi (APPROVED_1).
     */
    public function storeForm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payment_detail_ids' => 'required|array|min:1',
            'payment_detail_ids.*' => 'integer|exists:payment_details,id',
            'form_date' => 'nullable|date',
            'title' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'submit_for_final' => 'nullable|boolean',
        ]);

        $user = $request->user();
        $readyDetails = PaymentDetail::whereIn('id', $validated['payment_detail_ids'])
            ->where('validation_status', 'APPROVED_1')
            ->whereNull('payment_form_id')
            ->get();

        if ($readyDetails->isEmpty()) {
            return response()->json([
                'message' => 'Tidak ada item berstatus Validated L&D (Approval 1) yang dipilih untuk dimasukkan ke Payment Form.',
            ], 422);
        }

        $submitForFinal = $request->boolean('submit_for_final', true);

        $form = DB::transaction(function () use ($readyDetails, $validated, $user, $submitForFinal) {
            $formNumber = $this->paymentWorkflow->generateNextFormNumber();
            $totalAmount = (float) $readyDetails->sum(fn ($d) => $d->total_transfer > 0 ? $d->total_transfer : $d->amount);

            $created = PaymentForm::create([
                'form_number' => $formNumber,
                'form_date' => $validated['form_date'] ?? now()->toDateString(),
                'title' => $validated['title'] ?? "Payment Form {$formNumber} — Learning & Development Division",
                'maker_id' => $user->id,
                'maker_name' => $user->name,
                'maker_title' => $user->role_name ?? 'Training Operations Team Member',
                'checker_id' => $submitForFinal ? $user->id : null,
                'checker_name' => $submitForFinal ? $user->name : null,
                'checker_title' => $submitForFinal ? 'Training Operations Department Head' : null,
                'total_amount' => $totalAmount,
                'status' => $submitForFinal ? 'SUBMITTED' : 'DRAFT',
                'notes' => $validated['notes'] ?? null,
                'submitted_at' => $submitForFinal ? now() : null,
                'checked_at' => $submitForFinal ? now() : null,
            ]);

            foreach ($readyDetails as $detail) {
                $detail->update([
                    'payment_form_id' => $created->id,
                    'payment_id_code' => $created->form_number,
                    'validation_status' => 'IN_PAYMENT_FORM',
                ]);
            }

            AuditLog::record('CREATE_PAYMENT_FORM', $created, null, [
                'form_number' => $created->form_number,
                'items_count' => $readyDetails->count(),
                'total_amount' => $totalAmount,
            ]);

            return $created;
        });

        return response()->json(array_merge([
            'message' => "Payment Form {$form->form_number} berhasil dibuat dengan {$readyDetails->count()} rincian tervalidasi.",
        ], $this->paymentWorkflow->buildPaymentFormPayload($form)), 201);
    }

    /**
     * GET /api/payment-forms/{id}
     */
    public function showForm(int $id): JsonResponse
    {
        $form = PaymentForm::findOrFail($id);

        return response()->json($this->paymentWorkflow->buildPaymentFormPayload($form));
    }

    /**
     * POST /api/payment-forms/{id}/final-approve
     * Approval Final Kadiv L&D (atau Reject / Revise / Mark Disbursed).
     */
    public function finalApproveForm(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isSuperAdmin = $user && ($user->role_name === 'Super Admin' || ($user->level && $user->level->is_admin));
        if (! $isSuperAdmin && ! ($user?->hasAccess('approvals/payment_final') || $user?->hasAccess('transaction/checker_approve'))) {
            return response()->json([
                'message' => 'Anda tidak memiliki hak akses RBAC untuk melakukan Approval Final Kadiv / Pencairan.',
            ], 403);
        }

        $validated = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT,REVISED,DISBURSE',
            'notes' => 'nullable|string|max:500',
            'remuneration_staff_name' => 'nullable|string|max:150',
            'remuneration_unit_head_name' => 'nullable|string|max:150',
            'remuneration_dept_head_name' => 'nullable|string|max:150',
        ]);

        $form = PaymentForm::with('details')->findOrFail($id);
        $user = $request->user();
        $decision = $validated['decision'];

        DB::transaction(function () use ($form, $user, $decision, $validated) {
            if ($decision === 'APPROVE') {
                $form->update([
                    'status' => 'APPROVED_FINAL',
                    'approver_id' => $user->id,
                    'approver_name' => $user->name,
                    'approver_title' => 'Learning & Development Division Head',
                    'approved_at' => now(),
                    'notes' => $validated['notes'] ?? $form->notes,
                    'remuneration_staff_name' => $validated['remuneration_staff_name'] ?? $form->remuneration_staff_name,
                    'remuneration_unit_head_name' => $validated['remuneration_unit_head_name'] ?? $form->remuneration_unit_head_name,
                    'remuneration_dept_head_name' => $validated['remuneration_dept_head_name'] ?? $form->remuneration_dept_head_name,
                ]);

                PaymentDetail::where('payment_form_id', $form->id)
                    ->update(['validation_status' => 'APPROVED_FINAL']);

                // Update source FinancialTransactions & recalculate Program Realizations
                $trxIds = $form->details->pluck('financial_transaction_id')->filter()->unique()->all();
                foreach ($trxIds as $trxId) {
                    $trx = FinancialTransaction::find($trxId);
                    if ($trx && ! in_array($trx->status, ['APPROVED', 'DISBURSED', 'REJECTED'], true)) {
                        $stillPending = PaymentDetail::where('financial_transaction_id', $trx->id)
                            ->whereIn('validation_status', ['PENDING_LND', 'APPROVED_1', 'IN_PAYMENT_FORM'])
                            ->exists();
                        if (! $stillPending) {
                            $trx->update([
                                'status' => 'APPROVED',
                                'approval_status_badge' => "Disetujui Final ({$form->form_number})",
                                'checker_id' => $user->id,
                                'approved_at' => now(),
                            ]);
                        }
                    }
                }

                $programIds = $form->details->pluck('training_program_id')->filter()->unique()->all();
                foreach ($programIds as $pid) {
                    if ($prog = TrainingProgram::find($pid)) {
                        $this->budgetSync->recalculateProgramRealization($prog);
                    }
                }
            } elseif ($decision === 'DISBURSE') {
                $form->update([
                    'status' => 'DISBURSED',
                    'disbursed_at' => now(),
                    'notes' => $validated['notes'] ?? $form->notes,
                ]);
                $trxIds = $form->details->pluck('financial_transaction_id')->filter()->unique()->all();
                FinancialTransaction::whereIn('id', $trxIds)->update([
                    'status' => 'DISBURSED',
                    'disbursed_at' => now(),
                ]);
            } elseif ($decision === 'REJECT' || $decision === 'REVISED') {
                $form->update([
                    'status' => $decision === 'REJECT' ? 'REJECTED' : 'REVISED',
                    'notes' => $validated['notes'] ?? $form->notes,
                ]);

                // Return items back to APPROVED_1 (or REJECTED) cleanly if form is rejected/revised
                PaymentDetail::where('payment_form_id', $form->id)->update([
                    'payment_form_id' => null,
                    'payment_id_code' => null,
                    'validation_status' => $decision === 'REJECT' ? 'REJECTED' : 'APPROVED_1',
                ]);
            }

            AuditLog::record('FINAL_ACTION_PAYMENT_FORM', $form, null, [
                'form_number' => $form->form_number,
                'decision' => $decision,
                'total_amount' => $form->total_amount,
            ]);
        });

        $fresh = PaymentForm::findOrFail($form->id);

        return response()->json(array_merge([
            'message' => match ($decision) {
                'APPROVE' => "Payment Form {$form->form_number} disetujui FINAL oleh Kadiv!",
                'DISBURSE' => "Payment Form {$form->form_number} ditandai Cair (Disbursed).",
                'REVISED' => "Payment Form {$form->form_number} dikembalikan ke Payment Details untuk revisi.",
                default => "Payment Form {$form->form_number} ditolak.",
            },
        ], $this->paymentWorkflow->buildPaymentFormPayload($fresh)));
    }
}
