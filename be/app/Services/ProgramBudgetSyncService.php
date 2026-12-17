<?php

namespace App\Services;

use App\Models\ClassAttendance;
use App\Models\ClassEnrollment;
use App\Models\FinancialTransaction;
use App\Models\Karyawan;
use App\Models\ProgramBudgetItem;
use App\Models\ProgramEmployeeBudget;
use App\Models\TrainingProgram;

class ProgramBudgetSyncService
{
    public const STANDARD_COMPONENTS = [
        ['key' => 'budget_fee_facilitator', 'label_en' => 'Facilitator Fee', 'label_id' => 'Honorarium Fasilitator'],
        ['key' => 'budget_meals', 'label_en' => 'Meals', 'label_id' => 'Konsumsi & Hidangan'],
        ['key' => 'budget_hotel', 'label_en' => 'Hotel / Accommodation', 'label_id' => 'Penginapan / Hotel'],
        ['key' => 'budget_meeting_package', 'label_en' => 'Meeting Package', 'label_id' => 'Paket Ruang Pertemuan'],
        ['key' => 'budget_transportation', 'label_en' => 'Transportation', 'label_id' => 'Transportasi'],
        ['key' => 'budget_business_trip', 'label_en' => 'Business Trip Allowance', 'label_id' => 'Uang Harian Dinas'],
        ['key' => 'budget_reward', 'label_en' => 'Reward', 'label_id' => 'Apresiasi Peserta'],
        ['key' => 'budget_material', 'label_en' => 'Material', 'label_id' => 'Modul & Materi'],
        ['key' => 'budget_internet', 'label_en' => 'Internet', 'label_id' => 'Koneksi Internet'],
        ['key' => 'budget_miscellaneous', 'label_en' => 'Miscellaneous', 'label_id' => 'Biaya Lain-Lain'],
    ];

    /**
     * Build dynamic list of budget types matching Tab 1 (10 standard + current Additional Costs).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBudgetSchema(TrainingProgram $program): array
    {
        $schema = [];
        foreach (self::STANDARD_COMPONENTS as $comp) {
            $schema[] = [
                'key' => $comp['key'],
                'label_en' => $comp['label_en'],
                'label_id' => $comp['label_id'],
                'is_custom' => false,
                'program_budget_item_id' => null,
            ];
        }

        $items = $program->budgetItems()->orderBy('id')->get();
        foreach ($items as $item) {
            if (($item->item_type ?? 'OTHER') !== 'OTHER' && ! empty($item->item_type)) {
                continue;
            }
            $schema[] = [
                'key' => 'custom_'.$item->id,
                'label_en' => $item->description,
                'label_id' => $item->description,
                'is_custom' => true,
                'program_budget_item_id' => $item->id,
            ];
        }

        return $schema;
    }

    /**
     * Recalculate TrainingProgram totals: Effective Budget = Bulky (Tab 1) + Sum(Per-Employee Budgets Tab 3).
     */
    public function recalculateProgramBudgets(TrainingProgram $program): TrainingProgram
    {
        $validItemIds = $program->budgetItems()->pluck('id')->all();

        // Clean up any employee budget rows pointing to removed Additional Cost items
        $orphanQuery = ProgramEmployeeBudget::where('training_program_id', $program->id)
            ->whereNotNull('program_budget_item_id');
        if (empty($validItemIds)) {
            $orphanQuery->delete();
        } else {
            $orphanQuery->whereNotIn('program_budget_item_id', $validItemIds)->delete();
        }

        // Resolve or initialize bulky_budgets for the 10 standard keys
        $bulky10 = is_array($program->bulky_budgets) ? $program->bulky_budgets : null;
        if ($bulky10 === null) {
            $bulky10 = [];
            foreach (self::STANDARD_COMPONENTS as $comp) {
                $key = $comp['key'];
                $bulky10[$key] = (float) ($program->$key ?? 0);
            }
            $program->bulky_budgets = $bulky10;
        }

        // Aggregate per-employee amounts by budget_key (only EMPLOYEE scope so BULKY ledger rows never double-count)
        $empSums = ProgramEmployeeBudget::where('training_program_id', $program->id)
            ->where(function ($q) {
                $q->where('allocation_scope', 'EMPLOYEE')->orWhereNull('allocation_scope');
            })
            ->selectRaw('budget_key, SUM(amount) as total')
            ->groupBy('budget_key')
            ->pluck('total', 'budget_key');

        $sum10 = 0.0;
        foreach (self::STANDARD_COMPONENTS as $comp) {
            $key = $comp['key'];
            $bulkyVal = (float) ($bulky10[$key] ?? 0);
            $empVal = (float) ($empSums[$key] ?? 0);
            $combined = $bulkyVal + $empVal;
            $program->$key = $combined;
            $sum10 += $combined;
        }

        // Update Additional Costs (ProgramBudgetItem): subtotal = bulky_amount + sum(per-employee)
        $customSum = 0.0;
        $budgetItems = $program->budgetItems()->orderBy('id')->get();
        foreach ($budgetItems as $item) {
            $bulkyAmt = $item->bulky_amount !== null ? (float) $item->bulky_amount : (float) $item->subtotal;
            $empAmt = (float) ($empSums['custom_'.$item->id] ?? 0);
            $combinedItem = $bulkyAmt + $empAmt;

            $item->bulky_amount = $bulkyAmt;
            $item->subtotal = $combinedItem;
            $item->save();

            if (($item->item_type ?? 'OTHER') === 'OTHER') {
                $customSum += $combinedItem;
            }
        }

        $program->total_budget = $sum10 + $customSum;
        $program->save();

        return $program->fresh([
            'tnaProposal',
            'tnaItem',
            'budgetItems',
            'participants',
            'classes' => fn ($q) => $q->with([
                'enrollments:id,training_class_id,nik,participant_name,user_id',
                'sessions' => fn ($sq) => $sq->orderBy('session_number'),
            ])->withCount(['sessions', 'enrollments'])->orderByDesc('id'),
        ]);
    }

