<?php

namespace App\Services;

use App\Models\ClassEnrollment;
use App\Models\Competency;
use App\Models\EmployeeCompetency;
use App\Models\EmployeeCompetencyHistory;
use App\Models\Karyawan;
use App\Models\PositionCompetency;
use App\Models\TrainingProgram;
use Illuminate\Support\Collection;

class CompetencyAggregationService
{
    /**
     * Resolve Karyawan record from a ClassEnrollment (by NIK or linked user email).
     */
    public function resolveKaryawanFromEnrollment(ClassEnrollment $enrollment): ?Karyawan
    {
        if (! empty($enrollment->nik)) {
            $byNik = Karyawan::where('nik', trim((string) $enrollment->nik))->first();
            if ($byNik) {
                return $byNik;
            }
        }

        if (! empty($enrollment->user_id)) {
            $enrollment->loadMissing('user');
            $email = $enrollment->user?->email;
            if (! empty($email)) {
                return Karyawan::where('email', $email)->first();
            }
        }

        return null;
    }

    /**
     * Synchronize employee competencies when a participant completes & passes a training class.
     */
    public function syncFromEnrollment(ClassEnrollment $enrollment, ?int $actorUserId = null): int
    {
        if ($enrollment->completion_status !== 'PASSED') {
            return 0;
        }

        $enrollment->loadMissing('trainingClass.program');
        $class = $enrollment->trainingClass;
        $program = $class?->program;

        if (! $program || empty($program->competencies) || ! is_array($program->competencies)) {
            return 0;
        }

        $karyawan = $this->resolveKaryawanFromEnrollment($enrollment);
        if (! $karyawan) {
            return 0;
        }

        $compIds = collect($program->competencies)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        $compCodes = collect($program->competencies)->pluck('code')->filter()->all();
        $masterComps = Competency::where(function ($q) use ($compIds, $compCodes) {
            if (! empty($compIds)) {
                $q->whereIn('id', $compIds);
            }
            if (! empty($compCodes)) {
                $q->orWhereIn('code', $compCodes);
            }
        })->get();

        $byId = $masterComps->keyBy('id');
        $byCode = $masterComps->keyBy('code');

        $synced = 0;

        foreach ($program->competencies as $item) {
            if (! is_array($item)) {
                continue;
            }
            $comp = (! empty($item['id']) ? $byId->get((int) $item['id']) : null)
                ?? (! empty($item['code']) ? $byCode->get(trim((string) $item['code'])) : null);

            if (! $comp) {
                continue;
            }

            $alreadyLoggedForEnrollment = EmployeeCompetencyHistory::where('karyawan_id', $karyawan->karyawan_id)
                ->where('competency_id', $comp->id)
                ->where('class_enrollment_id', $enrollment->id)
                ->exists();

            if ($alreadyLoggedForEnrollment) {
                continue;
            }

            $programLevel = max(1, min(4, (int) ($item['level'] ?? $comp->level ?? 1)));
            $gainedWeight = round(max(1.0, min(100.0, (float) ($item['weight'] ?? 100))), 2);

            $existing = EmployeeCompetency::where('karyawan_id', $karyawan->karyawan_id)
                ->where('competency_id', $comp->id)
                ->first();

            $prevClearedLevel = (int) ($existing?->current_level ?? 0);
            $prevTargetLevel = (int) ($existing?->target_level ?? $prevClearedLevel);
            $prevWeight = (float) ($existing?->progress_weight ?? ($prevClearedLevel > 0 ? 100.0 : 0.0));
            $wasCleared = (bool) ($existing?->is_cleared ?? ($prevClearedLevel > 0 && $prevWeight >= 100.0));

            // Already cleared at or above this program's target level -> nothing more to accumulate
            if ($prevClearedLevel >= $programLevel && ($wasCleared || $prevTargetLevel <= $programLevel)) {
                continue;
            }

            $newTargetLevel = max($prevTargetLevel, $programLevel);

            // If starting a higher level after clearing a lower level, weight starts fresh toward the higher level
            $startingWeight = ($wasCleared && $prevTargetLevel < $newTargetLevel) ? 0.0 : $prevWeight;
            $newTotalWeight = min(100.0, round($startingWeight + $gainedWeight, 2));
            $isClearedNow = $newTotalWeight >= 100.0;
            $newClearedLevel = $isClearedNow ? max($prevClearedLevel, $newTargetLevel) : $prevClearedLevel;

            $statusNote = $isClearedNow
                ? "Lulus {$program->title} ({$class->class_code}) • +{$gainedWeight}% -> 100% CLEARED Lv.{$newTargetLevel}"
                : "Lulus {$program->title} ({$class->class_code}) • +{$gainedWeight}% -> Progres {$newTotalWeight}% (Target Lv.{$newTargetLevel})";

            EmployeeCompetency::updateOrCreate(
                [
                    'karyawan_id' => $karyawan->karyawan_id,
                    'competency_id' => $comp->id,
                ],
                [
                    'current_level' => $newClearedLevel,
                    'target_level' => $newTargetLevel,
                    'progress_weight' => $newTotalWeight,
                    'is_cleared' => $isClearedNow,
                    'source' => 'TRAINING',
                    'last_training_program_id' => $program->id,
                    'last_training_class_id' => $class->id,
                    'achieved_at' => now(),
                    'notes' => $statusNote,
                ]
            );

            EmployeeCompetencyHistory::create([
                'karyawan_id' => $karyawan->karyawan_id,
                'competency_id' => $comp->id,
                'previous_level' => $prevClearedLevel > 0 ? $prevClearedLevel : null,
                'new_level' => $newClearedLevel,
                'target_level' => $newTargetLevel,
                'weight_gained' => $gainedWeight,
                'total_weight_after' => $newTotalWeight,
                'source' => 'TRAINING',
                'training_program_id' => $program->id,
                'training_class_id' => $class->id,
                'class_enrollment_id' => $enrollment->id,
                'notes' => $statusNote,
                'recorded_by' => $actorUserId,
                'recorded_at' => now(),
            ]);

            $synced++;
        }

        return $synced;
    }

