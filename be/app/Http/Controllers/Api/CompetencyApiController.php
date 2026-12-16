<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ClassEnrollment;
use App\Models\Competency;
use App\Models\EmployeeCompetency;
use App\Models\EmployeeCompetencyHistory;
use App\Models\Karyawan;
use App\Models\PositionCompetency;
use App\Services\CompetencyAggregationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CompetencyApiController extends Controller
{
    public function __construct(private readonly CompetencyAggregationService $aggregation) {}
    /**
     * GET /api/competencies
     */
    public function index(Request $request): JsonResponse
    {
        $query = Competency::orderBy('level')->orderBy('code');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        } elseif ($request->has('is_active') && $request->is_active !== '') {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('level') && $request->level !== 'ALL') {
            $query->where('level', (int) $request->level);
        }

        if ($request->filled('cluster') && $request->cluster !== 'ALL') {
            $query->where('cluster', $request->cluster);
        }

        if ($request->filled('search')) {
            $s = '%'.trim($request->search).'%';
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', $s)
                    ->orWhere('code', 'like', $s)
                    ->orWhere('cluster', 'like', $s)
                    ->orWhere('level_label', 'like', $s)
                    ->orWhere('description', 'like', $s);
            });
        }

        $competencies = $query->get();

        $allCount = Competency::count();
        $activeCount = Competency::where('is_active', true)->count();

        return response()->json([
            'competencies' => $competencies,
            'levels' => collect(Competency::LEVEL_LABELS)->map(fn ($label, $lvl) => [
                'level' => $lvl,
                'label' => $label,
            ])->values(),
            'stats' => [
                'total' => $allCount,
                'active' => $activeCount,
                'inactive' => max(0, $allCount - $activeCount),
            ],
        ]);
    }

    /**
     * POST /api/competencies
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('competencies', 'code')->whereNull('deleted_at'),
            ],
            'name' => 'required|string|max:180',
            'level' => 'required|integer|min:1|max:4',
            'level_label' => 'nullable|string|max:80',
            'cluster' => 'nullable|string|max:120',
            'description' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        $level = (int) $validated['level'];
        $competency = Competency::create([
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'level' => $level,
            'level_label' => ! empty($validated['level_label'])
                ? trim($validated['level_label'])
                : Competency::resolveLevelLabel($level),
            'cluster' => ! empty($validated['cluster']) ? trim($validated['cluster']) : null,
            'description' => $validated['description'] ?? null,
            'is_active' => $request->boolean('is_active', true),
        ]);

        AuditLog::record('CREATE_COMPETENCY', $competency, null, $competency->toArray());

        return response()->json([
            'message' => "Kompetensi '{$competency->name}' ({$competency->level_label}) berhasil ditambahkan.",
            'competency' => $competency,
        ], 201);
    }

    /**
     * PUT /api/competencies/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $competency = Competency::findOrFail($id);
        $oldValues = $competency->toArray();

        $validated = $request->validate([
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                Rule::unique('competencies', 'code')->ignore($competency->id)->whereNull('deleted_at'),
            ],
            'name' => 'sometimes|required|string|max:180',
            'level' => 'sometimes|required|integer|min:1|max:4',
            'level_label' => 'nullable|string|max:80',
            'cluster' => 'nullable|string|max:120',
            'description' => 'nullable|string',
            'is_active' => 'nullable|boolean',
        ]);

        if (isset($validated['code'])) {
            $competency->code = strtoupper(trim($validated['code']));
        }
        if (isset($validated['name'])) {
            $competency->name = trim($validated['name']);
        }
        if (isset($validated['level'])) {
            $competency->level = (int) $validated['level'];
            $competency->level_label = ! empty($validated['level_label'])
                ? trim($validated['level_label'])
                : Competency::resolveLevelLabel($competency->level);
        } elseif (array_key_exists('level_label', $validated) && ! empty($validated['level_label'])) {
            $competency->level_label = trim($validated['level_label']);
        }
        if (array_key_exists('cluster', $validated)) {
            $competency->cluster = ! empty($validated['cluster']) ? trim($validated['cluster']) : null;
        }
        if (array_key_exists('description', $validated)) {
            $competency->description = $validated['description'];
        }
        if ($request->has('is_active')) {
            $competency->is_active = $request->boolean('is_active');
        }

        $competency->save();

        AuditLog::record('UPDATE_COMPETENCY', $competency, $oldValues, $competency->fresh()->toArray());

        return response()->json([
            'message' => "Kompetensi '{$competency->name}' berhasil diperbarui.",
            'competency' => $competency->fresh(),
        ]);
    }

    /**
     * PATCH /api/competencies/{id}/toggle-status
     */
    public function toggleStatus(int $id): JsonResponse
    {
        $competency = Competency::findOrFail($id);
        $oldValues = $competency->toArray();
        $competency->is_active = ! $competency->is_active;
        $competency->save();

        AuditLog::record('TOGGLE_COMPETENCY_STATUS', $competency, $oldValues, $competency->fresh()->toArray());

        $statusLabel = $competency->is_active ? 'Aktif' : 'Tidak Aktif';

        return response()->json([
            'message' => "Status kompetensi '{$competency->name}' diubah menjadi {$statusLabel}.",
            'competency' => $competency->fresh(),
        ]);
    }

    /**
     * DELETE /api/competencies/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        $competency = Competency::findOrFail($id);
        $oldValues = $competency->toArray();
        $name = $competency->name;
        $competency->delete();

        AuditLog::record('DELETE_COMPETENCY', $competency, $oldValues, null);

        return response()->json([
            'message' => "Kompetensi '{$name}' berhasil dihapus.",
        ]);
    }

    /**
     * GET /api/competencies/dashboard
     * Agregasi menyeluruh: Standar Jabatan (A,B,C,D) vs Kompetensi Aktual Karyawan -> Gap Analysis
     */
    public function dashboard(Request $request): JsonResponse
    {
        $jabatan = $request->input('jabatan');
        $departemen = $request->input('departemen');
        $search = $request->input('search');

        $aggregation = $this->aggregation->buildAggregation($jabatan, $departemen, $search);

        $jabatans = Karyawan::where('is_active', true)->distinct()->orderBy('jabatan')->pluck('jabatan')->filter()->values();
        $departemens = Karyawan::where('is_active', true)->distinct()->orderBy('departemen')->pluck('departemen')->filter()->values();

        return response()->json(array_merge($aggregation, [
            'filters' => [
                'jabatans' => $jabatans,
                'departemens' => $departemens,
            ],
        ]));
    }

    /**
     * GET /api/competencies/dictionary
     * Kamus Kompetensi per Jabatan (Position Competency Profiles)
     */
    public function dictionary(Request $request): JsonResponse
    {
        $employeeCountsByJabatan = Karyawan::where('is_active', true)
            ->selectRaw('jabatan, count(*) as total')
            ->groupBy('jabatan')
            ->pluck('total', 'jabatan');

        $allJabatan = Karyawan::where('is_active', true)
            ->distinct()
            ->orderBy('jabatan')
            ->pluck('jabatan')
            ->merge(PositionCompetency::distinct()->pluck('jabatan'))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $mappings = PositionCompetency::with('competency')
            ->orderBy('jabatan')
            ->orderBy('competency_id')
            ->get()
            ->groupBy('jabatan');

        $positions = $allJabatan->map(function (string $jab) use ($mappings, $employeeCountsByJabatan) {
            $items = $mappings->get($jab, collect())->values()->map(fn ($m) => [
                'id' => $m->id,
                'jabatan' => $m->jabatan,
                'competency_id' => $m->competency_id,
                'code' => $m->competency?->code,
                'name' => $m->competency?->name,
                'cluster' => $m->competency?->cluster,
                'is_active' => $m->competency?->is_active ?? true,
                'required_level' => (int) $m->required_level,
                'required_level_label' => Competency::resolveLevelLabel((int) $m->required_level),
                'is_mandatory' => (bool) $m->is_mandatory,
                'notes' => $m->notes,
            ])->all();

            return [
                'jabatan' => $jab,
                'employee_count' => (int) ($employeeCountsByJabatan[$jab] ?? 0),
                'competency_count' => count($items),
                'items' => $items,
            ];
        })->values();

        return response()->json([
            'positions' => $positions,
            'active_competencies' => Competency::where('is_active', true)->orderBy('level')->orderBy('code')->get(),
            'stats' => [
                'total_positions' => $positions->count(),
                'mapped_positions' => $positions->where('competency_count', '>', 0)->count(),
                'total_mappings' => PositionCompetency::count(),
            ],
        ]);
    }

    /**
     * POST /api/competencies/dictionary
     * Menambahkan atau memperbarui 1 standar kompetensi untuk jabatan tertentu
     */
    public function upsertDictionary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jabatan' => 'required|string|max:120',
            'competency_id' => 'required|exists:competencies,id',
            'required_level' => 'required|integer|min:1|max:4',
            'is_mandatory' => 'nullable|boolean',
            'notes' => 'nullable|string',
        ]);

        $jabatan = trim($validated['jabatan']);
        $mapping = PositionCompetency::updateOrCreate(
            [
                'jabatan' => $jabatan,
                'competency_id' => (int) $validated['competency_id'],
            ],
            [
                'required_level' => (int) $validated['required_level'],
                'is_mandatory' => $request->boolean('is_mandatory', true),
                'notes' => $validated['notes'] ?? null,
            ]
        );

        AuditLog::record('UPSERT_POSITION_COMPETENCY', $mapping, null, $mapping->toArray());

        return response()->json([
            'message' => "Standar kompetensi untuk jabatan '{$jabatan}' berhasil disimpan.",
            'mapping' => $mapping->load('competency'),
        ]);
    }

    /**
     * PUT /api/competencies/dictionary/sync-position
     * Menyimpan seluruh daftar kompetensi wajib (A, B, C, D...) untuk satu Jabatan sekaligus
     */
    public function syncPositionDictionary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'jabatan' => 'required|string|max:120',
            'items' => 'nullable|array',
            'items.*.competency_id' => 'required|exists:competencies,id',
            'items.*.required_level' => 'required|integer|min:1|max:4',
            'items.*.is_mandatory' => 'nullable|boolean',
            'items.*.notes' => 'nullable|string',
        ]);

        $jabatan = trim($validated['jabatan']);
        $items = collect($validated['items'] ?? [])
            ->unique('competency_id')
            ->values();

        DB::transaction(function () use ($jabatan, $items) {
            PositionCompetency::where('jabatan', $jabatan)->delete();
            foreach ($items as $item) {
                PositionCompetency::create([
                    'jabatan' => $jabatan,
                    'competency_id' => (int) $item['competency_id'],
                    'required_level' => (int) $item['required_level'],
                    'is_mandatory' => (bool) ($item['is_mandatory'] ?? true),
                    'notes' => $item['notes'] ?? null,
                ]);
            }
        });

        AuditLog::record('SYNC_POSITION_COMPETENCY_DICTIONARY', new PositionCompetency(['jabatan' => $jabatan]), null, [
            'jabatan' => $jabatan,
            'competency_count' => $items->count(),
        ]);

        return response()->json([
            'message' => "Kamus kompetensi jabatan '{$jabatan}' berhasil diperbarui ({$items->count()} kompetensi).",
        ]);
    }

    /**
     * DELETE /api/competencies/dictionary/{id}
     */
    public function destroyDictionaryItem(int $id): JsonResponse
    {
        $mapping = PositionCompetency::findOrFail($id);
        $old = $mapping->toArray();
        $mapping->delete();

        AuditLog::record('DELETE_POSITION_COMPETENCY', $mapping, $old, null);

        return response()->json([
            'message' => 'Kompetensi berhasil dihapus dari standar jabatan.',
        ]);
    }

    /**
     * GET /api/competencies/employees
     * Daftar karyawan beserta ringkasan kompetensi aktual & status pemenuhan terhadap jabatannya
     */
    public function employeeIndex(Request $request): JsonResponse
    {
        $aggregation = $this->aggregation->buildAggregation(
            $request->input('jabatan'),
            $request->input('departemen'),
            $request->input('search')
        );

        $enrollmentsCountByNik = ClassEnrollment::selectRaw('nik, count(*) as total_classes, sum(case when completion_status = "PASSED" then 1 else 0 end) as passed_classes')
            ->whereNotNull('nik')
            ->groupBy('nik')
            ->get()
            ->keyBy('nik');

        $employees = collect($aggregation['employee_aggregations'])->map(function ($emp) use ($enrollmentsCountByNik) {
            $ec = $enrollmentsCountByNik->get($emp['nik']);
            $emp['training_classes_count'] = (int) ($ec?->total_classes ?? 0);
            $emp['passed_classes_count'] = (int) ($ec?->passed_classes ?? 0);

            return $emp;
        })->values();

        return response()->json([
            'employees' => $employees,
            'kpis' => $aggregation['kpis'],
        ]);
    }

    /**
     * GET /api/competencies/employees/{karyawanId}
     * Rincian profil kompetensi 1 karyawan: Target Jabatan vs Aktual + Riwayat Pelatihan + Riwayat Update Kompetensi
     */
    public function employeeShow(int $karyawanId): JsonResponse
    {
        $karyawan = Karyawan::with('user')->findOrFail($karyawanId);

        $agg = $this->aggregation->buildAggregation(null, null, null);
        $empAggregation = collect($agg['employee_aggregations'])->firstWhere('karyawan_id', $karyawan->karyawan_id);

        $actualCompetencies = EmployeeCompetency::with(['competency', 'trainingProgram', 'trainingClass'])
            ->where('karyawan_id', $karyawan->karyawan_id)
            ->orderByDesc('achieved_at')
            ->orderBy('competency_id')
            ->get();

        $trainingHistory = ClassEnrollment::with(['trainingClass.program'])
            ->where(function ($q) use ($karyawan) {
                $q->where('nik', $karyawan->nik);
                if ($karyawan->user?->id) {
                    $q->orWhere('user_id', $karyawan->user->id);
                }
            })
            ->orderByDesc('id')
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'training_class_id' => $e->training_class_id,
                'class_code' => $e->trainingClass?->class_code,
                'batch_name' => $e->trainingClass?->batch_name,
                'program_id' => $e->trainingClass?->program?->id,
                'program_code' => $e->trainingClass?->program?->program_code,
                'program_title' => $e->trainingClass?->program?->title,
                'program_competencies' => $e->trainingClass?->program?->competencies ?? [],
                'start_date' => $e->trainingClass?->start_date?->toDateString(),
                'end_date' => $e->trainingClass?->end_date?->toDateString(),
                'attendance_percentage' => $e->attendance_percentage !== null ? (float) $e->attendance_percentage : null,
                'pre_test_score' => $e->pre_test_score !== null ? (float) $e->pre_test_score : null,
                'post_test_score' => $e->post_test_score !== null ? (float) $e->post_test_score : null,
                'final_score' => $e->final_score !== null ? (float) $e->final_score : null,
                'grade' => $e->grade,
                'completion_status' => $e->completion_status ?: 'ENROLLED',
                'certificate_number' => $e->certificate_number,
            ]);

        $competencyHistories = EmployeeCompetencyHistory::with(['competency', 'trainingProgram', 'trainingClass', 'recorder'])
            ->where('karyawan_id', $karyawan->karyawan_id)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'competency_id' => $h->competency_id,
                'competency_code' => $h->competency?->code,
                'competency_name' => $h->competency?->name,
                'previous_level' => $h->previous_level,
                'previous_level_label' => $h->previous_level ? Competency::resolveLevelLabel((int) $h->previous_level) : 'Belum Dimiliki',
                'new_level' => $h->new_level,
                'new_level_label' => $h->new_level > 0 ? Competency::resolveLevelLabel((int) $h->new_level) : 'Dalam Progres',
                'target_level' => $h->target_level ?? $h->new_level,
                'weight_gained' => (float) ($h->weight_gained ?? 0),
                'total_weight_after' => $h->total_weight_after !== null ? (float) $h->total_weight_after : 100.0,
                'source' => $h->source,
                'program_title' => $h->trainingProgram?->title,
                'class_code' => $h->trainingClass?->class_code,
                'notes' => $h->notes,
                'recorded_by_name' => $h->recorder?->name ?? 'Sistem',
                'recorded_at' => $h->recorded_at?->toIso8601String(),
            ]);

        return response()->json([
            'karyawan' => $karyawan,
            'aggregation' => $empAggregation,
            'actual_competencies' => $actualCompetencies,
            'training_history' => $trainingHistory,
            'competency_histories' => $competencyHistories,
            'active_competencies' => Competency::where('is_active', true)->orderBy('level')->orderBy('code')->get(),
        ]);
    }

    /**
     * POST /api/competencies/employees/{karyawanId}
     * Menambah / mengupdate kompetensi aktual milik karyawan + mencatat riwayat perubahan
     */
    public function upsertEmployeeCompetency(Request $request, int $karyawanId): JsonResponse
    {
        $karyawan = Karyawan::findOrFail($karyawanId);

        $validated = $request->validate([
            'competency_id' => 'required|exists:competencies,id',
            'current_level' => 'required|integer|min:1|max:4',
            'progress_weight' => 'nullable|numeric|min:1|max:100',
            'source' => 'nullable|string|in:MANUAL,ASSESSMENT,TRAINING,CERTIFICATION',
            'notes' => 'nullable|string',
        ]);

        $competencyId = (int) $validated['competency_id'];
        $targetLevel = (int) $validated['current_level'];
        $progressWeight = round(max(1.0, min(100.0, (float) ($validated['progress_weight'] ?? 100))), 2);
        $isCleared = $progressWeight >= 100.0;
        $source = $validated['source'] ?? 'MANUAL';

        $existing = EmployeeCompetency::where('karyawan_id', $karyawan->karyawan_id)
            ->where('competency_id', $competencyId)
            ->first();
        $prevLevel = $existing?->current_level;
        $savedClearedLevel = $isCleared ? $targetLevel : (int) ($prevLevel ?? 0);

        $empComp = EmployeeCompetency::updateOrCreate(
            [
                'karyawan_id' => $karyawan->karyawan_id,
                'competency_id' => $competencyId,
            ],
            [
                'current_level' => $savedClearedLevel,
                'target_level' => $targetLevel,
                'progress_weight' => $progressWeight,
                'is_cleared' => $isCleared,
                'source' => $source,
                'achieved_at' => now(),
                'notes' => $validated['notes'] ?? null,
            ]
        );

        EmployeeCompetencyHistory::create([
            'karyawan_id' => $karyawan->karyawan_id,
            'competency_id' => $competencyId,
            'previous_level' => $prevLevel,
            'new_level' => $savedClearedLevel,
            'target_level' => $targetLevel,
            'weight_gained' => $progressWeight,
            'total_weight_after' => $progressWeight,
            'source' => $source,
            'notes' => $validated['notes'] ?? ($isCleared ? "Penetapan kompetensi Lv.{$targetLevel} (100% Cleared)." : "Pembaruan progres kompetensi Lv.{$targetLevel} ({$progressWeight}%)."),
            'recorded_by' => $request->user()?->id,
            'recorded_at' => now(),
        ]);

        AuditLog::record('UPSERT_EMPLOYEE_COMPETENCY', $empComp, $existing?->toArray(), $empComp->fresh()->toArray());

        return response()->json([
            'message' => "Kompetensi untuk {$karyawan->nama} berhasil diperbarui.",
            'employee_competency' => $empComp->load('competency'),
        ]);
    }

    /**
     * DELETE /api/competencies/employees/{karyawanId}/items/{id}
     */
    public function destroyEmployeeCompetency(int $karyawanId, int $id): JsonResponse
    {
        $item = EmployeeCompetency::where('karyawan_id', $karyawanId)->findOrFail($id);
        $old = $item->toArray();
        $item->delete();

        AuditLog::record('DELETE_EMPLOYEE_COMPETENCY', $item, $old, null);

        return response()->json([
            'message' => 'Kompetensi karyawan berhasil dihapus.',
        ]);
    }

    /**
     * POST /api/competencies/employees/{karyawanId}/sync-training
     * Sinkronisasi kompetensi karyawan dari seluruh kelas yang berstatus PASSED
     */
    public function syncEmployeeTraining(Request $request, int $karyawanId): JsonResponse
    {
        $karyawan = Karyawan::findOrFail($karyawanId);
        $synced = $this->aggregation->syncAllPassedForKaryawan($karyawan, $request->user()?->id);

        return response()->json([
            'message' => $synced > 0
                ? "{$synced} kompetensi berhasil diperbarui dari riwayat pelatihan lulus milik {$karyawan->nama}."
                : "Seluruh kompetensi dari riwayat pelatihan lulus milik {$karyawan->nama} sudah sinkron.",
            'synced_count' => $synced,
        ]);
    }

    /**
     * POST /api/competencies/sync-all-passed
     * Sinkronisasi massal seluruh peserta PASSED di semua kelas ke profil kompetensi karyawan
     */
    public function syncAllPassed(Request $request): JsonResponse
    {
        $passedEnrollments = ClassEnrollment::with('trainingClass.program')
            ->where('completion_status', 'PASSED')
            ->get();

        $totalSynced = 0;
        foreach ($passedEnrollments as $enrollment) {
            $totalSynced += $this->aggregation->syncFromEnrollment($enrollment, $request->user()?->id);
        }

        return response()->json([
            'message' => "Sinkronisasi selesai: {$totalSynced} pembaruan kompetensi dari {$passedEnrollments->count()} kelulusan kelas.",
            'synced_count' => $totalSynced,
        ]);
    }
}
