<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassEnrollment;
use App\Models\ClassEvaluation;
use App\Models\FinancialTransaction;
use App\Models\PaymentDetail;
use App\Models\TnaBudgetTransfer;
use App\Models\TnaProposal;
use App\Models\TrainingClass;
use App\Models\TrainingProgram;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TnaMonitoringApiController extends Controller
{
    /**
     * Load all table columns in the active schema in ONE fast query.
     *
     * @return array<string, array<string, bool>>
     */
    private function loadSchemaMap(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = [];
        try {
            $dbName = DB::getDatabaseName();
            $rows = DB::select(
                'SELECT TABLE_NAME as tbl, COLUMN_NAME as col FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?',
                [$dbName]
            );
            foreach ($rows as $row) {
                $cached[$row->tbl][$row->col] = true;
            }
        } catch (\Throwable $e) {
            // Fallback per-table for SQLite/other drivers
            foreach ([
                'tna_proposals', 'training_programs', 'training_classes', 'class_enrollments',
                'class_evaluations', 'payment_details', 'financial_transactions',
                'program_budget_items', 'program_employee_budgets', 'tna_budget_transfers',
                'class_sessions', 'fiscal_years',
            ] as $tbl) {
                if (Schema::hasTable($tbl)) {
                    $cached[$tbl] = array_fill_keys(Schema::getColumnListing($tbl), true);
                }
            }
        }

        return $cached;
    }

    /**
     * Intersect desired columns with actual database table columns to prevent SQL errors across schema versions.
     *
     * @param  array<int, string>  $desired
     * @param  array<string, bool>  $existingMap
     * @return array<int, string>
     */
    private function safeCols(array $desired, array $existingMap): array
    {
        return array_values(array_filter($desired, fn ($c) => isset($existingMap[$c])));
    }

    /**
     * Ultra-fast batched TNA -> Program -> Class monitoring tree & aggregated KPIs.
     * Uses single-pass SQL GROUP BY aggregations and explicit appends stripping (0 N+1 queries).
     */
    public function index(Request $request): JsonResponse
    {
        $yearFilter = $request->query('year');
        $deptFilter = $request->query('department');
        $statusFilter = $request->query('status');
        $search = trim((string) $request->query('search', ''));

        $schemaMap = $this->loadSchemaMap();
        $tnaCols = $schemaMap['tna_proposals'] ?? [];
        $progCols = $schemaMap['training_programs'] ?? [];
        $clsCols = $schemaMap['training_classes'] ?? [];
        $enrollCols = $schemaMap['class_enrollments'] ?? [];
        $evalCols = $schemaMap['class_evaluations'] ?? [];
        $pdCols = $schemaMap['payment_details'] ?? [];
        $trxCols = $schemaMap['financial_transactions'] ?? [];
        $pbiCols = $schemaMap['program_budget_items'] ?? [];
        $pebCols = $schemaMap['program_employee_budgets'] ?? [];
        $hasTransfersTable = ! empty($schemaMap['tna_budget_transfers']);
        $hasSessionsTable = ! empty($schemaMap['class_sessions']);

        $tnaSelect = $this->safeCols([
            'id', 'proposal_code', 'department', 'year', 'proposed_by', 'priority',
            'total_budget_requested', 'total_budget_approved', 'minimum_regulator_investment',
            'realization_amount', 'status', 'tna_status', 'approval_status_badge',
            'target_quarter', 'strategic_objective', 'fiscal_year_id', 'approved_at', 'created_at',
        ], $tnaCols);

        $proposalsQuery = TnaProposal::query()
            ->select($tnaSelect)
            ->with(['proposer:id,name,nik,department'])
            ->withCount('items')
            ->orderByDesc('year')
            ->orderByDesc('id');

        if (isset($tnaCols['fiscal_year_id']) && ! empty($schemaMap['fiscal_years'])) {
            $proposalsQuery->with(['fiscalYear:id,year,status']);
        }

        $allProposals = $proposalsQuery->get()->each->setAppends([]);

        $availableYears = $allProposals->pluck('year')->filter()->unique()->sortDesc()->values()->all();
        $availableDepartments = $allProposals->pluck('department')->filter()->unique()->sort()->values()->all();
        $availableStatuses = $allProposals->pluck('status')->filter()->unique()->values()->all();

        $tnaIds = $allProposals->pluck('id')->all();
        if (empty($tnaIds)) {
            return response()->json([
                'summary' => $this->emptySummary(),
                'filters' => [
                    'years' => $availableYears,
                    'departments' => $availableDepartments,
                    'statuses' => $availableStatuses,
                ],
                'divisions' => [],
                'tree' => [],
            ]);
        }

        // Batch 1: Programs linked to those TNAs
        $progSelect = $this->safeCols([
            'id', 'tna_proposal_id', 'tna_item_id', 'program_code', 'title',
            'category', 'bi_category', 'program_type', 'execution_type', 'department',
            'facilitator', 'start_date', 'end_date', 'total_budget', 'realization_amount',
            'status', 'target_participants_count',
        ], $progCols);

        $programs = TrainingProgram::query()
            ->select($progSelect)
            ->whereIn('tna_proposal_id', $tnaIds)
            ->orderBy('id')
            ->get()
            ->each->setAppends([]);

        $programIds = $programs->pluck('id')->all();
        $programTnaMap = $programs->pluck('tna_proposal_id', 'id')->all();

        // Batch 2: Classes linked via program_id OR directly via tna_proposal_id
        $clsSelect = $this->safeCols([
            'id', 'program_id', 'tna_proposal_id', 'class_code', 'batch_name', 'method',
            'trainer_name', 'pic_name', 'pic_user_ids', 'location_or_url', 'start_date', 'end_date',
            'max_quota', 'is_unlimited', 'dual_control_status', 'passing_grade',
            'duration_hours', 'duration_days',
        ], $clsCols);

        $classes = TrainingClass::query()
            ->select($clsSelect)
            ->where(function ($q) use ($tnaIds, $programIds) {
                $q->whereIn('tna_proposal_id', $tnaIds);
                if (! empty($programIds)) {
                    $q->orWhereIn('program_id', $programIds);
                }
            })
            ->orderBy('id')
            ->get()
            ->each->setAppends([]);

        $classIds = $classes->pluck('id')->all();

        // Batch 3: SQL Aggregates for Sessions, Enrollments & Certificates, Evaluations, Payments
        $sessionAgg = ($hasSessionsTable && ! empty($classIds))
            ? DB::table('class_sessions')
                ->selectRaw('training_class_id, COUNT(*) as sessions_count')
                ->whereIn('training_class_id', $classIds)
                ->groupBy('training_class_id')
                ->pluck('sessions_count', 'training_class_id')
                ->all()
            : [];

        $enrollmentAgg = collect();
        if (! empty($classIds) && ! empty($enrollCols)) {
            $certExpr = isset($enrollCols['certificate_number'])
                ? "SUM(CASE WHEN certificate_number IS NOT NULL AND certificate_number != '' THEN 1 ELSE 0 END)"
                : (isset($enrollCols['certificate_id'])
                    ? "SUM(CASE WHEN certificate_id IS NOT NULL AND certificate_id != '' THEN 1 ELSE 0 END)"
                    : '0');
            $attExpr = isset($enrollCols['attendance_percentage']) ? 'AVG(attendance_percentage)' : 'NULL';
            $preExpr = isset($enrollCols['pre_test_score']) ? 'AVG(pre_test_score)' : 'NULL';
            $postExpr = isset($enrollCols['post_test_score']) ? 'AVG(post_test_score)' : 'NULL';
            $taskExpr = isset($enrollCols['task_score']) ? 'AVG(task_score)' : 'NULL';
            $finExpr = isset($enrollCols['final_score']) ? 'AVG(final_score)' : 'NULL';

            $enrollmentAgg = DB::table('class_enrollments')
                ->selectRaw("
                    training_class_id,
                    COUNT(*) as participants_count,
                    SUM(CASE WHEN completion_status = 'PASSED' THEN 1 ELSE 0 END) as passed_count,
                    {$certExpr} as certificates_count,
                    {$attExpr} as avg_attendance,
                    {$preExpr} as avg_pre_test,
                    {$postExpr} as avg_post_test,
                    {$taskExpr} as avg_task_score,
                    {$finExpr} as avg_final_score
                ")
                ->whereIn('training_class_id', $classIds)
                ->groupBy('training_class_id')
                ->get()
                ->keyBy('training_class_id');
        }

        $evalAgg = collect();
        if (! empty($classIds) && ! empty($evalCols)) {
            $instExpr = isset($evalCols['instructor_avg']) ? 'COALESCE(instructor_avg, instructor_rating)' : 'instructor_rating';
            $matExpr = isset($evalCols['material_avg']) ? 'COALESCE(material_avg, material_rating)' : 'material_rating';
            $commExpr = isset($evalCols['committee_avg'])
                ? (isset($evalCols['committee_rating']) ? 'COALESCE(committee_avg, committee_rating)' : 'committee_avg')
                : (isset($evalCols['committee_rating']) ? 'committee_rating' : 'facility_rating');
            $baseOverall = '(COALESCE(instructor_rating,0) + COALESCE(material_rating,0) + COALESCE(facility_rating,0)) / NULLIF((CASE WHEN instructor_rating IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN material_rating IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN facility_rating IS NOT NULL THEN 1 ELSE 0 END), 0)';
            $overallExpr = isset($evalCols['overall_avg']) ? "COALESCE(overall_avg, {$baseOverall})" : $baseOverall;

            $evalAgg = DB::table('class_evaluations')
                ->selectRaw("
                    training_class_id,
                    COUNT(*) as eval_count,
                    AVG({$overallExpr}) as avg_overall,
                    AVG({$instExpr}) as avg_instructor,
                    AVG({$matExpr}) as avg_material,
                    AVG({$commExpr}) as avg_committee
                ")
                ->whereIn('training_class_id', $classIds)
                ->groupBy('training_class_id')
                ->get()
                ->keyBy('training_class_id');
        }

        $pdByClass = collect();
        $pdByProgram = collect();
        if (! empty($pdCols)) {
            $pdAmtCol = isset($pdCols['total_transfer']) ? 'total_transfer' : 'amount';
            if (! empty($classIds) && isset($pdCols['training_class_id'])) {
                $pdByClass = DB::table('payment_details')
                    ->selectRaw("
                        training_class_id,
                        COUNT(*) as pd_count,
                        SUM({$pdAmtCol}) as total_amount,
                        SUM(CASE WHEN validation_status = 'APPROVED_FINAL' THEN {$pdAmtCol} ELSE 0 END) as approved_final_amount,
                        SUM(CASE WHEN validation_status IN ('PENDING_LND', 'APPROVED_1', 'IN_PAYMENT_FORM', 'APPROVED_FINAL') THEN {$pdAmtCol} ELSE 0 END) as committed_amount
                    ")
                    ->whereIn('training_class_id', $classIds)
                    ->groupBy('training_class_id')
                    ->get()
                    ->keyBy('training_class_id');
            }
            if (! empty($programIds) && isset($pdCols['training_program_id'])) {
                $pdByProgram = DB::table('payment_details')
                    ->selectRaw("
                        training_program_id,
                        COUNT(*) as pd_count,
                        SUM({$pdAmtCol}) as total_amount,
                        SUM(CASE WHEN validation_status = 'APPROVED_FINAL' THEN {$pdAmtCol} ELSE 0 END) as approved_final_amount,
                        SUM(CASE WHEN validation_status IN ('PENDING_LND', 'APPROVED_1', 'IN_PAYMENT_FORM', 'APPROVED_FINAL') THEN {$pdAmtCol} ELSE 0 END) as committed_amount
                    ")
                    ->whereIn('training_program_id', $programIds)
                    ->groupBy('training_program_id')
                    ->get()
                    ->keyBy('training_program_id');
            }
        }

        $trxByProgram = (! empty($programIds) && isset($trxCols['training_program_id']))
            ? DB::table('financial_transactions')
                ->selectRaw("
                    training_program_id,
                    COUNT(*) as trx_count,
                    SUM(CASE WHEN status IN ('APPROVED', 'DISBURSED') THEN amount ELSE 0 END) as approved_amount,
                    SUM(CASE WHEN status NOT IN ('DRAFT', 'REJECTED') THEN amount ELSE 0 END) as committed_amount
                ")
                ->whereIn('training_program_id', $programIds)
                ->groupBy('training_program_id')
                ->get()
                ->keyBy('training_program_id')
            : collect();

        $trxByClass = (! empty($classIds) && isset($trxCols['training_class_id']))
            ? DB::table('financial_transactions')
                ->selectRaw("
                    training_class_id,
                    COUNT(*) as trx_count,
                    SUM(CASE WHEN status IN ('APPROVED', 'DISBURSED') THEN amount ELSE 0 END) as approved_amount,
                    SUM(CASE WHEN status NOT IN ('DRAFT', 'REJECTED') THEN amount ELSE 0 END) as committed_amount
                ")
                ->whereIn('training_class_id', $classIds)
                ->groupBy('training_class_id')
                ->get()
                ->keyBy('training_class_id')
            : collect();

        $trxByTna = isset($trxCols['tna_proposal_id'])
            ? DB::table('financial_transactions')
                ->selectRaw("
                    tna_proposal_id,
                    COUNT(*) as trx_count,
                    SUM(CASE WHEN status IN ('APPROVED', 'DISBURSED') THEN amount ELSE 0 END) as approved_amount,
                    SUM(CASE WHEN status NOT IN ('DRAFT', 'REJECTED') THEN amount ELSE 0 END) as committed_amount
                ")
                ->whereIn('tna_proposal_id', $tnaIds)
                ->groupBy('tna_proposal_id')
                ->get()
                ->keyBy('tna_proposal_id')
            : collect();

        $budgetTransfersByTna = $hasTransfersTable
            ? DB::table('tna_budget_transfers')
                ->selectRaw("
                    tna_proposal_id,
                    COUNT(*) as transfers_count,
                    SUM(CASE WHEN status = 'APPROVED' THEN transfer_amount ELSE 0 END) as transferred_amount
                ")
                ->whereIn('tna_proposal_id', $tnaIds)
                ->groupBy('tna_proposal_id')
                ->get()
                ->keyBy('tna_proposal_id')
            : collect();

        $bulkyBudgetByProgram = [];
        if (! empty($programIds) && ! empty($pbiCols)) {
            $bulkyExpr = isset($pbiCols['bulky_amount']) ? 'SUM(COALESCE(bulky_amount, subtotal, 0))' : 'SUM(COALESCE(subtotal, 0))';
            $bulkyBudgetByProgram = DB::table('program_budget_items')
                ->selectRaw("training_program_id, {$bulkyExpr} as bulky_sum")
                ->whereIn('training_program_id', $programIds)
                ->groupBy('training_program_id')
                ->pluck('bulky_sum', 'training_program_id')
                ->all();
        }

        $empBudgetByProgram = [];
        if (! empty($programIds) && ! empty($pebCols)) {
            $empAmtCol = isset($pebCols['amount']) ? 'amount' : (isset($pebCols['total_amount']) ? 'total_amount' : null);
            if ($empAmtCol !== null) {
                $empBudgetByProgram = DB::table('program_employee_budgets')
                    ->selectRaw("training_program_id, SUM(COALESCE({$empAmtCol}, 0)) as emp_sum")
                    ->whereIn('training_program_id', $programIds)
                    ->groupBy('training_program_id')
                    ->pluck('emp_sum', 'training_program_id')
                    ->all();
            }
        }

        $allPicUserIds = $classes
            ->flatMap(fn ($c) => is_array($c->pic_user_ids) ? $c->pic_user_ids : [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $picUserNames = ! empty($allPicUserIds)
            ? DB::table('users')->whereIn('id', $allPicUserIds)->orderBy('name')->pluck('name', 'id')->all()
            : [];

        // Enrich classes map
        $classesByProgram = [];
        $orphanClassesByTna = [];

        foreach ($classes as $cls) {
            $eAgg = $enrollmentAgg->get($cls->id);
            $evAgg = $evalAgg->get($cls->id);
            $pdCls = $pdByClass->get($cls->id);
            $trxCls = $trxByClass->get($cls->id);

            $picDisplay = null;
            if (is_array($cls->pic_user_ids) && ! empty($cls->pic_user_ids)) {
                $names = collect($cls->pic_user_ids)
                    ->map(fn ($uid) => $picUserNames[(int) $uid] ?? null)
                    ->filter()
                    ->values()
                    ->all();
                if (! empty($names)) {
                    $picDisplay = implode(', ', $names);
                }
            }
            if (! $picDisplay) {
                $picDisplay = $cls->pic_name ?: null;
            }

            $realizedCls = (float) ($pdCls->approved_final_amount ?? 0);
            $committedCls = (float) ($pdCls->committed_amount ?? 0);
            if ($realizedCls <= 0 && (float) ($trxCls->approved_amount ?? 0) > 0) {
                $realizedCls = (float) $trxCls->approved_amount;
            }
            if ($committedCls <= 0 && (float) ($trxCls->committed_amount ?? 0) > 0) {
                $committedCls = (float) $trxCls->committed_amount;
            }

            $clsRow = [
                'id' => $cls->id,
                'program_id' => $cls->program_id,
                'tna_proposal_id' => $cls->tna_proposal_id ?: ($programTnaMap[$cls->program_id] ?? null),
                'class_code' => $cls->class_code,
                'batch_name' => $cls->batch_name,
                'method' => $cls->method,
                'trainer_name' => $cls->trainer_name ?? null,
                'pic_name' => $cls->pic_name,
                'pic_display' => $picDisplay,
                'location_or_url' => $cls->location_or_url,
                'start_date' => $cls->start_date ? $cls->start_date->format('Y-m-d') : null,
                'end_date' => $cls->end_date ? $cls->end_date->format('Y-m-d') : null,
                'max_quota' => (int) ($cls->max_quota ?? 0),
                'is_unlimited' => (bool) ($cls->is_unlimited ?? false),
                'dual_control_status' => $cls->dual_control_status,
                'duration_hours' => (float) ($cls->duration_hours ?? 0),
                'duration_days' => (int) ($cls->duration_days ?? 0),
                'sessions_count' => (int) ($sessionAgg[$cls->id] ?? 0),
                'participants_count' => (int) ($eAgg->participants_count ?? 0),
                'passed_count' => (int) ($eAgg->passed_count ?? 0),
                'certificates_count' => (int) ($eAgg->certificates_count ?? 0),
                'avg_attendance' => $eAgg && $eAgg->avg_attendance !== null ? round((float) $eAgg->avg_attendance, 1) : null,
                'avg_pre_test' => $eAgg && $eAgg->avg_pre_test !== null ? round((float) $eAgg->avg_pre_test, 1) : null,
                'avg_post_test' => $eAgg && $eAgg->avg_post_test !== null ? round((float) $eAgg->avg_post_test, 1) : null,
                'avg_task_score' => $eAgg && $eAgg->avg_task_score !== null ? round((float) $eAgg->avg_task_score, 1) : null,
                'avg_final_score' => $eAgg && $eAgg->avg_final_score !== null ? round((float) $eAgg->avg_final_score, 1) : null,
                'eval_count' => (int) ($evAgg->eval_count ?? 0),
                'avg_eval_overall' => $evAgg && $evAgg->avg_overall !== null ? round((float) $evAgg->avg_overall, 2) : null,
                'avg_eval_instructor' => $evAgg && $evAgg->avg_instructor !== null ? round((float) $evAgg->avg_instructor, 2) : null,
                'avg_eval_material' => $evAgg && $evAgg->avg_material !== null ? round((float) $evAgg->avg_material, 2) : null,
                'avg_eval_committee' => $evAgg && $evAgg->avg_committee !== null ? round((float) $evAgg->avg_committee, 2) : null,
                'realized_amount' => $realizedCls,
                'committed_amount' => $committedCls,
                'pd_count' => (int) ($pdCls->pd_count ?? 0),
                'trx_count' => (int) ($trxCls->trx_count ?? 0),
            ];

            if ($cls->program_id) {
                $classesByProgram[$cls->program_id][] = $clsRow;
            } elseif ($cls->tna_proposal_id) {
                $orphanClassesByTna[$cls->tna_proposal_id][] = $clsRow;
            }
        }

        // Enrich programs map grouped by TNA
        $programsByTna = [];
        foreach ($programs as $prog) {
            $progClasses = $classesByProgram[$prog->id] ?? [];
            $pdPrg = $pdByProgram->get($prog->id);
            $trxPrg = $trxByProgram->get($prog->id);

            $prgBudget = (float) ($prog->total_budget ?? 0);
            $pdFinal = (float) ($pdPrg->approved_final_amount ?? 0);
            $pdCommitted = (float) ($pdPrg->committed_amount ?? 0);
            $clsRealizedSum = array_sum(array_column($progClasses, 'realized_amount'));
            $clsCommittedSum = array_sum(array_column($progClasses, 'committed_amount'));

            $prgRealization = max((float) ($prog->realization_amount ?? 0), $pdFinal, (float) ($trxPrg->approved_amount ?? 0), $clsRealizedSum);
            $prgCommitted = max($prgRealization, $pdCommitted, (float) ($trxPrg->committed_amount ?? 0), $clsCommittedSum);

            $pParticipants = array_sum(array_column($progClasses, 'participants_count'));
            $pPassed = array_sum(array_column($progClasses, 'passed_count'));
            $pCerts = array_sum(array_column($progClasses, 'certificates_count'));
            $pSessions = array_sum(array_column($progClasses, 'sessions_count'));
            $pEvalCount = array_sum(array_column($progClasses, 'eval_count'));

            $pPreScores = array_filter(array_column($progClasses, 'avg_pre_test'), fn ($v) => $v !== null);
            $pPostScores = array_filter(array_column($progClasses, 'avg_post_test'), fn ($v) => $v !== null);
            $pFinalScores = array_filter(array_column($progClasses, 'avg_final_score'), fn ($v) => $v !== null);
            $pEvalAvgs = array_filter(array_column($progClasses, 'avg_eval_overall'), fn ($v) => $v !== null);

            $programsByTna[$prog->tna_proposal_id][] = [
                'id' => $prog->id,
                'tna_proposal_id' => $prog->tna_proposal_id,
                'tna_item_id' => $prog->tna_item_id ?? null,
                'program_code' => $prog->program_code,
                'title' => $prog->title,
                'category' => $prog->category,
                'bi_category' => $prog->bi_category ?? null,
                'program_type' => $prog->program_type ?? null,
                'execution_type' => $prog->execution_type ?? 'BATCH',
                'department' => $prog->department ?? null,
                'facilitator' => $prog->facilitator ?? null,
                'start_date' => $prog->start_date ? $prog->start_date->format('Y-m-d') : null,
                'end_date' => $prog->end_date ? $prog->end_date->format('Y-m-d') : null,
                'status' => $prog->status,
                'total_budget' => $prgBudget,
                'bulky_budget' => (float) ($bulkyBudgetByProgram[$prog->id] ?? 0),
                'employee_budget' => (float) ($empBudgetByProgram[$prog->id] ?? 0),
                'realization_amount' => $prgRealization,
                'committed_amount' => $prgCommitted,
                'remaining_budget' => $prgBudget - $prgRealization,
                'absorption_pct' => $prgBudget > 0 ? round(($prgRealization / $prgBudget) * 100, 1) : 0.0,
                'classes_count' => count($progClasses),
                'sessions_count' => $pSessions,
                'participants_count' => $pParticipants,
                'passed_count' => $pPassed,
                'certificates_count' => $pCerts,
                'avg_pre_test' => ! empty($pPreScores) ? round(array_sum($pPreScores) / count($pPreScores), 1) : null,
                'avg_post_test' => ! empty($pPostScores) ? round(array_sum($pPostScores) / count($pPostScores), 1) : null,
                'avg_final_score' => ! empty($pFinalScores) ? round(array_sum($pFinalScores) / count($pFinalScores), 1) : null,
                'eval_count' => $pEvalCount,
                'avg_eval_overall' => ! empty($pEvalAvgs) ? round(array_sum($pEvalAvgs) / count($pEvalAvgs), 2) : null,
                'pd_count' => (int) ($pdPrg->pd_count ?? 0),
                'trx_count' => (int) ($trxPrg->trx_count ?? 0),
                'classes' => $progClasses,
            ];
        }

        // Build final TNA Tree nodes and apply filters
        $tree = [];
        foreach ($allProposals as $tna) {
            if ($yearFilter && $yearFilter !== 'ALL' && (string) $tna->year !== (string) $yearFilter) {
                continue;
            }
            if ($deptFilter && $deptFilter !== 'ALL' && $tna->department !== $deptFilter) {
                continue;
            }
            if ($statusFilter && $statusFilter !== 'ALL' && $tna->status !== $statusFilter) {
                continue;
            }

            $tnaPrograms = $programsByTna[$tna->id] ?? [];
            $orphanClasses = $orphanClassesByTna[$tna->id] ?? [];
            $tnaTransferAgg = $budgetTransfersByTna->get($tna->id);

            $programsBudgetTotal = array_sum(array_column($tnaPrograms, 'total_budget'));
            $programsRealizationTotal = array_sum(array_column($tnaPrograms, 'realization_amount'));
            $programsCommittedTotal = array_sum(array_column($tnaPrograms, 'committed_amount'));

            $tnaReq = (float) ($tna->total_budget_requested ?? 0);
            $tnaApp = (float) ($tna->total_budget_approved ?? 0);
            $tnaBaseBudget = $tnaApp > 0 ? $tnaApp : $tnaReq;
            $tnaTrxAgg = $trxByTna->get($tna->id);
            $tnaRealized = max((float) ($tna->realization_amount ?? 0), $programsRealizationTotal, (float) ($tnaTrxAgg->approved_amount ?? 0));
            $tnaCommitted = max($tnaRealized, $programsCommittedTotal, (float) ($tnaTrxAgg->committed_amount ?? 0));

            $classesCount = array_sum(array_column($tnaPrograms, 'classes_count')) + count($orphanClasses);
            $sessionsCount = array_sum(array_column($tnaPrograms, 'sessions_count')) + array_sum(array_column($orphanClasses, 'sessions_count'));
            $participantsCount = array_sum(array_column($tnaPrograms, 'participants_count')) + array_sum(array_column($orphanClasses, 'participants_count'));
            $passedCount = array_sum(array_column($tnaPrograms, 'passed_count')) + array_sum(array_column($orphanClasses, 'passed_count'));
            $certsCount = array_sum(array_column($tnaPrograms, 'certificates_count')) + array_sum(array_column($orphanClasses, 'certificates_count'));
            $evalCount = array_sum(array_column($tnaPrograms, 'eval_count')) + array_sum(array_column($orphanClasses, 'eval_count'));

            $preScores = array_filter(array_column($tnaPrograms, 'avg_pre_test'), fn ($v) => $v !== null);
            $postScores = array_filter(array_column($tnaPrograms, 'avg_post_test'), fn ($v) => $v !== null);
            $finalScores = array_filter(array_column($tnaPrograms, 'avg_final_score'), fn ($v) => $v !== null);
            $evalAvgs = array_filter(array_column($tnaPrograms, 'avg_eval_overall'), fn ($v) => $v !== null);

            if ($search !== '') {
                $needle = mb_strtolower($search);
                $haystacks = [
                    $tna->proposal_code,
                    $tna->department,
                    $tna->strategic_objective,
                    $tna->proposer?->name,
                ];
                foreach ($tnaPrograms as $tp) {
                    $haystacks[] = $tp['program_code'];
                    $haystacks[] = $tp['title'];
                    $haystacks[] = $tp['category'];
                    foreach ($tp['classes'] as $tc) {
                        $haystacks[] = $tc['class_code'];
                        $haystacks[] = $tc['batch_name'];
                        $haystacks[] = $tc['trainer_name'];
                    }
                }
                $matched = false;
                foreach ($haystacks as $h) {
                    if ($h && str_contains(mb_strtolower((string) $h), $needle)) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    continue;
                }
            }

            $tree[] = [
                'id' => $tna->id,
                'proposal_code' => $tna->proposal_code,
                'department' => $tna->department,
                'year' => $tna->year,
                'priority' => $tna->priority,
                'status' => $tna->status,
                'tna_status' => $tna->tna_status ?? null,
                'approval_status_badge' => $tna->approval_status_badge ?? null,
                'target_quarter' => $tna->target_quarter ?? null,
                'strategic_objective' => $tna->strategic_objective ?? null,
                'proposer_name' => $tna->proposer?->name ?? '-',
                'tna_items_count' => (int) ($tna->items_count ?? 0),
                'total_budget_requested' => $tnaReq,
                'total_budget_approved' => $tnaApp,
                'minimum_regulator_investment' => (float) ($tna->minimum_regulator_investment ?? 0),
                'programs_budget_total' => $programsBudgetTotal,
                'realization_amount' => $tnaRealized,
                'committed_amount' => $tnaCommitted,
                'remaining_budget' => $tnaBaseBudget - $tnaRealized,
                'absorption_pct' => $tnaBaseBudget > 0 ? round(($tnaRealized / $tnaBaseBudget) * 100, 1) : 0.0,
                'transfers_count' => (int) ($tnaTransferAgg->transfers_count ?? 0),
                'transferred_amount' => (float) ($tnaTransferAgg->transferred_amount ?? 0),
                'programs_count' => count($tnaPrograms),
                'classes_count' => $classesCount,
                'sessions_count' => $sessionsCount,
                'participants_count' => $participantsCount,
                'passed_count' => $passedCount,
                'certificates_count' => $certsCount,
                'avg_pre_test' => ! empty($preScores) ? round(array_sum($preScores) / count($preScores), 1) : null,
                'avg_post_test' => ! empty($postScores) ? round(array_sum($postScores) / count($postScores), 1) : null,
                'avg_final_score' => ! empty($finalScores) ? round(array_sum($finalScores) / count($finalScores), 1) : null,
                'eval_count' => $evalCount,
                'avg_eval_overall' => ! empty($evalAvgs) ? round(array_sum($evalAvgs) / count($evalAvgs), 2) : null,
                'programs' => $tnaPrograms,
                'orphan_classes' => $orphanClasses,
            ];
        }

        return response()->json([
            'summary' => $this->computeSummaryFromTree($tree),
            'filters' => [
                'years' => $availableYears,
                'departments' => $availableDepartments,
                'statuses' => $availableStatuses,
            ],
            'divisions' => $this->computeDivisionBreakdown($tree),
            'tree' => $tree,
        ]);
    }

    /**
     * Lazy-loaded deep root-to-leaf inspection payload for a single TNA.
     */
    public function drilldown(int $tnaId): JsonResponse
    {
        $schemaMap = $this->loadSchemaMap();
        $tnaCols = $schemaMap['tna_proposals'] ?? [];
        $progCols = $schemaMap['training_programs'] ?? [];
        $clsCols = $schemaMap['training_classes'] ?? [];
        $enrollCols = $schemaMap['class_enrollments'] ?? [];
        $evalCols = $schemaMap['class_evaluations'] ?? [];
        $pdCols = $schemaMap['payment_details'] ?? [];
        $trxCols = $schemaMap['financial_transactions'] ?? [];

        $tnaRelations = [
            'proposer:id,name,nik,department',
            'approver:id,name,nik,department',
            'items.category:id,name',
            'items.subCategory:id,name',
            'approvalHistories.approver:id,name,nik',
        ];
        if (isset($tnaCols['fiscal_year_id']) && ! empty($schemaMap['fiscal_years'])) {
            $tnaRelations[] = 'fiscalYear:id,year,status';
        }

        $proposal = TnaProposal::with($tnaRelations)->findOrFail($tnaId);

        $progSelect = $this->safeCols([
            'id', 'tna_proposal_id', 'tna_item_id', 'program_code', 'title',
            'category', 'bi_category', 'program_type', 'execution_type', 'department',
            'facilitator', 'start_date', 'end_date', 'total_budget', 'realization_amount', 'status',
            'created_by', 'created_at',
        ], $progCols);

        $programsQuery = TrainingProgram::query()
            ->select($progSelect)
            ->with(['budgetItems', 'creator:id,name,nik', 'approvalHistories.approver:id,name,nik'])
            ->where('tna_proposal_id', $tnaId)
            ->orderBy('id');

        if (! empty($schemaMap['program_employee_budgets'])) {
            $programsQuery->withCount('employeeBudgets');
        }

        $programs = $programsQuery->get()->each->setAppends([]);
        $programIds = $programs->pluck('id')->all();

        $clsSelect = $this->safeCols([
            'id', 'program_id', 'tna_proposal_id', 'class_code', 'batch_name', 'method',
            'trainer_name', 'pic_name', 'pic_user_ids', 'location_or_url', 'start_date', 'end_date',
            'max_quota', 'is_unlimited', 'dual_control_status', 'passing_grade',
            'duration_hours', 'duration_days', 'maker_id', 'created_at',
        ], $clsCols);

        $classes = TrainingClass::query()
            ->select($clsSelect)
            ->with(['program:id,program_code,title', 'maker:id,name,nik'])
            ->withCount(['sessions', 'enrollments'])
            ->where(function ($q) use ($tnaId, $programIds) {
                $q->where('tna_proposal_id', $tnaId);
                if (! empty($programIds)) {
                    $q->orWhereIn('program_id', $programIds);
                }
            })
            ->orderBy('id')
            ->get()
            ->each->setAppends([]);

        $classIds = $classes->pluck('id')->all();

        $enrollments = collect();
        if (! empty($classIds) && ! empty($enrollCols)) {
            $enrollSelect = $this->safeCols([
                'id', 'training_class_id', 'participant_code', 'nik', 'participant_name',
                'department', 'branch', 'position', 'attendance_percentage',
                'pre_test_score', 'post_test_score', 'task_score', 'final_score',
                'grade', 'completion_status', 'certificate_number', 'certificate_id', 'certificate_issued_at',
            ], $enrollCols);

            $enrollments = ClassEnrollment::query()
                ->select($enrollSelect)
                ->with(['trainingClass:id,class_code,batch_name,program_id', 'trainingClass.program:id,program_code,title'])
                ->whereIn('training_class_id', $classIds)
                ->orderBy('training_class_id')
                ->orderBy('participant_name')
                ->get();
        }

        $evaluations = collect();
        if (! empty($classIds) && ! empty($evalCols)) {
            $evalSelect = $this->safeCols([
                'id', 'evaluation_code', 'training_class_id', 'class_enrollment_id', 'user_id',
                'instructor_rating', 'material_rating', 'facility_rating', 'committee_rating',
                'recommendation_rating', 'material_avg', 'instructor_avg', 'committee_avg',
                'overall_avg', 'feedback_notes', 'created_at',
            ], $evalCols);

            $evaluations = ClassEvaluation::query()
                ->select($evalSelect)
                ->with(['trainingClass:id,class_code,batch_name', 'enrollment:id,nik,participant_name'])
                ->whereIn('training_class_id', $classIds)
                ->orderByDesc('id')
                ->get();
        }

        $transactions = collect();
        if (! empty($trxCols)) {
            $trxSelect = $this->safeCols([
                'id', 'trx_number', 'training_program_id', 'training_class_id', 'tna_proposal_id',
                'category', 'claim_scope', 'description', 'amount', 'status', 'maker_id', 'created_at',
            ], $trxCols);

            $trxWith = ['trainingClass:id,class_code,batch_name', 'maker:id,name,nik'];
            if (isset($trxCols['training_program_id'])) {
                $trxWith[] = 'trainingProgram:id,program_code,title';
            }

            $transactions = FinancialTransaction::query()
                ->select($trxSelect)
                ->with($trxWith)
                ->where(function ($q) use ($tnaId, $programIds, $classIds, $trxCols) {
                    $q->where('tna_proposal_id', $tnaId);
                    if (! empty($programIds) && isset($trxCols['training_program_id'])) {
                        $q->orWhereIn('training_program_id', $programIds);
                    }
                    if (! empty($classIds) && isset($trxCols['training_class_id'])) {
                        $q->orWhereIn('training_class_id', $classIds);
                    }
                })
                ->orderByDesc('id')
                ->get();
        }

        $paymentDetails = collect();
        if (! empty($pdCols) && (! empty($programIds) || ! empty($classIds))) {
            $pdSelect = $this->safeCols([
                'id', 'detail_number', 'payment_form_id', 'training_program_id', 'training_class_id',
                'cls_code', 'program_code', 'program_name', 'category', 'payee_type',
                'pic_name', 'nik_or_acc_no', 'acc_name', 'bank_name', 'amount',
                'dpp_amount', 'ppn_amount', 'pph_amount', 'total_transfer',
                'payment_code', 'validation_status', 'transaction_date',
            ], $pdCols);

            $paymentDetails = PaymentDetail::query()
                ->select($pdSelect)
                ->with(['paymentForm:id,form_number,status'])
                ->where(function ($q) use ($programIds, $classIds) {
                    if (! empty($programIds)) {
                        $q->whereIn('training_program_id', $programIds);
                    }
                    if (! empty($classIds)) {
                        $q->orWhereIn('training_class_id', $classIds);
                    }
                })
                ->orderByDesc('id')
                ->get();
        }

        $transfers = ! empty($schemaMap['tna_budget_transfers'])
            ? TnaBudgetTransfer::with(['transferredBy:id,name,nik', 'approvedBy:id,name,nik'])
                ->where('tna_proposal_id', $tnaId)
                ->orderByDesc('id')
                ->get()
            : collect();

        $evalByClass = $evaluations->groupBy('training_class_id')->map(function ($rows) {
            return [
                'count' => $rows->count(),
                'avg_overall' => round((float) $rows->avg(fn ($r) => $r->overall_avg ?? collect([$r->instructor_rating, $r->material_rating, $r->facility_rating, $r->committee_rating ?? null])->filter()->avg()), 2),
                'avg_instructor' => round((float) $rows->avg(fn ($r) => $r->instructor_avg ?? $r->instructor_rating), 2),
                'avg_material' => round((float) $rows->avg(fn ($r) => $r->material_avg ?? $r->material_rating), 2),
                'avg_committee' => round((float) $rows->avg(fn ($r) => $r->committee_avg ?? $r->committee_rating ?? $r->facility_rating), 2),
                'feedbacks' => $rows->pluck('feedback_notes')->filter()->values()->take(5)->all(),
            ];
        });

        $evalScoreByEnrollment = [];
        foreach ($evaluations as $ev) {
            if ($ev->class_enrollment_id) {
                $evalScoreByEnrollment[$ev->class_enrollment_id] = $ev->overall_avg
                    ?? collect([$ev->instructor_rating, $ev->material_rating, $ev->facility_rating])->filter()->avg();
            }
        }

        $formattedParticipants = $enrollments->map(function ($e) use ($evalScoreByEnrollment) {
            return [
                'id' => $e->id,
                'training_class_id' => $e->training_class_id,
                'class_code' => $e->trainingClass?->class_code,
                'batch_name' => $e->trainingClass?->batch_name,
                'program_code' => $e->trainingClass?->program?->program_code,
                'program_title' => $e->trainingClass?->program?->title,
                'participant_code' => $e->participant_code ?? null,
                'nik' => $e->nik,
                'participant_name' => $e->participant_name,
                'department' => $e->department,
                'branch' => $e->branch,
                'position' => $e->position,
                'attendance_percentage' => $e->attendance_percentage !== null ? (float) $e->attendance_percentage : null,
                'pre_test_score' => $e->pre_test_score !== null ? (float) $e->pre_test_score : null,
                'post_test_score' => $e->post_test_score !== null ? (float) $e->post_test_score : null,
                'task_score' => $e->task_score !== null ? (float) $e->task_score : null,
                'final_score' => $e->final_score !== null ? (float) $e->final_score : null,
                'grade' => $e->grade,
                'completion_status' => $e->completion_status,
                'certificate_number' => $e->certificate_number ?? ($e->certificate_id ?? null),
                'certificate_issued_at' => $e->certificate_issued_at ? $e->certificate_issued_at->format('Y-m-d') : null,
                'eval_overall' => $evalScoreByEnrollment[$e->id] ?? null,
            ];
        })->values();

        $milestones = $this->buildActivityMilestones(
            $proposal,
            $transfers,
            $programs,
            $classes,
            $transactions
        );

        return response()->json([
            'proposal' => $proposal,
            'programs' => $programs,
            'classes' => $classes,
            'eval_by_class' => $evalByClass,
            'evaluations' => $evaluations,
            'participants' => $formattedParticipants,
            'transactions' => $transactions,
            'payment_details' => $paymentDetails,
            'budget_transfers' => $transfers,
            'milestones' => $milestones,
        ]);
    }

    /**
     * Batched flattened payload for Multi-Sheet Excel & Executive PDF Export.
     */
    public function exportData(Request $request): JsonResponse
    {
        $indexResponse = $this->index($request);
        $indexData = $indexResponse->getData(true);

        $onlyTnaId = $request->integer('tna_id') ?: null;
        $tree = $indexData['tree'] ?? [];
        if ($onlyTnaId) {
            $tree = array_values(array_filter($tree, fn ($t) => (int) $t['id'] === $onlyTnaId));
        }

        $tnaIds = array_column($tree, 'id');
        if (empty($tnaIds)) {
            return response()->json([
                'summary' => $this->emptySummary(),
                'tree' => [],
                'participants' => [],
                'evaluations' => [],
                'payments' => [],
                'budget_transfers' => [],
            ]);
        }

        $schemaMap = $this->loadSchemaMap();
        $enrollCols = $schemaMap['class_enrollments'] ?? [];
        $evalCols = $schemaMap['class_evaluations'] ?? [];
        $pdCols = $schemaMap['payment_details'] ?? [];
        $trxCols = $schemaMap['financial_transactions'] ?? [];

        $programIds = [];
        $classIds = [];
        $tnaCodeByProgram = [];
        $tnaCodeByClass = [];
        foreach ($tree as $t) {
            foreach ($t['programs'] ?? [] as $p) {
                $programIds[] = $p['id'];
                $tnaCodeByProgram[$p['id']] = $t['proposal_code'];
                foreach ($p['classes'] ?? [] as $c) {
                    $classIds[] = $c['id'];
                    $tnaCodeByClass[$c['id']] = $t['proposal_code'];
                }
            }
            foreach ($t['orphan_classes'] ?? [] as $oc) {
                $classIds[] = $oc['id'];
                $tnaCodeByClass[$oc['id']] = $t['proposal_code'];
            }
        }
        $programIds = array_values(array_unique($programIds));
        $classIds = array_values(array_unique($classIds));

        $participants = collect();
        if (! empty($classIds) && ! empty($enrollCols)) {
            $enrollSelect = $this->safeCols([
                'id', 'training_class_id', 'participant_code', 'nik', 'participant_name',
                'department', 'branch', 'position', 'attendance_percentage',
                'pre_test_score', 'post_test_score', 'task_score', 'final_score',
                'grade', 'completion_status', 'certificate_number', 'certificate_id', 'certificate_issued_at',
            ], $enrollCols);

            $participants = ClassEnrollment::query()
                ->select($enrollSelect)
                ->with(['trainingClass:id,class_code,batch_name,program_id', 'trainingClass.program:id,program_code,title,tna_proposal_id'])
                ->whereIn('training_class_id', $classIds)
                ->orderBy('training_class_id')
                ->orderBy('participant_name')
                ->get()
                ->map(fn ($e) => [
                    'tna_code' => $tnaCodeByClass[$e->training_class_id] ?? '-',
                    'program_code' => $e->trainingClass?->program?->program_code ?? '-',
                    'program_title' => $e->trainingClass?->program?->title ?? '-',
                    'class_code' => $e->trainingClass?->class_code ?? '-',
                    'batch_name' => $e->trainingClass?->batch_name ?? '-',
                    'nik' => $e->nik,
                    'participant_name' => $e->participant_name,
                    'department' => $e->department,
                    'branch' => $e->branch,
                    'position' => $e->position,
                    'attendance_percentage' => $e->attendance_percentage !== null ? (float) $e->attendance_percentage : null,
                    'pre_test_score' => $e->pre_test_score !== null ? (float) $e->pre_test_score : null,
                    'post_test_score' => $e->post_test_score !== null ? (float) $e->post_test_score : null,
                    'task_score' => $e->task_score !== null ? (float) $e->task_score : null,
                    'final_score' => $e->final_score !== null ? (float) $e->final_score : null,
                    'grade' => $e->grade,
                    'completion_status' => $e->completion_status,
                    'certificate_number' => $e->certificate_number ?? ($e->certificate_id ?? null),
                    'certificate_issued_at' => $e->certificate_issued_at ? $e->certificate_issued_at->format('Y-m-d') : null,
                ])
                ->values();
        }

        $evaluations = collect();
        if (! empty($classIds) && ! empty($evalCols)) {
            $evalSelect = $this->safeCols([
                'id', 'evaluation_code', 'training_class_id', 'class_enrollment_id',
                'instructor_rating', 'material_rating', 'facility_rating', 'committee_rating',
                'material_avg', 'instructor_avg', 'committee_avg', 'overall_avg',
                'feedback_notes', 'created_at',
            ], $evalCols);

            $evaluations = ClassEvaluation::query()
                ->select($evalSelect)
                ->with([
                    'trainingClass:id,class_code,batch_name,program_id',
                    'trainingClass.program:id,program_code,title',
                    'enrollment:id,nik,participant_name',
                ])
                ->whereIn('training_class_id', $classIds)
                ->orderBy('training_class_id')
                ->get()
                ->map(fn ($ev) => [
                    'tna_code' => $tnaCodeByClass[$ev->training_class_id] ?? '-',
                    'program_code' => $ev->trainingClass?->program?->program_code ?? '-',
                    'class_code' => $ev->trainingClass?->class_code ?? '-',
                    'batch_name' => $ev->trainingClass?->batch_name ?? '-',
                    'nik' => $ev->enrollment?->nik ?? '-',
                    'participant_name' => $ev->enrollment?->participant_name ?? '-',
                    'instructor_score' => $ev->instructor_avg ?? $ev->instructor_rating,
                    'material_score' => $ev->material_avg ?? $ev->material_rating,
                    'committee_score' => $ev->committee_avg ?? $ev->committee_rating ?? $ev->facility_rating,
                    'overall_score' => $ev->overall_avg ?? collect([$ev->instructor_rating, $ev->material_rating, $ev->facility_rating])->filter()->avg(),
                    'feedback_notes' => $ev->feedback_notes,
                    'submitted_at' => $ev->created_at ? $ev->created_at->format('Y-m-d') : null,
                ])
                ->values();
        }

        $payments = collect();
        if (! empty($pdCols) && (! empty($programIds) || ! empty($classIds))) {
            $pdSelect = $this->safeCols([
                'id', 'detail_number', 'payment_form_id', 'training_program_id', 'training_class_id',
                'cls_code', 'program_code', 'program_name', 'category', 'payee_type',
                'pic_name', 'nik_or_acc_no', 'acc_name', 'bank_name', 'amount',
                'dpp_amount', 'ppn_amount', 'pph_amount', 'total_transfer',
                'payment_code', 'validation_status', 'transaction_date',
            ], $pdCols);

            $payments = PaymentDetail::query()
                ->select($pdSelect)
                ->with(['paymentForm:id,form_number,status'])
                ->where(function ($q) use ($programIds, $classIds) {
                    if (! empty($programIds)) {
                        $q->whereIn('training_program_id', $programIds);
                    }
                    if (! empty($classIds)) {
                        $q->orWhereIn('training_class_id', $classIds);
                    }
                })
                ->orderByDesc('id')
                ->get()
                ->map(fn ($pd) => [
                    'tna_code' => $tnaCodeByClass[$pd->training_class_id] ?? ($tnaCodeByProgram[$pd->training_program_id] ?? '-'),
                    'detail_number' => $pd->detail_number,
                    'form_number' => $pd->paymentForm?->form_number ?? '-',
                    'form_status' => $pd->paymentForm?->status ?? '-',
                    'program_code' => $pd->program_code,
                    'program_name' => $pd->program_name,
                    'cls_code' => $pd->cls_code,
                    'category' => $pd->category,
                    'payee_type' => $pd->payee_type,
                    'pic_name' => $pd->pic_name,
                    'nik_or_acc_no' => $pd->nik_or_acc_no,
                    'acc_name' => $pd->acc_name,
                    'amount' => (float) $pd->amount,
                    'total_transfer' => (float) $pd->total_transfer,
                    'validation_status' => $pd->validation_status,
                    'transaction_date' => $pd->transaction_date ? $pd->transaction_date->format('Y-m-d') : null,
                ])
                ->values();
        } elseif (! empty($trxCols)) {
            $payments = FinancialTransaction::query()
                ->with(['trainingClass:id,class_code,batch_name,program_id', 'maker:id,name,nik'])
                ->where(function ($q) use ($tnaIds, $programIds, $classIds, $trxCols) {
                    $q->whereIn('tna_proposal_id', $tnaIds);
                    if (! empty($programIds) && isset($trxCols['training_program_id'])) {
                        $q->orWhereIn('training_program_id', $programIds);
                    }
                    if (! empty($classIds) && isset($trxCols['training_class_id'])) {
                        $q->orWhereIn('training_class_id', $classIds);
                    }
                })
                ->orderByDesc('id')
                ->get()
                ->map(fn ($trx) => [
                    'tna_code' => $tnaCodeByClass[$trx->training_class_id] ?? '-',
                    'detail_number' => $trx->trx_number,
                    'form_number' => '-',
                    'form_status' => $trx->status,
                    'program_code' => '-',
                    'program_name' => $trx->description,
                    'cls_code' => $trx->trainingClass?->class_code ?? '-',
                    'category' => $trx->category,
                    'payee_type' => '-',
                    'pic_name' => $trx->maker?->name ?? '-',
                    'nik_or_acc_no' => $trx->maker?->nik ?? '-',
                    'acc_name' => $trx->maker?->name ?? '-',
                    'amount' => (float) $trx->amount,
                    'total_transfer' => (float) $trx->amount,
                    'validation_status' => $trx->status,
                    'transaction_date' => $trx->created_at ? $trx->created_at->format('Y-m-d') : null,
                ])
                ->values();
        }

        $budgetTransfers = ! empty($schemaMap['tna_budget_transfers'])
            ? TnaBudgetTransfer::with(['transferredBy:id,name,nik', 'approvedBy:id,name,nik'])
                ->whereIn('tna_proposal_id', $tnaIds)
                ->orderByDesc('id')
                ->get()
                ->map(fn ($tr) => [
                    'id' => $tr->id,
                    'transfer_code' => $tr->transfer_code,
                    'tna_proposal_id' => $tr->tna_proposal_id,
                    'source_program_name' => $tr->source_program_name,
                    'destination_program_name' => $tr->destination_program_name,
                    'transfer_amount' => (float) $tr->transfer_amount,
                    'reason' => $tr->reason,
                    'approval_type' => $tr->approval_type,
                    'status' => $tr->status,
                    'memo_document_name' => $tr->memo_document_name,
                    'transferred_by_name' => $tr->transferredBy?->name ?? '-',
                    'approved_by_name' => $tr->approvedBy?->name ?? '-',
                    'transferred_at' => $tr->transferred_at ? $tr->transferred_at->format('Y-m-d H:i') : ($tr->created_at ? $tr->created_at->format('Y-m-d H:i') : null),
                ])
                ->values()
            : collect();

        return response()->json([
            'summary' => $this->computeSummaryFromTree($tree),
            'tree' => $tree,
            'participants' => $participants,
            'evaluations' => $evaluations,
            'payments' => $payments,
            'budget_transfers' => $budgetTransfers,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tree
     * @return array<string, mixed>
     */
    private function computeSummaryFromTree(array $tree): array
    {
        if (empty($tree)) {
            return $this->emptySummary();
        }

        $tnaRequested = 0.0;
        $tnaApproved = 0.0;
        $programsBudget = 0.0;
        $totalRealized = 0.0;
        $totalCommitted = 0.0;
        $tnaApprovedCount = 0;
        $programsCount = 0;
        $classesCount = 0;
        $sessionsCount = 0;
        $participantsCount = 0;
        $passedCount = 0;
        $certsCount = 0;
        $evalCount = 0;
        $preScores = [];
        $postScores = [];
        $finalScores = [];
        $evalAvgs = [];

        foreach ($tree as $t) {
            if (($t['status'] ?? '') === 'APPROVED') {
                $tnaApprovedCount++;
            }
            $tnaRequested += (float) ($t['total_budget_requested'] ?? 0);
            $tnaApproved += (float) ($t['total_budget_approved'] ?? 0);
            $programsBudget += (float) ($t['programs_budget_total'] ?? 0);
            $totalRealized += (float) ($t['realization_amount'] ?? 0);
            $totalCommitted += (float) ($t['committed_amount'] ?? 0);
            $programsCount += (int) ($t['programs_count'] ?? 0);
            $classesCount += (int) ($t['classes_count'] ?? 0);
            $sessionsCount += (int) ($t['sessions_count'] ?? 0);
            $participantsCount += (int) ($t['participants_count'] ?? 0);
            $passedCount += (int) ($t['passed_count'] ?? 0);
            $certsCount += (int) ($t['certificates_count'] ?? 0);
            $evalCount += (int) ($t['eval_count'] ?? 0);
            if (($t['avg_pre_test'] ?? null) !== null) {
                $preScores[] = (float) $t['avg_pre_test'];
            }
            if (($t['avg_post_test'] ?? null) !== null) {
                $postScores[] = (float) $t['avg_post_test'];
            }
            if (($t['avg_final_score'] ?? null) !== null) {
                $finalScores[] = (float) $t['avg_final_score'];
            }
            if (($t['avg_eval_overall'] ?? null) !== null) {
                $evalAvgs[] = (float) $t['avg_eval_overall'];
            }
        }

        $baseBudget = $tnaApproved > 0 ? $tnaApproved : $tnaRequested;

        return [
            'tna_count' => count($tree),
            'tna_approved_count' => $tnaApprovedCount,
            'tna_requested_budget' => $tnaRequested,
            'tna_approved_budget' => $tnaApproved,
            'programs_budget' => $programsBudget,
            'total_realized_amount' => $totalRealized,
            'total_committed_amount' => $totalCommitted,
            'remaining_budget' => $baseBudget - $totalRealized,
            'absorption_pct' => $baseBudget > 0 ? round(($totalRealized / $baseBudget) * 100, 1) : 0.0,
            'programs_count' => $programsCount,
            'classes_count' => $classesCount,
            'sessions_count' => $sessionsCount,
            'participants_count' => $participantsCount,
            'passed_count' => $passedCount,
            'pass_rate_pct' => $participantsCount > 0 ? round(($passedCount / $participantsCount) * 100, 1) : 0.0,
            'certificates_count' => $certsCount,
            'cert_rate_pct' => $passedCount > 0 ? round(($certsCount / $passedCount) * 100, 1) : ($participantsCount > 0 ? round(($certsCount / $participantsCount) * 100, 1) : 0.0),
            'avg_pre_test' => ! empty($preScores) ? round(array_sum($preScores) / count($preScores), 1) : null,
            'avg_post_test' => ! empty($postScores) ? round(array_sum($postScores) / count($postScores), 1) : null,
            'avg_final_score' => ! empty($finalScores) ? round(array_sum($finalScores) / count($finalScores), 1) : null,
            'eval_count' => $evalCount,
            'avg_eval_rating' => ! empty($evalAvgs) ? round(array_sum($evalAvgs) / count($evalAvgs), 2) : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tree
     * @return array<int, array<string, mixed>>
     */
    private function computeDivisionBreakdown(array $tree): array
    {
        $byDept = [];
        foreach ($tree as $t) {
            $dept = $t['department'] ?: 'Other';
            if (! isset($byDept[$dept])) {
                $byDept[$dept] = [
                    'department' => $dept,
                    'tna_count' => 0,
                    'programs_count' => 0,
                    'classes_count' => 0,
                    'participants_count' => 0,
                    'certificates_count' => 0,
                    'tna_budget' => 0.0,
                    'program_budget' => 0.0,
                    'realized_amount' => 0.0,
                ];
            }
            $byDept[$dept]['tna_count']++;
            $byDept[$dept]['programs_count'] += (int) ($t['programs_count'] ?? 0);
            $byDept[$dept]['classes_count'] += (int) ($t['classes_count'] ?? 0);
            $byDept[$dept]['participants_count'] += (int) ($t['participants_count'] ?? 0);
            $byDept[$dept]['certificates_count'] += (int) ($t['certificates_count'] ?? 0);
            $baseB = (float) ($t['total_budget_approved'] ?? 0) > 0 ? (float) $t['total_budget_approved'] : (float) ($t['total_budget_requested'] ?? 0);
            $byDept[$dept]['tna_budget'] += $baseB;
            $byDept[$dept]['program_budget'] += (float) ($t['programs_budget_total'] ?? 0);
            $byDept[$dept]['realized_amount'] += (float) ($t['realization_amount'] ?? 0);
        }

        usort($byDept, fn ($a, $b) => $b['tna_budget'] <=> $a['tna_budget']);

        return array_values($byDept);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(): array
    {
        return [
            'tna_count' => 0,
            'tna_approved_count' => 0,
            'tna_requested_budget' => 0.0,
            'tna_approved_budget' => 0.0,
            'programs_budget' => 0.0,
            'total_realized_amount' => 0.0,
            'total_committed_amount' => 0.0,
            'remaining_budget' => 0.0,
            'absorption_pct' => 0.0,
            'programs_count' => 0,
            'classes_count' => 0,
            'sessions_count' => 0,
            'participants_count' => 0,
            'passed_count' => 0,
            'pass_rate_pct' => 0.0,
            'certificates_count' => 0,
            'cert_rate_pct' => 0.0,
            'avg_pre_test' => null,
            'avg_post_test' => null,
            'avg_final_score' => null,
            'eval_count' => 0,
            'avg_eval_rating' => null,
        ];
    }

    /**
     * Build chronological activity milestones across TNA, budget transfers, programs, classes, and finance.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildActivityMilestones(
        TnaProposal $proposal,
        $budgetTransfers,
        $programs,
        $classes,
        $transactions
    ): array {
        $milestones = [];

        $picUserIds = [];
        foreach ($classes as $cls) {
            if (is_array($cls->pic_user_ids)) {
                foreach ($cls->pic_user_ids as $uid) {
                    $picUserIds[] = (int) $uid;
                }
            }
        }
        $picUserIds = array_values(array_unique(array_filter($picUserIds)));
        $picUsersById = ! empty($picUserIds)
            ? DB::table('users')->whereIn('id', $picUserIds)->pluck('name', 'id')->all()
            : [];

        $yearLabel = $proposal->fiscalYear?->year ?? $proposal->year ?? '-';
        $milestones[] = [
            'stage' => 'TNA',
            'code' => $proposal->proposal_code,
            'title_en' => "TNA Document Created ({$yearLabel})",
            'title_id' => "Dokumen TNA Dibuat (Tahun {$yearLabel})",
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
            $picNames = [];
            if (is_array($cls->pic_user_ids)) {
                foreach ($cls->pic_user_ids as $uid) {
                    if (isset($picUsersById[(int) $uid])) {
                        $picNames[] = $picUsersById[(int) $uid];
                    }
                }
            }
            $picLabel = ! empty($picNames) ? implode(', ', $picNames) : ($cls->pic_name ?: '-');
            $enrolledCount = (int) ($cls->enrollments_count ?? 0);

            $milestones[] = [
                'stage' => 'CLASS',
                'code' => $cls->class_code,
                'title_en' => "Training Class Opened: {$cls->batch_name}",
                'title_id' => "Kelas Pelatihan Dibuka: {$cls->batch_name}",
                'detail_en' => "Method: {$cls->method} • Enrolled: {$enrolledCount}/{$quotaEn} • Person in Charge: {$picLabel}",
                'detail_id' => "Metode: {$cls->method} • Peserta: {$enrolledCount}/{$quotaId} • Penanggung Jawab: {$picLabel}",
                'actor' => $cls->maker?->name ?? ($picLabel !== '-' ? $picLabel : 'Maker'),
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