    /**
     * Build complete payload for Tab 3 (Employee Budgets) & Tab 1 Summary breakdown.
     *
     * @return array<string, mixed>
     */
    public function getEmployeeBudgetPayload(TrainingProgram $program): array
    {
        $program = $this->recalculateProgramBudgets($program);
        $schema = $this->getBudgetSchema($program);
        $validKeys = collect($schema)->pluck('key')->all();

        $program->load([
            'classes' => fn ($q) => $q->orderBy('id'),
            'classes.enrollments' => fn ($q) => $q->orderBy('id'),
        ]);

        $allBudgetRows = ProgramEmployeeBudget::where('training_program_id', $program->id)
            ->whereIn('budget_key', $validKeys)
            ->get();

        $empRowsByEnrollment = $allBudgetRows
            ->filter(fn ($r) => ($r->allocation_scope ?? 'EMPLOYEE') === 'EMPLOYEE' && $r->class_enrollment_id !== null)
            ->groupBy('class_enrollment_id');

        $bulkyRowsByEnrollment = $allBudgetRows
            ->filter(fn ($r) => ($r->allocation_scope ?? 'EMPLOYEE') === 'BULKY' && $r->class_enrollment_id !== null)
            ->groupBy('class_enrollment_id');

        $karByNik = Karyawan::select('karyawan_id', 'nik', 'nama', 'jabatan', 'kantor_cabang', 'golongan')
            ->get()
            ->keyBy(fn ($k) => strtolower(trim((string) $k->nik)));

        $classesById = $program->classes->keyBy('id');
        $classesPayload = [];
        $empTotalsByKey = array_fill_keys($validKeys, 0.0);

        foreach ($program->classes as $cls) {
            $enrollmentsPayload = [];
            $classTotal = 0.0;

            foreach ($cls->enrollments as $enroll) {
                $empRows = $empRowsByEnrollment->get($enroll->id, collect())->keyBy('budget_key');
                $bulkyRows = $bulkyRowsByEnrollment->get($enroll->id, collect())->keyBy('budget_key');
                $isBulkyEnroll = $empRows->isEmpty() && $bulkyRows->isNotEmpty();
                $firstRow = $isBulkyEnroll ? $bulkyRows->first() : $empRows->first();
                $kar = ! empty($enroll->nik) ? $karByNik->get(strtolower(trim((string) $enroll->nik))) : null;

                $amounts = [];
                $bulkyAmounts = [];
                $rowTotal = 0.0;

                foreach ($validKeys as $k) {
                    $empAmt = isset($empRows[$k]) ? (float) $empRows[$k]->amount : 0.0;
                    $blkAmt = isset($bulkyRows[$k]) ? (float) $bulkyRows[$k]->amount : 0.0;
                    $amounts[$k] = $empAmt;
                    $bulkyAmounts[$k] = $blkAmt;
                    $rowTotal += $empAmt;
                    $empTotalsByKey[$k] += $empAmt;
                }

                $classTotal += $rowTotal;

                $enrollmentsPayload[] = [
                    'class_enrollment_id' => $enroll->id,
                    'nik' => $enroll->nik,
                    'participant_name' => $enroll->participant_name,
                    'allocation_scope' => $isBulkyEnroll ? 'BULKY' : 'EMPLOYEE',
                    'position' => $firstRow?->position ?: $enroll->position ?: $kar?->jabatan,
                    'department' => $enroll->department,
                    'placement' => $firstRow?->placement ?: $enroll->branch ?: $kar?->kantor_cabang,
                    'grade' => $firstRow?->grade ?: $enroll->grade ?: $kar?->golongan,
                    'budgets' => $amounts,
                    'bulky_budgets' => $bulkyAmounts,
                    'total' => $rowTotal,
                ];
            }

            $classesPayload[] = [
                'id' => $cls->id,
                'class_code' => $cls->class_code,
                'batch_name' => $cls->batch_name,
                'method' => $cls->method,
                'start_date' => $cls->start_date?->toDateString(),
                'end_date' => $cls->end_date?->toDateString(),
                'max_quota' => $cls->max_quota,
                'enrollments_count' => count($enrollmentsPayload),
                'enrollments' => $enrollmentsPayload,
                'class_employee_budget_total' => $classTotal,
            ];
        }

        // Group non-enrollment EMPLOYEE rows (e.g. Internal BWS Facilitators)
        $internalFacilitators = $this->groupNonEnrollmentBudgetRows(
            $allBudgetRows->filter(fn ($r) => ($r->allocation_scope ?? 'EMPLOYEE') === 'EMPLOYEE' && $r->class_enrollment_id === null),
            $validKeys,
            $classesById,
            $karByNik,
            $empTotalsByKey
        );

        // Group non-enrollment BULKY breakdown rows (PIC / Vendor / External Facilitator audit breakdown)
        $bulkyDummyTotals = array_fill_keys($validKeys, 0.0);
        $bulkyAllocations = $this->groupNonEnrollmentBudgetRows(
            $allBudgetRows->filter(fn ($r) => ($r->allocation_scope ?? 'EMPLOYEE') === 'BULKY' && $r->class_enrollment_id === null),
            $validKeys,
            $classesById,
            $karByNik,
            $bulkyDummyTotals
        );

        // Per-key summary comparing Bulky vs Employee vs Combined
        $bulky10 = is_array($program->bulky_budgets) ? $program->bulky_budgets : [];
        $customItemsById = $program->budgetItems->keyBy('id');

        $perKeySummary = [];
        $bulkyTotal = 0.0;
        $employeeTotal = 0.0;

        foreach ($schema as $col) {
            $k = $col['key'];
            if ($col['is_custom']) {
                $bi = $customItemsById->get($col['program_budget_item_id']);
                $bulkyVal = $bi ? (float) ($bi->bulky_amount ?? $bi->subtotal ?? 0) : 0.0;
            } else {
                $bulkyVal = (float) ($bulky10[$k] ?? 0);
            }
            $empVal = (float) ($empTotalsByKey[$k] ?? 0);
            $bulkyTotal += $bulkyVal;
            $employeeTotal += $empVal;

            $perKeySummary[$k] = [
                'bulky' => $bulkyVal,
                'employee' => $empVal,
                'total' => $bulkyVal + $empVal,
            ];
        }

        $karyawansLite = $karByNik->values()->map(fn ($k) => [
            'karyawan_id' => $k->karyawan_id,
            'nik' => $k->nik,
            'nama' => $k->nama,
            'jabatan' => $k->jabatan,
            'kantor_cabang' => $k->kantor_cabang,
            'golongan' => $k->golongan,
        ])->all();

        return [
            'program_id' => $program->id,
            'program_code' => $program->program_code,
            'schema' => $schema,
            'classes' => $classesPayload,
            'internal_facilitators' => $internalFacilitators,
            'bulky_allocations' => $bulkyAllocations,
            'karyawans' => $karyawansLite,
            'summary' => [
                'bulky_total' => $bulkyTotal,
                'employee_total' => $employeeTotal,
                'grand_total' => $bulkyTotal + $employeeTotal,
                'per_key' => $perKeySummary,
            ],
        ];
    }

