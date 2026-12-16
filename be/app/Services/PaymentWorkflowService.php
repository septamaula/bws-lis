<?php

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\PaymentDetail;
use App\Models\PaymentForm;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Collection;

class PaymentWorkflowService
{
    public const COMPONENT_COLUMNS = [
        'budget_fee_facilitator' => 'Fee Facilitator',
        'budget_business_trip' => 'Business Trip Allowance',
        'budget_transportation' => 'Transportation',
        'budget_meals' => 'Meals',
        'budget_internet' => 'Internet',
        'budget_hotel' => 'Hotel Room',
        'budget_meeting_package' => 'Meeting Package',
        'budget_reward' => 'Reward',
        'budget_material' => 'Material',
        'budget_miscellaneous' => 'Misc',
    ];

    public function __construct(
        private readonly ProgramBudgetSyncService $budgetSync,
    ) {}

    /**
     * Build Overall Program/Class Budget vs Realization table + Payment History + Duplicate Check Keys
     * matching Excel `Form` right-hand view.
     *
     * @return array<string, mixed>
     */
    public function buildOverallClassProgramSummary(TrainingProgram $program, ?int $classId = null, ?int $excludeTransactionId = null): array
    {
        $claimSummary = $this->budgetSync->getClaimableSummary($program, $excludeTransactionId);
        $empPayload = $this->budgetSync->getEmployeeBudgetPayload($program);
        $perKeySummary = $empPayload['summary']['per_key'] ?? [];
        $schema = $empPayload['schema'] ?? [];

        // If a specific class is picked, check class-level employee allocations if any exist
        $classEmpByKey = [];
        if ($classId) {
            foreach ($empPayload['classes'] ?? [] as $cls) {
                if ((int) $cls['id'] === $classId) {
                    foreach ($cls['enrollments'] ?? [] as $enr) {
                        foreach ($enr['budgets'] ?? [] as $k => $v) {
                            $classEmpByKey[$k] = ($classEmpByKey[$k] ?? 0.0) + (float) $v;
                        }
                    }
                }
            }
            foreach ($empPayload['internal_facilitators'] ?? [] as $fac) {
                if ((int) ($fac['training_class_id'] ?? 0) === $classId) {
                    foreach ($fac['budgets'] ?? [] as $k => $v) {
                        $classEmpByKey[$k] = ($classEmpByKey[$k] ?? 0.0) + (float) $v;
                    }
                }
            }
        }

        // Compute total claimed per budget_key across active transactions (BULKY + EMPLOYEE)
        $bulkyClaimedByKey = collect($claimSummary['bulky_claims'] ?? [])->keyBy('key');
        $empClaimedByKey = [];
        foreach ($claimSummary['employee_classes'] ?? [] as $cls) {
            foreach ($cls['enrollments'] ?? [] as $enr) {
                foreach ($enr['items'] ?? [] as $item) {
                    $k = $item['key'];
                    $empClaimedByKey[$k] = ($empClaimedByKey[$k] ?? 0.0) + (float) ($item['total_claimed'] ?? 0);
                }
            }
        }

        $overallRows = [];
        $totalBudget = 0.0;
        $totalRealization = 0.0;

        foreach ($schema as $col) {
            $k = $col['key'];
            $progBudget = (float) ($perKeySummary[$k]['total'] ?? 0);
            $realized = (float) ($bulkyClaimedByKey->get($k)['total_claimed'] ?? 0) + (float) ($empClaimedByKey[$k] ?? 0);

            if ($progBudget <= 0 && $realized <= 0) {
                continue;
            }

            $sisa = $progBudget - $realized;
            $totalBudget += $progBudget;
            $totalRealization += $realized;

            $overallRows[] = [
                'key' => $k,
                'label_en' => $col['label_en'],
                'label_id' => $col['label_id'],
                'bulky_budget' => (float) ($perKeySummary[$k]['bulky'] ?? 0),
                'employee_budget' => (float) ($perKeySummary[$k]['employee'] ?? 0),
                'class_employee_budget' => (float) ($classEmpByKey[$k] ?? 0),
                'budget' => $progBudget,
                'realization' => $realized,
                'sisa_budget' => $sisa,
                'status' => $sisa < 0 ? 'Over Budget' : 'On Budget',
            ];
        }

        // Fetch existing PaymentDetail history + duplicate check_keys for this Program / Class
        $detailQuery = PaymentDetail::where('training_program_id', $program->id)
            ->where('validation_status', '!=', 'REJECTED');
        if ($classId) {
            $detailQuery->where('training_class_id', $classId);
        }
        $details = $detailQuery->orderByDesc('id')->limit(50)->get();

        $checkKeyMap = [];
        foreach ($details as $d) {
            if (! empty($d->check_key)) {
                $ck = strtolower($d->check_key);
                $checkKeyMap[$ck] = [
                    'detail_number' => $d->detail_number,
                    'payment_id_code' => $d->payment_id_code,
                    'category' => $d->category,
                    'acc_name' => $d->acc_name,
                    'nik_or_acc_no' => $d->nik_or_acc_no,
                    'amount' => (float) $d->amount,
                    'date' => $d->transaction_date?->toDateString(),
                    'status' => $d->validation_status,
                ];
            }
        }

        $paymentHistory = $details->take(15)->map(fn ($d) => [
            'id' => $d->id,
            'detail_number' => $d->detail_number,
            'payment_id_code' => $d->payment_id_code,
            'cls_code' => $d->cls_code,
            'category' => $d->category,
            'acc_name' => $d->acc_name,
            'nik_or_acc_no' => $d->nik_or_acc_no,
            'amount' => (float) $d->amount,
            'total_transfer' => (float) $d->total_transfer,
            'transaction_date' => $d->transaction_date?->toDateString(),
            'validation_status' => $d->validation_status,
        ])->values()->all();

        return [
            'overall_rows' => $overallRows,
            'overall_totals' => [
                'budget' => $totalBudget,
                'realization' => $totalRealization,
                'sisa_budget' => $totalBudget - $totalRealization,
                'status' => ($totalBudget - $totalRealization) < 0 ? 'Over Budget' : 'On Budget',
            ],
            'payment_history' => $paymentHistory,
            'existing_check_keys' => $checkKeyMap,
        ];
    }

