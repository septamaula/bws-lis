<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\MainCategory;
use App\Models\SubCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CategoryApiController extends Controller
{
    /**
     * Get list of all Categories with their sub-categories count.
     */
    public function indexCategories(Request $request): JsonResponse
    {
        $query = Category::with('mainCategoryRef')->withCount('subCategories')->orderBy('sort_order')->orderBy('id');

        if ($request->boolean('with_subs')) {
            $query->with(['subCategories' => function ($q) {
                $q->orderBy('sort_order')->orderBy('id');
            }]);
        }

        if ($request->boolean('active_only')) {
            $query->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('main_category_id')
                        ->orWhereHas('mainCategoryRef', fn ($m) => $m->where('is_active', true));
                });
        }

        if ($request->filled('main_category_id') && $request->input('main_category_id') !== 'ALL') {
            $query->where('main_category_id', (int) $request->input('main_category_id'));
        } elseif ($request->filled('main_category') && $request->input('main_category') !== 'ALL') {
            $query->where('main_category', $request->input('main_category'));
        }

        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('main_category', 'like', "%{$q}%")
                    ->orWhere('description', 'like', "%{$q}%");
            });
        }

        $categories = $query->get();

        return response()->json([
            'categories' => $categories,
            'total' => $categories->count(),
        ]);
    }

    /**
     * Store new Category.
     */
    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:categories,code'],
            'main_category_id' => ['nullable', 'exists:main_categories,id'],
            'main_category' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        [$mainId, $mainName] = $this->resolveMainCategory(
            $validated['main_category_id'] ?? null,
            $validated['main_category'] ?? null
        );

        $category = Category::create([
            'code' => strtoupper($validated['code']),
            'main_category_id' => $mainId,
            'main_category' => $mainName,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'icon' => $validated['icon'] ?? 'Building2',
            'color' => $validated['color'] ?? '#0067AC',
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? (Category::max('sort_order') + 1),
        ]);

        AuditLog::record('CATEGORY_CREATED', $category, null, $category->toArray());

        return response()->json([
            'message' => "Kategori '{$category->name}' berhasil dibuat.",
            'category' => $category->load('mainCategoryRef')->loadCount('subCategories'),
        ], 201);
    }

    /**
     * Show Category with its Sub-Categories.
     */
    public function showCategory(int $id): JsonResponse
    {
        $category = Category::with(['subCategories' => function ($q) {
            $q->orderBy('sort_order');
        }])->findOrFail($id);

        return response()->json([
            'category' => $category,
        ]);
    }

    /**
     * Update Category.
     */
    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:categories,code,'.$category->id],
            'main_category_id' => ['nullable', 'exists:main_categories,id'],
            'main_category' => ['nullable', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'icon' => ['nullable', 'string', 'max:50'],
            'color' => ['nullable', 'string', 'max:20'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $hasMainInput = array_key_exists('main_category_id', $validated) || array_key_exists('main_category', $validated);
        [$mainId, $mainName] = $hasMainInput
            ? $this->resolveMainCategory($validated['main_category_id'] ?? null, $validated['main_category'] ?? null)
            : [$category->main_category_id, $category->main_category];

        $old = $category->toArray();
        $category->update([
            'code' => strtoupper($validated['code']),
            'main_category_id' => $mainId,
            'main_category' => $mainName,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? $category->description,
            'icon' => $validated['icon'] ?? $category->icon,
            'color' => $validated['color'] ?? $category->color,
            'is_active' => $validated['is_active'] ?? $category->is_active,
            'sort_order' => $validated['sort_order'] ?? $category->sort_order,
        ]);

        AuditLog::record('CATEGORY_UPDATED', $category, $old, $category->fresh()->toArray());

        return response()->json([
            'message' => "Kategori '{$category->name}' berhasil diperbarui.",
            'category' => $category->load('mainCategoryRef')->loadCount('subCategories'),
        ]);
    }

    private function resolveMainCategory(?int $mainId, ?string $mainName): array
    {
        if ($mainId) {
            $main = MainCategory::find($mainId);
            if ($main) {
                return [$main->id, $main->name];
            }
        }

        $cleanName = $mainName !== null ? trim($mainName) : '';
        if ($cleanName !== '') {
            $matched = MainCategory::where('name', $cleanName)->first();
            return [$matched?->id, $matched?->name ?? $cleanName];
        }

        return [null, null];
    }

    /**
     * Toggle active/inactive status of a Category.
     */
    public function toggleCategoryStatus(int $id): JsonResponse
    {
        $category = Category::findOrFail($id);
        $oldActive = (bool) $category->is_active;
        $category->is_active = ! $oldActive;
        $category->save();

        AuditLog::record(
            'CATEGORY_STATUS_TOGGLED',
            $category,
            ['is_active' => $oldActive],
            ['is_active' => $category->is_active]
        );

        $statusLabel = $category->is_active ? 'Aktif' : 'Non-Aktif';

        return response()->json([
            'message' => "Status kategori '{$category->name}' berhasil diubah menjadi {$statusLabel}.",
            'category' => $category->load('mainCategoryRef')->loadCount('subCategories'),
        ]);
    }

    // =========================================================================
    // MASTER MAIN CATEGORIES CRUD (Kategori Induk Utama, e.g. IT, Operasional)
    // =========================================================================

    public function indexMainCategories(Request $request): JsonResponse
    {
        $query = MainCategory::withCount('categories')->orderBy('sort_order')->orderBy('id');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")
                    ->orWhere('code', 'like', "%{$q}%")
                    ->orWhere('description', 'like', "%{$q}%");
            });
        }

        $mainCategories = $query->get();

        return response()->json([
            'main_categories' => $mainCategories,
            'total' => $mainCategories->count(),
        ]);
    }

    public function storeMainCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:main_categories,code'],
            'name' => ['required', 'string', 'max:100', 'unique:main_categories,name'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $main = MainCategory::create([
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? ((MainCategory::max('sort_order') ?? 0) + 1),
        ]);

        AuditLog::record('MAIN_CATEGORY_CREATED', $main, null, $main->toArray());

        return response()->json([
            'message' => "Main Category '{$main->name}' berhasil ditambahkan.",
            'main_category' => $main->loadCount('categories'),
        ], 201);
    }

    public function updateMainCategory(Request $request, int $id): JsonResponse
    {
        $main = MainCategory::findOrFail($id);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:main_categories,code,'.$main->id],
            'name' => ['required', 'string', 'max:100', 'unique:main_categories,name,'.$main->id],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $old = $main->toArray();
        $newName = trim($validated['name']);
        $main->update([
            'code' => strtoupper(trim($validated['code'])),
            'name' => $newName,
            'description' => $validated['description'] ?? $main->description,
            'is_active' => $validated['is_active'] ?? $main->is_active,
            'sort_order' => $validated['sort_order'] ?? $main->sort_order,
        ]);

        // Keep denormalized categories.main_category string synchronized
        Category::where('main_category_id', $main->id)->update(['main_category' => $main->name]);

        AuditLog::record('MAIN_CATEGORY_UPDATED', $main, $old, $main->fresh()->toArray());

        return response()->json([
            'message' => "Main Category '{$main->name}' berhasil diperbarui.",
            'main_category' => $main->loadCount('categories'),
        ]);
    }

    public function toggleMainCategoryStatus(int $id): JsonResponse
    {
        $main = MainCategory::findOrFail($id);
        $oldActive = (bool) $main->is_active;
        $main->is_active = ! $oldActive;
        $main->save();

        AuditLog::record(
            'MAIN_CATEGORY_STATUS_TOGGLED',
            $main,
            ['is_active' => $oldActive],
            ['is_active' => $main->is_active]
        );

        $statusLabel = $main->is_active ? 'Aktif' : 'Non-Aktif';

        return response()->json([
            'message' => "Status Main Category '{$main->name}' berhasil diubah menjadi {$statusLabel}.",
            'main_category' => $main->loadCount('categories'),
        ]);
    }

    public function destroyMainCategory(int $id): JsonResponse
    {
        $main = MainCategory::findOrFail($id);
        $usedCount = $main->categories()->count();
        if ($usedCount > 0) {
            return response()->json([
                'message' => "Main Category '{$main->name}' masih digunakan oleh {$usedCount} kategori pelatihan. Pindahkan atau hapus kategori terkait terlebih dahulu.",
            ], 422);
        }

        $old = $main->toArray();
        $name = $main->name;
        $main->delete();

        AuditLog::record('MAIN_CATEGORY_DELETED', $main, $old, null);

        return response()->json([
            'message' => "Main Category '{$name}' berhasil dihapus.",
        ]);
    }

    /**
     * Soft delete Category.
     */
    public function destroyCategory(int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        $subCount = $category->subCategories()->count();
        if ($subCount > 0) {
            $category->subCategories()->delete();
        }

        $old = $category->toArray();
        $category->delete();

        AuditLog::record('CATEGORY_DELETED', $category, $old, ['subs_deleted' => $subCount]);

        return response()->json([
            'message' => "Kategori '{$category->name}' dan seluruh sub-kategori terkait berhasil dihapus.",
        ]);
    }

    // =========================================================================
    // SUB-CATEGORIES CRUD (didalam sub ada categorynya)
    // =========================================================================

    /**
     * Get list of Sub-Categories with their parent Category.
     */
    public function indexSubCategories(Request $request): JsonResponse
    {
        $query = SubCategory::with('category')->orderBy('category_id')->orderBy('sort_order');

        if ($request->filled('category_id') && $request->input('category_id') !== 'ALL') {
            $query->where('category_id', $request->input('category_id'));
        }

        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'ilike', "%{$q}%")
                    ->orWhere('code', 'ilike', "%{$q}%")
                    ->orWhere('target_competency', 'ilike', "%{$q}%")
                    ->orWhereHas('category', function ($catQ) use ($q) {
                        $catQ->where('name', 'ilike', "%{$q}%");
                    });
            });
        }

        $subCategories = $query->get();

        return response()->json([
            'subCategories' => $subCategories,
            'total' => $subCategories->count(),
        ]);
    }

    /**
     * Store new Sub-Category.
     */
    public function storeSubCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'code' => ['required', 'string', 'max:50', 'unique:sub_categories,code'],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'target_competency' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $subCategory = SubCategory::create([
            'category_id' => $validated['category_id'],
            'code' => strtoupper($validated['code']),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'target_competency' => $validated['target_competency'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? (SubCategory::where('category_id', $validated['category_id'])->max('sort_order') + 1),
        ]);

        AuditLog::record('SUB_CATEGORY_CREATED', $subCategory, null, $subCategory->toArray());

        return response()->json([
            'message' => "Sub-Kategori '{$subCategory->name}' berhasil ditambahkan ke Kategori.",
            'subCategory' => $subCategory->load('category'),
        ], 201);
    }

    /**
     * Show Sub-Category with parent Category.
     */
    public function showSubCategory(int $id): JsonResponse
    {
        $subCategory = SubCategory::with('category')->findOrFail($id);

        return response()->json([
            'subCategory' => $subCategory,
        ]);
    }

    /**
     * Update Sub-Category.
     */
    public function updateSubCategory(Request $request, int $id): JsonResponse
    {
        $subCategory = SubCategory::findOrFail($id);

        $validated = $request->validate([
            'category_id' => ['required', 'exists:categories,id'],
            'code' => ['required', 'string', 'max:50', 'unique:sub_categories,code,'.$subCategory->id],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'target_competency' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $old = $subCategory->toArray();
        $subCategory->update([
            'category_id' => $validated['category_id'],
            'code' => strtoupper($validated['code']),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? $subCategory->description,
            'target_competency' => $validated['target_competency'] ?? $subCategory->target_competency,
            'is_active' => $validated['is_active'] ?? $subCategory->is_active,
            'sort_order' => $validated['sort_order'] ?? $subCategory->sort_order,
        ]);

        AuditLog::record('SUB_CATEGORY_UPDATED', $subCategory, $old, $subCategory->fresh()->toArray());

        return response()->json([
            'message' => "Sub-Kategori '{$subCategory->name}' berhasil diperbarui.",
            'subCategory' => $subCategory->load('category'),
        ]);
    }

    /**
     * Soft delete Sub-Category.
     */
    public function destroySubCategory(int $id): JsonResponse
    {
        $subCategory = SubCategory::findOrFail($id);
        $old = $subCategory->toArray();
        $name = $subCategory->name;
        $subCategory->delete();

        AuditLog::record('SUB_CATEGORY_DELETED', $subCategory, $old, null);

        return response()->json([
            'message' => "Sub-Kategori '{$name}' berhasil dihapus.",
        ]);
    }
}