    /**
     * Group non-enrollment ProgramEmployeeBudget rows (Internal Facilitators or PIC/Vendor rows) by payee_key.
     *
     * @param  \Illuminate\Support\Collection<int, ProgramEmployeeBudget>  $rows
     * @param  array<int, string>  $validKeys
     * @param  \Illuminate\Support\Collection<int, \App\Models\TrainingClass>  $classesById
     * @param  \Illuminate\Support\Collection<string, Karyawan>  $karByNik
     * @param  array<string, float>  $totalsAccumulator
     * @return array<int, array<string, mixed>>
     */
    private function groupNonEnrollmentBudgetRows($rows, array $validKeys, $classesById, $karByNik, array &$totalsAccumulator): array
    {
        $grouped = $rows->groupBy(function ($r) {
            if (! empty($r->payee_key)) {
                return (string) $r->payee_key;
            }

            return implode('|', [
                $r->role_type ?? 'INTERNAL_FACILITATOR',
                (int) $r->training_class_id,
                strtolower(trim((string) $r->nik)),
                strtolower(trim((string) $r->employee_name)),
            ]);
        });

        $result = [];
        foreach ($grouped as $payeeKey => $groupRows) {
            $first = $groupRows->first();
            $byKey = $groupRows->keyBy('budget_key');
            $cls = $classesById->get($first->training_class_id);
            $kar = ! empty($first->nik) ? $karByNik->get(strtolower(trim((string) $first->nik))) : null;

            $amounts = [];
            $rowTotal = 0.0;
            foreach ($validKeys as $k) {
                $amt = isset($byKey[$k]) ? (float) $byKey[$k]->amount : 0.0;
                $amounts[$k] = $amt;
                $rowTotal += $amt;
                $totalsAccumulator[$k] += $amt;
            }

            $result[] = [
                'payee_key' => (string) $payeeKey,
                'training_class_id' => $first->training_class_id,
                'class_code' => $cls?->class_code ?? '-',
                'batch_name' => $cls?->batch_name ?? '-',
                'karyawan_id' => $first->karyawan_id ?: $kar?->karyawan_id,
                'nik' => $first->nik ?: '',
                'employee_name' => $first->employee_name,
                'role_type' => $first->role_type ?? 'INTERNAL_FACILITATOR',
                'allocation_scope' => $first->allocation_scope ?? 'EMPLOYEE',
                'position' => $first->position ?: $kar?->jabatan ?: '-',
                'placement' => $first->placement ?: $kar?->kantor_cabang ?: '-',
                'grade' => $first->grade ?: $kar?->golongan ?: '-',
                'budgets' => $amounts,
                'total' => $rowTotal,
            ];
        }

        return $result;
    }