    /**
     * Explode submitted FinancialTransaction (web PIC Create Payment OR PWA learner reimbursement)
     * into individual granular rows in `payment_details` awaiting L&D Approval 1.
     */
    public function syncTransactionToPaymentDetails(FinancialTransaction $trx): void
    {
        if (in_array($trx->status, ['DRAFT', 'REJECTED'], true)) {
            return;
        }

        // Preserve any lines already validated or inside Payment Forms; only refresh PENDING_LND lines if edited
        $hasProcessedLines = PaymentDetail::where('financial_transaction_id', $trx->id)
            ->whereIn('validation_status', ['APPROVED_1', 'IN_PAYMENT_FORM', 'APPROVED_FINAL'])
            ->exists();
        if ($hasProcessedLines) {
            return;
        }

        PaymentDetail::where('financial_transaction_id', $trx->id)
            ->where('validation_status', 'PENDING_LND')
            ->delete();

        $trx->loadMissing(['trainingProgram', 'trainingClass.program', 'enrollment', 'maker']);

        $program = $trx->trainingProgram ?: $trx->trainingClass?->program;
        $cls = $trx->trainingClass;
        $maker = $trx->maker;
        $karMaker = $maker && ! empty($maker->nik)
            ? Karyawan::where('nik', $maker->nik)->first()
            : null;

        $lines = is_array($trx->claim_lines) && count($trx->claim_lines) > 0
            ? $trx->claim_lines
            : (is_array($trx->items) && count($trx->items) > 0
                ? collect($trx->items)->map(fn ($it) => [
                    'budget_key' => $this->guessBudgetKeyFromText((string) ($it['remarks'] ?? $trx->category ?? '')),
                    'label' => $it['remarks'] ?? ($trx->category ?? 'Reimbursement'),
                    'claim_amount' => (float) ($it['amount'] ?? 0),
                    'notes' => $it['remarks'] ?? $trx->description,
                    'payee_type' => 'PARTICIPANT',
                    'nik_or_acc_no' => $karMaker?->account_number ?: ($maker?->nik ?? 'xxxx'),
                    'acc_name' => $karMaker?->account_name ?: ($maker?->name ?? 'Peserta'),
                    'bank_name' => $karMaker?->bank_name,
                    'receipt_file_path' => ! empty($it['file_url']) ? ltrim(str_replace('/storage/', '', (string) $it['file_url']), '/') : $trx->receipt_file_path,
                    'receipt_file_name' => $it['file_name'] ?? $trx->receipt_file_name,
                ])->all()
                : [[
                    'budget_key' => $trx->budget_key ?: $this->guessBudgetKeyFromText((string) $trx->category),
                    'label' => $trx->category ?: 'Payment',
                    'claim_amount' => (float) $trx->amount,
                    'notes' => $trx->description,
                    'payee_type' => $trx->claim_scope === 'EMPLOYEE' ? 'PARTICIPANT' : 'VENDOR',
                    'class_enrollment_id' => $trx->class_enrollment_id,
                    'receipt_file_path' => $trx->receipt_file_path,
                    'receipt_file_name' => $trx->receipt_file_name,
                ]]);

        $defaultStatus = $trx->status === 'APPROVED' ? 'APPROVED_FINAL' : 'PENDING_LND';
        $nextSeq = $this->getNextDetailSequence();

        foreach ($lines as $lineIdx => $line) {
            $budgetKey = $line['budget_key'] ?? $trx->budget_key ?? 'budget_miscellaneous';
            $categoryLabel = $this->resolveCategoryLabel($budgetKey, $line['label'] ?? $trx->category);
            $lineClsId = ! empty($line['training_class_id']) ? (int) $line['training_class_id'] : $cls?->id;
            $lineCls = $lineClsId && (! $cls || $cls->id !== $lineClsId)
                ? TrainingClass::find($lineClsId)
                : $cls;

            $clsCode = $line['class_code'] ?? $lineCls?->class_code ?? ($program?->program_code ?? '-');
            $progCode = $program?->program_code ?? '-';
            $progName = $program?->title ?? ($lineCls?->batch_name ?? 'Training Program');

            $splitParticipants = is_array($line['split_participants'] ?? null) ? $line['split_participants'] : [];

            if (count($splitParticipants) > 0) {
                foreach ($splitParticipants as $sp) {
                    $spAmt = (float) ($sp['amount'] ?? 0);
                    if ($spAmt <= 0) {
                        continue;
                    }
                    $enrollId = ! empty($sp['class_enrollment_id']) ? (int) $sp['class_enrollment_id'] : null;
                    $enroll = $enrollId ? ClassEnrollment::find($enrollId) : null;
                    $kar = ! empty($sp['nik'])
                        ? Karyawan::where('nik', $sp['nik'])->first()
                        : ($enroll && ! empty($enroll->nik) ? Karyawan::where('nik', $enroll->nik)->first() : null);

                    $nikAcc = trim((string) ($sp['nik_or_acc_no'] ?? $kar?->account_number ?? $sp['nik'] ?? $enroll?->nik ?? 'xxxx'));
                    $accName = trim((string) ($sp['acc_name'] ?? $kar?->account_name ?? $kar?->nama ?? $sp['participant_name'] ?? $enroll?->participant_name ?? 'Peserta'));
                    $dpp = isset($sp['dpp_amount']) ? (float) $sp['dpp_amount'] : $spAmt;
                    $ppn = (float) ($sp['ppn_amount'] ?? 0);
                    $pph = (float) ($sp['pph_amount'] ?? 0);
                    $transfer = isset($sp['total_transfer']) && (float) $sp['total_transfer'] > 0
                        ? (float) $sp['total_transfer']
                        : max(0.0, $dpp + $ppn - $pph);

                    $detailNum = str_pad((string) ($nextSeq++), 5, '0', STR_PAD_LEFT);

                    PaymentDetail::create([
                        'detail_number' => $detailNum,
                        'financial_transaction_id' => $trx->id,
                        'source_line_index' => $lineIdx,
                        'training_program_id' => $program?->id,
                        'training_class_id' => $lineCls?->id,
                        'class_enrollment_id' => $enrollId,
                        'pic_user_id' => $maker?->id,
                        'pic_name' => $maker?->name ?? 'PIC L&D',
                        'transaction_date' => ($trx->submitted_at ?? $trx->created_at ?? now())->toDateString(),
                        'cls_code' => $clsCode,
                        'program_code' => $progCode,
                        'program_name' => $progName,
                        'budget_key' => $budgetKey,
                        'category' => $categoryLabel,
                        'payee_type' => 'PARTICIPANT',
                        'amount' => $spAmt,
                        'nik_or_acc_no' => $nikAcc,
                        'acc_name' => $accName,
                        'bank_name' => $sp['bank_name'] ?? $kar?->bank_name,
                        'invoice_number' => $line['invoice_number'] ?? null,
                        'remarks' => $sp['remarks'] ?? $line['notes'] ?? $trx->description,
                        'dpp_amount' => $dpp,
                        'ppn_amount' => $ppn,
                        'pph_amount' => $pph,
                        'total_transfer' => $transfer,
                        'payment_code' => $line['payment_code'] ?? null,
                        'check_key' => $this->buildCheckKey($clsCode, $categoryLabel, $nikAcc),
                        'receipt_file_path' => $line['receipt_file_path'] ?? $trx->receipt_file_path,
                        'receipt_file_name' => $line['receipt_file_name'] ?? $trx->receipt_file_name,
                        'validation_status' => $defaultStatus,
                    ]);
                }
                continue;
            }

            $amt = (float) ($line['claim_amount'] ?? $line['amount'] ?? $trx->amount);
            if ($amt <= 0) {
                continue;
            }

            $enrollId = ! empty($line['class_enrollment_id']) ? (int) $line['class_enrollment_id'] : $trx->class_enrollment_id;
            $enroll = $enrollId ? ClassEnrollment::find($enrollId) : null;
            $kar = $enroll && ! empty($enroll->nik) ? Karyawan::where('nik', $enroll->nik)->first() : null;

            $nikAcc = trim((string) ($line['nik_or_acc_no'] ?? $kar?->account_number ?? $line['nik'] ?? $enroll?->nik ?? $karMaker?->account_number ?? 'xxxx'));
            $accName = trim((string) ($line['acc_name'] ?? $kar?->account_name ?? $line['participant_name'] ?? $enroll?->participant_name ?? ($trx->claim_scope === 'EMPLOYEE' ? $maker?->name : 'Vendor / Partner')));
            $dpp = isset($line['dpp_amount']) && (float) $line['dpp_amount'] > 0 ? (float) $line['dpp_amount'] : $amt;
            $ppn = (float) ($line['ppn_amount'] ?? 0);
            $pph = (float) ($line['pph_amount'] ?? 0);
            $transfer = isset($line['total_transfer']) && (float) $line['total_transfer'] > 0
                ? (float) $line['total_transfer']
                : max(0.0, $dpp + $ppn - $pph);

            $detailNum = str_pad((string) ($nextSeq++), 5, '0', STR_PAD_LEFT);

            PaymentDetail::create([
                'detail_number' => $detailNum,
                'financial_transaction_id' => $trx->id,
                'source_line_index' => $lineIdx,
                'training_program_id' => $program?->id,
                'training_class_id' => $lineCls?->id,
                'class_enrollment_id' => $enrollId,
                'pic_user_id' => $maker?->id,
                'pic_name' => $maker?->name ?? 'PIC L&D',
                'transaction_date' => ($trx->submitted_at ?? $trx->created_at ?? now())->toDateString(),
                'cls_code' => $clsCode,
                'program_code' => $progCode,
                'program_name' => $progName,
                'budget_key' => $budgetKey,
                'category' => $categoryLabel,
                'payee_type' => $line['payee_type'] ?? ($trx->claim_scope === 'EMPLOYEE' ? 'PARTICIPANT' : 'VENDOR'),
                'amount' => $amt,
                'nik_or_acc_no' => $nikAcc,
                'acc_name' => $accName,
                'bank_name' => $line['bank_name'] ?? $kar?->bank_name,
                'invoice_number' => $line['invoice_number'] ?? null,
                'remarks' => $line['notes'] ?? $trx->description,
                'dpp_amount' => $dpp,
                'ppn_amount' => $ppn,
                'pph_amount' => $pph,
                'total_transfer' => $transfer,
                'payment_code' => $line['payment_code'] ?? null,
                'check_key' => $this->buildCheckKey($clsCode, $categoryLabel, $nikAcc),
                'receipt_file_path' => $line['receipt_file_path'] ?? $trx->receipt_file_path,
                'receipt_file_name' => $line['receipt_file_name'] ?? $trx->receipt_file_name,
                'validation_status' => $defaultStatus,
            ]);
        }
    }

