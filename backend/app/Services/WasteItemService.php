<?php

namespace App\Services;

use App\Enums\CatalogStatus;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/** Waste items within categories: public lists and admin management. */
class WasteItemService
{
    public const IMAGE_DIR = 'waste-items';

    public function __construct(private readonly PublicImageStorage $images) {}

    /**
     * Active items in active categories. Pass $category to list one category's items.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginatePublic(array $filters, ?WasteCategory $category = null): LengthAwarePaginator
    {
        $query = WasteItem::query()->publiclyVisible()->with('category');

        if ($category) {
            $query->where('waste_category_id', $category->id);
        } elseif ($slug = $filters['category'] ?? null) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $slug));
        }

        $this->applyFilters($query, $filters);

        return $query->paginate($this->perPage($filters));
    }

    /** @param array<string, mixed> $filters */
    public function paginateManaged(array $filters): LengthAwarePaginator
    {
        $query = WasteItem::query()->with(['category' => fn ($q) => $q->withTrashed()]);

        match ($filters['status'] ?? null) {
            'active', 'inactive' => $query->where('status', $filters['status']),
            'archived' => $query->onlyTrashed(),
            'all' => $query->withTrashed(),
            default => null,
        };

        if ($categoryId = $filters['waste_category_id'] ?? null) {
            $query->where('waste_category_id', $categoryId);
        } elseif ($slug = $filters['category'] ?? null) {
            $query->whereHas('category', fn ($q) => $q->withTrashed()->where('slug', $slug));
        }

        $this->applyFilters($query, $filters);

        return $query->paginate($this->perPage($filters));
    }

    public function findPublic(int $id): ?WasteItem
    {
        return WasteItem::query()->publiclyVisible()->with('category')->find($id);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?UploadedFile $image = null): WasteItem
    {
        return $this->images->replace($image, false, null, self::IMAGE_DIR, function (?string $path) use ($data) {
            $item = new WasteItem($this->attributes($data));
            $item->slug = filled($data['slug'] ?? null) ? $data['slug'] : $this->uniqueSlug($data['name'], (int) $data['waste_category_id']);
            $item->forceFill([
                'status' => $data['status'] ?? CatalogStatus::Active->value,
                'image_path' => $path,
            ])->save();

            return $item->refresh()->load('category');
        });
    }

    /** @param array<string, mixed> $data */
    public function update(WasteItem $item, array $data, ?UploadedFile $image = null, bool $removeImage = false): WasteItem
    {
        return $this->images->replace($image, $removeImage, $item->image_path, self::IMAGE_DIR,
            function (?string $path) use ($item, $data, $removeImage) {
                $item->fill($this->attributes($data));

                if (filled($data['slug'] ?? null)) {
                    $item->slug = $data['slug'];
                }
                if (isset($data['status'])) {
                    $item->forceFill(['status' => $data['status']]);
                }
                if ($path !== null || $removeImage) {
                    $item->forceFill(['image_path' => $path]);
                }

                $item->save();

                return $item->refresh()->load('category');
            });
    }

    public function setStatus(WasteItem $item, CatalogStatus $status): WasteItem
    {
        $item->forceFill(['status' => $status])->save();

        return $item->refresh()->load('category');
    }

    /** Soft delete: past transactions keep pointing at the item. */
    public function archive(WasteItem $item): void
    {
        if (! $item->trashed()) {
            $item->delete();
        }
    }

    public function restore(WasteItem $item): WasteItem
    {
        $item->restore();

        return $item->refresh()->load(['category' => fn ($q) => $q->withTrashed()]);
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters): void
    {
        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('description', 'like', $like));
        }

        if (isset($filters['is_recyclable'])) {
            $query->where('is_recyclable', filter_var($filters['is_recyclable'], FILTER_VALIDATE_BOOLEAN));
        }

        $sort = $filters['sort'] ?? 'name';
        $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id');
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        return (int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip((new WasteItem)->getFillable()));
    }

    /** "PET bottles" -> pet-bottles; if taken, plastic-pet-bottles; then -2, -3... */
    private function uniqueSlug(string $name, int $categoryId): string
    {
        $base = Str::slug($name) ?: 'item';
        $taken = fn (string $slug) => WasteItem::withTrashed()->where('slug', $slug)->exists();

        if (! $taken($base)) {
            return $base;
        }

        $categorySlug = WasteCategory::withTrashed()->whereKey($categoryId)->value('slug');
        $base = $categorySlug ? "{$categorySlug}-{$base}" : $base;
        $slug = $base;

        for ($i = 2; $taken($slug); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
