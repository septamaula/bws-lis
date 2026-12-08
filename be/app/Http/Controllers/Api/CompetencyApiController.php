<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Competency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CompetencyApiController extends Controller
{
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
}
