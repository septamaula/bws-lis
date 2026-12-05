<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\EvaluationCategory;
use App\Models\EvaluationQuestion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EvaluationMasterApiController extends Controller
{
    public function indexCategories(): JsonResponse
    {
        $categories = EvaluationCategory::withCount('questions')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'categories' => $categories,
            'stats' => [
                'total' => $categories->count(),
                'active' => $categories->where('is_active', true)->count(),
            ],
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:40|unique:evaluation_categories,code',
            'name_en' => 'required|string|max:120',
            'name_id' => 'required|string|max:120',
            'color_tone' => 'nullable|in:blue,amber,purple,emerald,rose',
            'sort_order' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]);

        $category = EvaluationCategory::create([
            'code' => strtoupper(trim($validated['code'])),
            'name_en' => $validated['name_en'],
            'name_id' => $validated['name_id'],
            'color_tone' => $validated['color_tone'] ?? 'blue',
            'sort_order' => $validated['sort_order'] ?? (EvaluationCategory::max('sort_order') + 1),
            'is_active' => $validated['is_active'] ?? true,
        ]);

        AuditLog::record('CREATE_EVALUATION_CATEGORY', $category, null, $category->toArray());

        return response()->json([
            'message' => 'Kategori evaluasi berhasil ditambahkan.',
            'category' => $category->loadCount('questions'),
        ], 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = EvaluationCategory::findOrFail($id);

        $validated = $request->validate([
            'code' => 'required|string|max:40|unique:evaluation_categories,code,'.$category->id,
            'name_en' => 'required|string|max:120',
            'name_id' => 'required|string|max:120',
            'color_tone' => 'nullable|in:blue,amber,purple,emerald,rose',
            'sort_order' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]);

        $old = $category->toArray();
        $category->update([
            'code' => strtoupper(trim($validated['code'])),
            'name_en' => $validated['name_en'],
            'name_id' => $validated['name_id'],
            'color_tone' => $validated['color_tone'] ?? $category->color_tone,
            'sort_order' => $validated['sort_order'] ?? $category->sort_order,
            'is_active' => $validated['is_active'] ?? $category->is_active,
        ]);

        AuditLog::record('UPDATE_EVALUATION_CATEGORY', $category, $old, $category->toArray());

        return response()->json([
            'message' => 'Kategori evaluasi berhasil diperbarui.',
            'category' => $category->fresh()->loadCount('questions'),
        ]);
    }

    public function destroyCategory(int $id): JsonResponse
    {
        $category = EvaluationCategory::withCount('questions')->findOrFail($id);
        if ($category->questions_count > 0) {
            return response()->json([
                'message' => 'Kategori evaluasi masih memiliki pertanyaan aktif. Hapus atau pindahkan pertanyaannya terlebih dahulu.',
            ], 422);
        }

        AuditLog::record('DELETE_EVALUATION_CATEGORY', $category, $category->toArray(), null);
        $category->delete();

        return response()->json([
            'message' => 'Kategori evaluasi berhasil dihapus.',
        ]);
    }

    public function indexQuestions(Request $request): JsonResponse
    {
        $query = EvaluationQuestion::with('category')
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($request->filled('evaluation_category_id')) {
            $query->where('evaluation_category_id', $request->evaluation_category_id);
        }

        $questions = $query->get();
        $categories = EvaluationCategory::orderBy('sort_order')->orderBy('id')->get();

        return response()->json([
            'questions' => $questions,
            'categories' => $categories,
            'stats' => [
                'total' => $questions->count(),
                'active' => $questions->where('is_active', true)->count(),
            ],
        ]);
    }

    public function storeQuestion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'evaluation_category_id' => 'required|exists:evaluation_categories,id',
            'code' => 'required|string|max:40|unique:evaluation_questions,code',
            'question_en' => 'required|string',
            'question_id' => 'required|string',
            'sort_order' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]);

        $question = EvaluationQuestion::create([
            'evaluation_category_id' => $validated['evaluation_category_id'],
            'code' => strtoupper(trim($validated['code'])),
            'question_en' => $validated['question_en'],
            'question_id' => $validated['question_id'],
            'sort_order' => $validated['sort_order'] ?? (EvaluationQuestion::max('sort_order') + 1),
            'is_active' => $validated['is_active'] ?? true,
        ]);

        AuditLog::record('CREATE_EVALUATION_QUESTION', $question, null, $question->toArray());

        return response()->json([
            'message' => 'Pertanyaan evaluasi berhasil ditambahkan.',
            'question' => $question->load('category'),
        ], 201);
    }

    public function updateQuestion(Request $request, int $id): JsonResponse
    {
        $question = EvaluationQuestion::findOrFail($id);

        $validated = $request->validate([
            'evaluation_category_id' => 'required|exists:evaluation_categories,id',
            'code' => 'required|string|max:40|unique:evaluation_questions,code,'.$question->id,
            'question_en' => 'required|string',
            'question_id' => 'required|string',
            'sort_order' => 'nullable|integer|min:1',
            'is_active' => 'boolean',
        ]);

        $old = $question->toArray();
        $question->update([
            'evaluation_category_id' => $validated['evaluation_category_id'],
            'code' => strtoupper(trim($validated['code'])),
            'question_en' => $validated['question_en'],
            'question_id' => $validated['question_id'],
            'sort_order' => $validated['sort_order'] ?? $question->sort_order,
            'is_active' => $validated['is_active'] ?? $question->is_active,
        ]);

        AuditLog::record('UPDATE_EVALUATION_QUESTION', $question, $old, $question->toArray());

        return response()->json([
            'message' => 'Pertanyaan evaluasi berhasil diperbarui.',
            'question' => $question->fresh()->load('category'),
        ]);
    }

    public function destroyQuestion(int $id): JsonResponse
    {
        $question = EvaluationQuestion::findOrFail($id);
        AuditLog::record('DELETE_EVALUATION_QUESTION', $question, $question->toArray(), null);
        $question->delete();

        return response()->json([
            'message' => 'Pertanyaan evaluasi berhasil dihapus.',
        ]);
    }
}