    /**
     * Calculate claimable Bulky & Per-Employee budget balances.
     * Only submitted/active claims (excluding REJECTED and DRAFT) count against remaining claimable balance.
     *
     * @return array<string, mixed>
     */
    public function getClaimableSummary(TrainingProgram $program, ?int $excludeTransactionId = null): array
    {
        $empPayload = $this->getEmployeeBudgetPayload($program);
        $schema = $empPayload['schema'];
        $schemaByKey = collect($schema)->keyBy('key');
        $bulkyPerKey = $empPayload['summary']['per_key'] ?? [];

        // Load active (non-rejected, non-draft) claims for this program
        $activeClaimsQuery = FinancialTransaction::where('training_program_id', $program->id)
            ->whereIn('claim_scope', ['BULKY', 'EMPLOYEE'])
            ->whereNotIn('status', ['REJECTED', 'DRAFT']);

        if ($excludeTransactionId !== null) {
            $activeClaimsQuery->where('id', '!=', $excludeTransactionId);
        }

        $activeClaims = $activeClaimsQuery->get();

        $bulkyPendingByKey = [];
        $bulkyApprovedByKey = [];
        $bulkyTerminsByKey = [];
        $empPendingByKey = []; // [enrollmentId][budgetKey] => amount
        $empApprovedByKey = [];
        $empTerminsByKey = []; // [enrollmentId][budgetKey] => array

        foreach ($activeClaims as $trx) {
            $isPending = in_array($trx->status, ['PENDING_APPROVAL', 'REVISED'], true);
            $lines = is_array($trx->claim_lines) && count($trx->claim_lines) > 0
                ? $trx->claim_lines
                : [[
                    'budget_key' => $trx->budget_key,
                    'claim_amount' => (float) $trx->amount,
                    'term_label' => 'Pembayaran',
                    'notes' => $trx->description,
                    'receipt_file_path' => $trx->receipt_file_path,
                    'receipt_file_name' => $trx->receipt_file_name,
                ]];

            foreach ($lines as $lineIdx => $line) {
                $key = $line['budget_key'] ?? null;
                $amt = (float) ($line['claim_amount'] ?? $line['amount'] ?? 0);
                if (! $key || $amt <= 0) {
                    continue;
                }

                $terminEntry = [
                    'transaction_id' => $trx->id,
                    'trx_number' => $trx->trx_number,
                    'line_index' => $lineIdx,
                    'term_label' => $line['term_label'] ?? 'Pembayaran',
                    'notes' => $line['notes'] ?? $trx->description,
                    'claim_amount' => $amt,
                    'status' => $trx->status,
                    'approval_status_badge' => $trx->approval_status_badge,
                    'receipt_file_path' => $line['receipt_file_path'] ?? $trx->receipt_file_path,
                    'receipt_file_name' => $line['receipt_file_name'] ?? $trx->receipt_file_name,
                    'created_at' => $trx->created_at?->toDateTimeString(),
                ];

                if ($trx->claim_scope === 'BULKY') {
                    if ($isPending) {
                        $bulkyPendingByKey[$key] = ($bulkyPendingByKey[$key] ?? 0.0) + $amt;
                    } else {
                        $bulkyApprovedByKey[$key] = ($bulkyApprovedByKey[$key] ?? 0.0) + $amt;
                    }
                    $bulkyTerminsByKey[$key][] = $terminEntry;
                } elseif ($trx->claim_scope === 'EMPLOYEE') {
                    $eId = (int) ($line['class_enrollment_id'] ?? $trx->class_enrollment_id ?? 0);
                    if ($eId <= 0) {
                        continue;
                    }
                    if ($isPending) {
                        $empPendingByKey[$eId][$key] = ($empPendingByKey[$eId][$key] ?? 0.0) + $amt;
                    } else {
                        $empApprovedByKey[$eId][$key] = ($empApprovedByKey[$eId][$key] ?? 0.0) + $amt;
                    }
                    $empTerminsByKey[$eId][$key][] = $terminEntry;
                }
            }
        }

        $bulkyClaims = [];
        $bulkyClaimedTotal = 0.0;
        $bulkyRemainingTotal = 0.0;

        foreach ($schema as $col) {
            $k = $col['key'];
            $base = (float) ($bulkyPerKey[$k]['bulky'] ?? 0);
            $pending = (float) ($bulkyPendingByKey[$k] ?? 0);
            $approved = (float) ($bulkyApprovedByKey[$k] ?? 0);
            $claimed = $pending + $approved;
            $remaining = $base - $claimed; // Signed variance: negative when over-budget

            $bulkyClaimedTotal += $claimed;
            $bulkyRemainingTotal += $remaining;

            $bulkyClaims[] = [
                'key' => $k,
                'label_en' => $col['label_en'],
                'label_id' => $col['label_id'],
                'is_custom' => (bool) $col['is_custom'],
                'program_budget_item_id' => $col['program_budget_item_id'],
                'base_budget' => $base,
                'claimed_pending' => $pending,
                'claimed_approved' => $approved,
                'total_claimed' => $claimed,
                'remaining_claimable' => $remaining,
                'over_budget_amount' => max(0.0, -$remaining),
                'previous_termins' => $bulkyTerminsByKey[$k] ?? [],
            ];
        }

        $employeeClasses = [];
        $employeeClaimedTotal = 0.0;
        $employeeRemainingTotal = 0.0;

        // Preload program-wide attendance summary per enrollment & per NIK/user in 2 fast queries
        $programClassIds = collect($empPayload['classes'])->pluck('id')->filter()->values()->all();
        $enrollmentMetaById = ! empty($programClassIds)
            ? ClassEnrollment::whereIn('training_class_id', $programClassIds)
                ->get(['id', 'user_id', 'nik', 'attendance_percentage', 'attendance_status'])
                ->keyBy('id')
            : collect();
        $hadirByEnrollmentId = ! empty($programClassIds)
            ? ClassAttendance::whereIn('training_class_id', $programClassIds)
                ->where('status', 'HADIR')
                ->selectRaw('class_enrollment_id, COUNT(*) as cnt')
                ->groupBy('class_enrollment_id')
                ->pluck('cnt', 'class_enrollment_id')
            : collect();

        foreach ($empPayload['classes'] as $cls) {
            $enrollList = [];
            foreach ($cls['enrollments'] as $enroll) {
                $eId = (int) $enroll['class_enrollment_id'];
                $enrMeta = $enrollmentMetaById->get($eId);
                $items = [];
                $allocSum = 0.0;
                $claimedSum = 0.0;
                $remSum = 0.0;

                foreach ($enroll['budgets'] as $k => $allocAmt) {
                    $base = (float) $allocAmt;
                    $pending = (float) ($empPendingByKey[$eId][$k] ?? 0);
                    $approved = (float) ($empApprovedByKey[$eId][$k] ?? 0);
                    $claimed = $pending + $approved;
                    $remaining = $base - $claimed; // Signed variance: negative when over-budget

                    if ($base <= 0 && $claimed <= 0) {
                        continue;
                    }

                    $colMeta = $schemaByKey->get($k);
                    $allocSum += $base;
                    $claimedSum += $claimed;
                    $remSum += $remaining;

                    $items[] = [
                        'key' => $k,
                        'label_en' => $colMeta['label_en'] ?? $k,
                        'label_id' => $colMeta['label_id'] ?? $k,
                        'is_custom' => (bool) ($colMeta['is_custom'] ?? false),
                        'base_budget' => $base,
                        'claimed_pending' => $pending,
                        'claimed_approved' => $approved,
                        'total_claimed' => $claimed,
                        'remaining_claimable' => $remaining,
                        'over_budget_amount' => max(0.0, -$remaining),
                        'previous_termins' => $empTerminsByKey[$eId][$k] ?? [],
                    ];
                }

                $employeeClaimedTotal += $claimedSum;
                $employeeRemainingTotal += $remSum;

                $enrollList[] = [
                    'class_enrollment_id' => $eId,
                    'nik' => $enroll['nik'],
                    'participant_name' => $enroll['participant_name'],
                    'position' => $enroll['position'],
                    'department' => $enroll['department'],
                    'attendance_percentage' => $enrMeta ? (float) ($enrMeta->attendance_percentage ?? 0) : 0.0,
                    'attendance_status' => $enrMeta?->attendance_status,
                    'hadir_count' => (int) ($hadirByEnrollmentId[$eId] ?? 0),
                    'items' => $items,
                    'total_allocated' => $allocSum,
                    'total_claimed' => $claimedSum,
                    'total_remaining' => $remSum,
                ];
            }

            $employeeClasses[] = [
                'id' => $cls['id'],
                'class_code' => $cls['class_code'],
                'batch_name' => $cls['batch_name'],
                'method' => $cls['method'],
                'enrollments' => $enrollList,
            ];
        }

        $draftQuery = FinancialTransaction::with(['maker:id,name'])
            ->where('training_program_id', $program->id)
            ->whereIn('claim_scope', ['BULKY', 'EMPLOYEE'])
            ->whereIn('status', ['DRAFT', 'REVISED'])
            ->orderByDesc('updated_at');

        if ($excludeTransactionId !== null) {
            $draftQuery->where('id', '!=', $excludeTransactionId);
        }

        $draftTransactions = $draftQuery->get()->map(fn ($d) => [
            'id' => $d->id,
            'trx_number' => $d->trx_number,
            'claim_scope' => $d->claim_scope,
            'status' => $d->status,
            'amount' => (float) $d->amount,
            'description' => $d->description,
            'maker_name' => $d->maker?->name,
            'updated_at' => $d->updated_at?->toDateTimeString(),
            'termin_count' => is_array($d->claim_lines) ? count($d->claim_lines) : 1,
        ])->values()->all();

        return [
            'program' => [
                'id' => $program->id,
                'program_code' => $program->program_code,
                'title' => $program->title,
                'total_budget' => (float) $program->total_budget,
                'realization_amount' => (float) ($program->realization_amount ?? 0),
            ],
            'bulky_claims' => $bulkyClaims,
            'employee_classes' => $employeeClasses,
            'draft_transactions' => $draftTransactions,
            'totals' => [
                'bulky_budget' => (float) ($empPayload['summary']['bulky_total'] ?? 0),
                'bulky_claimed' => $bulkyClaimedTotal,
                'bulky_remaining' => $bulkyRemainingTotal,
                'employee_budget' => (float) ($empPayload['summary']['employee_total'] ?? 0),
                'employee_claimed' => $employeeClaimedTotal,
                'employee_remaining' => $employeeRemainingTotal,
                'grand_budget' => (float) ($empPayload['summary']['grand_total'] ?? 0),
                'grand_claimed' => $bulkyClaimedTotal + $employeeClaimedTotal,
                'grand_remaining' => $bulkyRemainingTotal + $employeeRemainingTotal,
            ],
        ];
    }

    /**
     * Recompute program realization_amount from APPROVED/DISBURSED financial transactions.
     */
    public function recalculateProgramRealization(TrainingProgram $program): float
    {
        $classIds = $program->classes()->pluck('id')->all();

        $totalApproved = (float) FinancialTransaction::whereIn('status', ['APPROVED', 'DISBURSED'])
            ->where(function ($q) use ($program, $classIds) {
                $q->where('training_program_id', $program->id);
                if (! empty($classIds)) {
                    $q->orWhereIn('training_class_id', $classIds);
                }
            })
            ->sum('amount');

        $program->realization_amount = $totalApproved;
        $program->save();

        return $totalApproved;
    }
}
