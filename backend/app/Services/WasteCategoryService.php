<?php

namespace App\Services;

use App\Models\WasteCategory;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class WasteCategoryService
{
    /**
     * @param  array{search?: string, is_recyclable?: bool|null, sort?: string, per_page?: int}  $filters
     */
    public function paginate(array $filters, bool $includeInactive = false): LengthAwarePaginator
    {
        $query = WasteCategory::query();

        if (! $includeInactive) {
            $query->active();
        }

        if ($search = $filters['search'] ?? null) {
            $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%"));
        }

        if (isset($filters['is_recyclable'])) {
            $query->where('is_recyclable', $filters['is_recyclable']);
        }

        $sort = $filters['sort'] ?? 'sort_order';
        $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id');

        return $query->paginate($filters['per_page'] ?? config('ecocycle.pagination.default_per_page'));
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): WasteCategory
    {
        $category = new WasteCategory($data);
        $category->slug = $this->uniqueSlug($data['name']);
        $category->save();

        return $category->refresh();
    }

    /** @param array<string, mixed> $data */
    public function update(WasteCategory $category, array $data): WasteCategory
    {
        $category->fill($data);

        if ($category->isDirty('name')) {
            $category->slug = $this->uniqueSlug($category->name, $category->id);
        }

        $category->save();

        return $category->refresh();
    }

    /** Soft delete, so future pickup and recycling records keep their category. */
    public function delete(WasteCategory $category): void
    {
        $category->delete();
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;

        for ($i = 2; WasteCategory::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