    /**
     * Build Summary + Detail matrix for Payment Form (`PF` tab in Lampiran 4 & 5).
     *
     * @return array<string, mixed>
     */
    public function buildPaymentFormPayload(PaymentForm $form): array
    {
        $form->loadMissing(['maker', 'checker', 'approver', 'details.trainingProgram', 'details.trainingClass', 'details.validator']);
        $details = $form->details;

        $componentKeys = array_keys(self::COMPONENT_COLUMNS);
        $summaryMap = [];
        $columnTotals = array_fill_keys($componentKeys, 0.0);
        $grandTotal = 0.0;

        foreach ($details as $d) {
            $progKey = $d->program_code ?: ($d->trainingProgram?->program_code ?: 'GENERAL');
            $progName = $d->program_name ?: ($d->trainingProgram?->title ?: 'General Training');
            if (! isset($summaryMap[$progKey])) {
                $row = [
                    'program_code' => $progKey,
                    'program_name' => $progName,
                    'training_program_id' => $d->training_program_id,
                    'amount' => 0.0,
                    'items_count' => 0,
                ];
                foreach ($componentKeys as $ck) {
                    $row[$ck] = 0.0;
                }
                $summaryMap[$progKey] = $row;
            }

            $compKey = in_array($d->budget_key, $componentKeys, true)
                ? $d->budget_key
                : $this->guessBudgetKeyFromText((string) $d->category);
            if (! isset($summaryMap[$progKey][$compKey])) {
                $compKey = 'budget_miscellaneous';
            }

            $amt = (float) ($d->total_transfer > 0 ? $d->total_transfer : $d->amount);
            $summaryMap[$progKey][$compKey] += $amt;
            $summaryMap[$progKey]['amount'] += $amt;
            $summaryMap[$progKey]['items_count']++;

            $columnTotals[$compKey] += $amt;
            $grandTotal += $amt;
        }

        $summaryRows = [];
        $seq = 1;
        foreach ($summaryMap as $row) {
            $row['no'] = str_pad((string) ($seq++), 3, '0', STR_PAD_LEFT);
            $summaryRows[] = $row;
        }

        return [
            'form' => $form,
            'component_columns' => self::COMPONENT_COLUMNS,
            'summary_rows' => $summaryRows,
            'column_totals' => $columnTotals,
            'grand_total' => $grandTotal,
            'details' => $details,
        ];
    }