    /**
     * Backfill / synchronize all PASSED training enrollments for a given Karyawan.
     */
    public function syncAllPassedForKaryawan(Karyawan $karyawan, ?int $actorUserId = null): int
    {
        $userEmail = $karyawan->email;
        $enrollments = ClassEnrollment::with('trainingClass.program')
            ->where('completion_status', 'PASSED')
            ->where(function ($q) use ($karyawan, $userEmail) {
                if (! empty($karyawan->nik)) {
                    $q->where('nik', $karyawan->nik);
                }
                if (! empty($userEmail)) {
                    $q->orWhereHas('user', fn ($u) => $u->where('email', $userEmail));
                }
            })
            ->orderBy('id')
            ->get();

        $totalSynced = 0;
        foreach ($enrollments as $enrollment) {
            $totalSynced += $this->syncFromEnrollment($enrollment, $actorUserId);
        }

        return $totalSynced;
    }

    /**
     * Compute full aggregation matrix comparing Position Requirements vs Employee Actual Competencies.
     *
     * @return array<string, mixed>
     */
    public function buildAggregation(?string $jabatan = null, ?string $departemen = null, ?string $search = null): array
    {
        $karyawanQuery = Karyawan::where('is_active', true)->orderBy('nama');
        if (! empty($jabatan) && $jabatan !== 'ALL') {
            $karyawanQuery->where('jabatan', $jabatan);
        }
        if (! empty($departemen) && $departemen !== 'ALL') {
            $karyawanQuery->where('departemen', $departemen);
        }
        if (! empty($search)) {
            $s = trim($search);
            $karyawanQuery->where(function ($q) use ($s) {
                $q->where('nama', 'like', "%{$s}%")
                    ->orWhere('nik', 'like', "%{$s}%")
                    ->orWhere('jabatan', 'like', "%{$s}%")
                    ->orWhere('departemen', 'like', "%{$s}%");
            });
        }

        /** @var Collection<int, Karyawan> $karyawans */
        $karyawans = $karyawanQuery->get();

        $allPositionReqs = PositionCompetency::with('competency')
            ->get()
            ->filter(fn ($pc) => $pc->competency && $pc->competency->is_active)
            ->groupBy('jabatan');

        $allEmployeeComps = EmployeeCompetency::with(['competency', 'trainingProgram', 'trainingClass'])
            ->whereIn('karyawan_id', $karyawans->pluck('karyawan_id')->all())
            ->get()
            ->filter(fn ($ec) => $ec->competency !== null)
            ->groupBy('karyawan_id');

        // Pre-index Training Programs by competency_id to recommend gap-closing training
        $programs = TrainingProgram::whereNotNull('competencies')
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get(['id', 'program_code', 'title', 'category', 'competencies', 'status']);

        $programsByCompId = [];
        foreach ($programs as $prog) {
            if (! is_array($prog->competencies)) {
                continue;
            }
            foreach ($prog->competencies as $pc) {
                $cid = ! empty($pc['id']) ? (int) $pc['id'] : null;
                if ($cid) {
                    $programsByCompId[$cid][] = [
                        'id' => $prog->id,
                        'program_code' => $prog->program_code,
                        'title' => $prog->title,
                        'status' => $prog->status,
                        'program_level' => (int) ($pc['level'] ?? 1),
                        'weight' => round(max(1.0, min(100.0, (float) ($pc['weight'] ?? 100))), 2),
                    ];
                }
            }
        }

        $employeeAggregations = [];
        $gapCountsByComp = [];
        $totalRequiredPairs = 0;
        $totalMetPairs = 0;
        $totalGapPairs = 0;
        $readyCount = 0;
        $needsDevCount = 0;
        $mappedEmployees = 0;
        $readinessSum = 0;

        foreach ($karyawans as $k) {
            $roleReqs = $allPositionReqs->get($k->jabatan, collect())->values();
            $empComps = $allEmployeeComps->get($k->karyawan_id, collect());
            $actualByCompId = $empComps->keyBy('competency_id');

            $items = [];
            $metCount = 0;
            $belowCount = 0;
            $missingCount = 0;
            $fulfillmentSum = 0.0;

            foreach ($roleReqs as $req) {
                $comp = $req->competency;
                $actual = $actualByCompId->get($comp->id);
                $reqLevel = (int) $req->required_level;
                $actLevel = $actual ? (int) $actual->current_level : 0;
                $progTargetLevel = $actual ? (int) ($actual->target_level ?? $actLevel) : 0;
                $progWeight = $actual ? (float) ($actual->progress_weight ?? ($actLevel > 0 ? 100.0 : 0.0)) : 0.0;
                $isCleared = $actual ? (bool) ($actual->is_cleared ?? ($actLevel > 0 && $progWeight >= 100.0)) : false;
                $gap = $actLevel - $reqLevel;

                if ($actLevel >= $reqLevel) {
                    $itemFulfillmentPct = 100.0;
                } elseif ($progTargetLevel >= $reqLevel && ! $isCleared) {
                    $itemFulfillmentPct = min(100.0, max(0.0, round($progWeight, 1)));
                } elseif ($actLevel > 0) {
                    $partialFrac = (! $isCleared && $progTargetLevel > $actLevel) ? ($progWeight / 100.0) : 0.0;
                    $itemFulfillmentPct = min(99.9, round((($actLevel + $partialFrac) / max(1, $reqLevel)) * 100.0, 1));
                } elseif ($progWeight > 0) {
                    $itemFulfillmentPct = min(99.9, round(($progWeight / max(1, $reqLevel)), 1));
                } else {
                    $itemFulfillmentPct = 0.0;
                }
                $fulfillmentSum += $itemFulfillmentPct;

                if (! $actual || ($actLevel === 0 && $progWeight <= 0)) {
                    $status = 'MISSING';
                    $missingCount++;
                } elseif ($actLevel < $reqLevel) {
                    $status = 'BELOW_LEVEL';
                    $belowCount++;
                } else {
                    $status = 'MET';
                    $metCount++;
                }

                if ($status !== 'MET') {
                    if (! isset($gapCountsByComp[$comp->id])) {
                        $gapCountsByComp[$comp->id] = [
                            'competency_id' => $comp->id,
                            'code' => $comp->code,
                            'name' => $comp->name,
                            'cluster' => $comp->cluster,
                            'missing_count' => 0,
                            'below_level_count' => 0,
                            'total_gap_employees' => 0,
                        ];
                    }
                    $gapCountsByComp[$comp->id]['total_gap_employees']++;
                    if ($status === 'MISSING') {
                        $gapCountsByComp[$comp->id]['missing_count']++;
                    } else {
                        $gapCountsByComp[$comp->id]['below_level_count']++;
                    }
                }

                $items[] = [
                    'competency_id' => $comp->id,
                    'code' => $comp->code,
                    'name' => $comp->name,
                    'cluster' => $comp->cluster,
                    'is_mandatory' => (bool) $req->is_mandatory,
                    'required_level' => $reqLevel,
                    'required_level_label' => Competency::resolveLevelLabel($reqLevel),
                    'actual_level' => $actLevel,
                    'actual_level_label' => $actLevel > 0 ? Competency::resolveLevelLabel($actLevel) : 'Belum Dimiliki',
                    'target_level' => $progTargetLevel,
                    'progress_weight' => $progWeight,
                    'is_cleared' => $isCleared,
                    'fulfillment_pct' => $itemFulfillmentPct,
                    'gap' => $gap,
                    'status' => $status,
                    'source' => $actual?->source,
                    'achieved_at' => $actual?->achieved_at?->toIso8601String(),
                    'last_program_title' => $actual?->trainingProgram?->title,
                    'last_class_code' => $actual?->trainingClass?->class_code,
                    'recommended_programs' => $status !== 'MET' ? ($programsByCompId[$comp->id] ?? []) : [],
                ];
            }

            $requiredCompIds = $roleReqs->pluck('competency_id')->all();
            $extraItems = $empComps
                ->filter(fn ($ec) => ! in_array($ec->competency_id, $requiredCompIds, true))
                ->values()
                ->map(fn ($ec) => [
                    'competency_id' => $ec->competency_id,
                    'code' => $ec->competency?->code,
                    'name' => $ec->competency?->name,
                    'cluster' => $ec->competency?->cluster,
                    'actual_level' => (int) $ec->current_level,
                    'actual_level_label' => (int) $ec->current_level > 0 ? Competency::resolveLevelLabel((int) $ec->current_level) : 'Dalam Progres',
                    'target_level' => (int) ($ec->target_level ?? $ec->current_level),
                    'progress_weight' => (float) ($ec->progress_weight ?? ((int) $ec->current_level > 0 ? 100.0 : 0.0)),
                    'is_cleared' => (bool) ($ec->is_cleared ?? ((int) $ec->current_level > 0)),
                    'source' => $ec->source,
                    'achieved_at' => $ec->achieved_at?->toIso8601String(),
                ])
                ->all();

            $reqCount = $roleReqs->count();
            $readinessPct = $reqCount > 0 ? round(($metCount / $reqCount) * 100, 1) : null;
            $avgCompProgressPct = $reqCount > 0 ? round($fulfillmentSum / $reqCount, 1) : null;

            if ($reqCount === 0) {
                $overallStatus = 'UNMAPPED_ROLE';
            } elseif ($metCount === $reqCount) {
                $overallStatus = 'READY';
                $readyCount++;
                $mappedEmployees++;
                $readinessSum += $readinessPct;
            } else {
                $overallStatus = 'NEEDS_DEVELOPMENT';
                $needsDevCount++;
                $mappedEmployees++;
                $readinessSum += $readinessPct;
            }

            $totalRequiredPairs += $reqCount;
            $totalMetPairs += $metCount;
            $totalGapPairs += ($belowCount + $missingCount);

            $employeeAggregations[] = [
                'karyawan_id' => $k->karyawan_id,
                'nik' => $k->nik,
                'nama' => $k->nama,
                'departemen' => $k->departemen,
                'jabatan' => $k->jabatan,
                'kantor_cabang' => $k->kantor_cabang,
                'required_count' => $reqCount,
                'met_count' => $metCount,
                'below_level_count' => $belowCount,
                'missing_count' => $missingCount,
                'gap_count' => $belowCount + $missingCount,
                'extra_count' => count($extraItems),
                'total_actual_count' => $empComps->count(),
                'readiness_pct' => $readinessPct,
                'avg_competency_progress_pct' => $avgCompProgressPct,
                'overall_status' => $overallStatus,
                'items' => $items,
                'extra_items' => $extraItems,
            ];
        }

        // Sort: NEEDS_DEVELOPMENT first (highest gap count first), then READY, then UNMAPPED_ROLE
        usort($employeeAggregations, function ($a, $b) {
            $order = ['NEEDS_DEVELOPMENT' => 0, 'READY' => 1, 'UNMAPPED_ROLE' => 2];
            $oa = $order[$a['overall_status']] ?? 9;
            $ob = $order[$b['overall_status']] ?? 9;
            if ($oa !== $ob) {
                return $oa <=> $ob;
            }
            if ($a['gap_count'] !== $b['gap_count']) {
                return $b['gap_count'] <=> $a['gap_count'];
            }

            return strcmp((string) $a['nama'], (string) $b['nama']);
        });

        // Position-level aggregation summaries
        $positionSummaries = collect($employeeAggregations)
            ->groupBy('jabatan')
            ->map(function (Collection $group, string $posName) use ($allPositionReqs) {
                $reqs = $allPositionReqs->get($posName, collect());
                $mapped = $group->filter(fn ($e) => $e['readiness_pct'] !== null);
                $avgReadiness = $mapped->isNotEmpty() ? round((float) $mapped->avg('readiness_pct'), 1) : null;

                return [
                    'jabatan' => $posName,
                    'employee_count' => $group->count(),
                    'required_count' => $reqs->count(),
                    'required_competencies' => $reqs->map(fn ($r) => [
                        'id' => $r->competency_id,
                        'code' => $r->competency?->code,
                        'name' => $r->competency?->name,
                        'required_level' => $r->required_level,
                        'required_level_label' => Competency::resolveLevelLabel((int) $r->required_level),
                        'is_mandatory' => (bool) $r->is_mandatory,
                    ])->values()->all(),
                    'avg_readiness_pct' => $avgReadiness,
                    'ready_employees' => $group->where('overall_status', 'READY')->count(),
                    'total_gaps' => (int) $group->sum('gap_count'),
                ];
            })
            ->sortByDesc('required_count')
            ->values()
            ->all();

        $topGapCompetencies = collect($gapCountsByComp)
            ->sortByDesc('total_gap_employees')
            ->values()
            ->all();

        $distinctAllJabatan = Karyawan::where('is_active', true)->distinct()->orderBy('jabatan')->pluck('jabatan')->filter()->values();
        $mappedPositionsCount = $distinctAllJabatan->filter(fn ($j) => $allPositionReqs->has($j))->count();

        return [
            'kpis' => [
                'total_employees' => $karyawans->count(),
                'mapped_employees' => $mappedEmployees,
                'ready_employees' => $readyCount,
                'needs_development_employees' => $needsDevCount,
                'total_positions' => $distinctAllJabatan->count(),
                'mapped_positions' => $mappedPositionsCount,
                'total_active_competencies' => Competency::where('is_active', true)->count(),
                'avg_readiness_pct' => $mappedEmployees > 0 ? round($readinessSum / $mappedEmployees, 1) : 0,
                'total_required_pairs' => $totalRequiredPairs,
                'total_met_pairs' => $totalMetPairs,
                'total_gap_pairs' => $totalGapPairs,
            ],
            'employee_aggregations' => $employeeAggregations,
            'position_summaries' => $positionSummaries,
            'top_gap_competencies' => $topGapCompetencies,
        ];
    }
}
