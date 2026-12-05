<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ClassSession;
use App\Models\TrainingMaterial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TrainingMaterialApiController extends Controller
{
    /**
     * GET /api/training-materials
     */
    public function index(Request $request): JsonResponse
    {
        $query = TrainingMaterial::with('facilitators')->orderBy('code');

        if ($request->has('is_active') && $request->is_active !== '') {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('search')) {
            $s = '%'.trim((string) $request->input('search')).'%';
            $query->where(function ($q) use ($s) {
                $q->where('code', 'like', $s)
                    ->orWhere('name', 'like', $s)
                    ->orWhereHas('facilitators', function ($fq) use ($s) {
                        $fq->where('name', 'like', $s);
                    });
            });
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, TrainingMaterial> $materials */
        $materials = $query->get();

        // Precompute facilitator frequency per material from class_sessions
        $frequencyRows = ClassSession::query()
            ->select('training_material_id', 'topic', 'trainer_name', DB::raw('COUNT(*) as total'))
            ->whereNotNull('trainer_name')
            ->where('trainer_name', '!=', '')
            ->groupBy('training_material_id', 'topic', 'trainer_name')
            ->orderByDesc('total')
            ->get();

        $materialsWithDefaults = $materials->map(function ($material) use ($frequencyRows) {
            $defaultFacilitator = $this->resolveDefaultFacilitator($material, $frequencyRows);

            return array_merge($material->toArray(), [
                'default_facilitator' => $defaultFacilitator,
            ]);
        });

        return response()->json([
            'materials' => $materialsWithDefaults,
            'stats' => [
                'total' => $materials->count(),
                'active' => $materials->where('is_active', true)->count(),
                'inactive' => $materials->where('is_active', false)->count(),
            ],
        ]);
    }

    /**
     * POST /api/training-materials
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'nullable|string|max:50|unique:training_materials,code',
            'name' => 'required|string|max:255',
            'is_active' => 'nullable|boolean',
            'facilitator_ids' => 'nullable|array',
            'facilitator_ids.*' => 'integer|exists:facilitators,id',
        ]);

        if (empty($validated['code'])) {
            $count = TrainingMaterial::withTrashed()->count() + 1;
            $code = 'MAT-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT);
            while (TrainingMaterial::withTrashed()->where('code', $code)->exists()) {
                $count++;
                $code = 'MAT-'.str_pad((string) $count, 3, '0', STR_PAD_LEFT);
            }
            $validated['code'] = $code;
        }

        $material = TrainingMaterial::create([
            'code' => $validated['code'],
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        if (! empty($validated['facilitator_ids'])) {
            $material->facilitators()->sync($validated['facilitator_ids']);
        }

        $material->load('facilitators');

        AuditLog::record('CREATE_TRAINING_MATERIAL', $material, null, $material->toArray());

        return response()->json([
            'message' => 'Materi pelatihan berhasil ditambahkan ke Master Data.',
            'material' => array_merge($material->toArray(), [
                'default_facilitator' => $material->facilitators->first()?->name ?? '',
            ]),
        ], 201);
    }

    /**
     * GET /api/training-materials/{id}
     */
    public function show(int $id): JsonResponse
    {
        $material = TrainingMaterial::with('facilitators')->findOrFail($id);

        return response()->json([
            'material' => array_merge($material->toArray(), [
                'default_facilitator' => $this->resolveDefaultFacilitator($material),
            ]),
        ]);
    }

    /**
     * PUT /api/training-materials/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $material = TrainingMaterial::findOrFail($id);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('training_materials', 'code')->ignore($material->id)],
            'name' => 'required|string|max:255',
            'is_active' => 'nullable|boolean',
            'facilitator_ids' => 'nullable|array',
            'facilitator_ids.*' => 'integer|exists:facilitators,id',
        ]);

        $old = $material->load('facilitators')->toArray();

        $material->update([
            'code' => $validated['code'],
            'name' => $validated['name'],
            'is_active' => $validated['is_active'] ?? $material->is_active,
        ]);

        if (array_key_exists('facilitator_ids', $validated)) {
            $material->facilitators()->sync($validated['facilitator_ids'] ?? []);
        }

        $material->load('facilitators');

        AuditLog::record('UPDATE_TRAINING_MATERIAL', $material, $old, $material->toArray());

        return response()->json([
            'message' => 'Data master materi berhasil diperbarui.',
            'material' => array_merge($material->toArray(), [
                'default_facilitator' => $this->resolveDefaultFacilitator($material),
            ]),
        ]);
    }

    /**
     * DELETE /api/training-materials/{id}
     */
    public function destroy(int $id): JsonResponse
    {
        $material = TrainingMaterial::findOrFail($id);
        $old = $material->toArray();
        $material->delete();

        AuditLog::record('DELETE_TRAINING_MATERIAL', $material, $old, null);

        return response()->json([
            'message' => 'Data master materi berhasil dihapus.',
        ]);
    }

    /**
     * Determine the most frequent facilitator for a material from class history,
     * falling back to the first facilitator assigned in master data.
     */
    private function resolveDefaultFacilitator(TrainingMaterial $material, ?Collection $preloadedRows = null): string
    {
        $rows = $preloadedRows ?? ClassSession::query()
            ->select('training_material_id', 'topic', 'trainer_name', DB::raw('COUNT(*) as total'))
            ->where(function ($q) use ($material) {
                $q->where('training_material_id', $material->id)
                    ->orWhere('topic', $material->name);
            })
            ->whereNotNull('trainer_name')
            ->where('trainer_name', '!=', '')
            ->groupBy('training_material_id', 'topic', 'trainer_name')
            ->orderByDesc('total')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            if ((int) $row->training_material_id === (int) $material->id || strcasecmp((string) $row->topic, $material->name) === 0) {
                $name = (string) $row->trainer_name;
                $counts[$name] = ($counts[$name] ?? 0) + (int) $row->total;
            }
        }

        if (! empty($counts)) {
            arsort($counts);
            $topTrainer = array_key_first($counts);
            if ($topTrainer !== null && $topTrainer !== '') {
                return $topTrainer;
            }
        }

        return $material->facilitators->first()?->name ?? '';
    }
}