    public function generateNextFormNumber(): string
    {
        $prefix = 'PF'.date('y');
        $last = PaymentForm::where('form_number', 'like', $prefix.'%')
            ->orderByDesc('form_number')
            ->value('form_number');

        $nextNum = 1;
        if ($last && preg_match('/^'.preg_quote($prefix, '/').'(\d+)$/', $last, $m)) {
            $nextNum = ((int) $m[1]) + 1;
        }

        $candidate = $prefix.str_pad((string) $nextNum, 3, '0', STR_PAD_LEFT);
        while (PaymentForm::where('form_number', $candidate)->exists()) {
            $nextNum++;
            $candidate = $prefix.str_pad((string) $nextNum, 3, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public function getNextDetailSequence(): int
    {
        $last = PaymentDetail::orderByDesc('id')->value('detail_number');
        if ($last && preg_match('/(\d+)$/', (string) $last, $m)) {
            return ((int) $m[1]) + 1;
        }

        return PaymentDetail::count() + 1;
    }

    public function buildCheckKey(string $clsCode, string $category, string $nikOrAcc): string
    {
        return preg_replace('/\s+/', '', trim($clsCode).trim($category).trim($nikOrAcc));
    }

    public function guessBudgetKeyFromText(string $text): string
    {
        $t = strtolower(trim($text));
        if (str_contains($t, 'facilitator') || str_contains($t, 'honorarium') || str_contains($t, 'fee')) {
            return 'budget_fee_facilitator';
        }
        if (str_contains($t, 'business trip') || str_contains($t, 'dinas') || str_contains($t, 'uang harian')) {
            return 'budget_business_trip';
        }
        if (str_contains($t, 'transport')) {
            return 'budget_transportation';
        }
        if (str_contains($t, 'meal') || str_contains($t, 'konsumsi') || str_contains($t, 'hidangan')) {
            return 'budget_meals';
        }
        if (str_contains($t, 'internet') || str_contains($t, 'wifi') || str_contains($t, 'kuota')) {
            return 'budget_internet';
        }
        if (str_contains($t, 'hotel') || str_contains($t, 'penginapan') || str_contains($t, 'room') || str_contains($t, 'akomodasi')) {
            return 'budget_hotel';
        }
        if (str_contains($t, 'meeting')) {
            return 'budget_meeting_package';
        }
        if (str_contains($t, 'reward') || str_contains($t, 'apresiasi')) {
            return 'budget_reward';
        }
        if (str_contains($t, 'material') || str_contains($t, 'modul')) {
            return 'budget_material';
        }

        return 'budget_miscellaneous';
    }

    public function resolveCategoryLabel(string $budgetKey, ?string $fallback = null): string
    {
        return self::COMPONENT_COLUMNS[$budgetKey] ?? ($fallback ?: $budgetKey);
    }
}
