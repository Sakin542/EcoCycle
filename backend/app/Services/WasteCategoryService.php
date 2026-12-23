<?php

namespace App\Services;

use App\Enums\CatalogStatus;
use App\Enums\Recyclability;
use App\Models\WasteCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Waste categories: the public catalogue (active only) and admin management.
 * Categories are never hard deleted through the API: "delete" archives (soft
 * delete), so waste reports, smart bins and transactions keep their category.
 */
class WasteCategoryService
{
    public const IMAGE_DIR = 'waste-categories';

    public function __construct(private readonly PublicImageStorage $images) {}

    /** @param array<string, mixed> $filters */
    public function paginatePublic(array $filters): LengthAwarePaginator
    {
        $query = WasteCategory::query()->active()->withCount(['activeItems as items_count']);

        $this->applyFilters($query, $filters, publicOnly: true);

        return $query->paginate($this->perPage($filters));
    }

    /** @param array<string, mixed> $filters */
    public function paginateManaged(array $filters): LengthAwarePaginator
    {
        $query = WasteCategory::query()->withCount(['wasteItems as items_count', 'activeItems as active_items_count']);

        match ($filters['status'] ?? null) {
            'active', 'inactive' => $query->where('status', $filters['status']),
            'archived' => $query->onlyTrashed(),
            'all' => $query->withTrashed(),
            default => null, // active + inactive, archived hidden
        };

        $this->applyFilters($query, $filters, publicOnly: false);

        return $query->paginate($this->perPage($filters));
    }

    /** An active category by slug, with its active item count; null if hidden or missing. */
    public function findPublic(string $slug): ?WasteCategory
    {
        return WasteCategory::query()->active()->where('slug', $slug)
            ->withCount(['activeItems as items_count'])
            ->first();
    }

    public function loadManagedCounts(WasteCategory $category): WasteCategory
    {
        return $category->loadCount(['wasteItems as items_count', 'activeItems as active_items_count']);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?UploadedFile $image = null): WasteCategory
    {
        return $this->images->replace($image, false, null, self::IMAGE_DIR, function (?string $path) use ($data) {
            $category = new WasteCategory($this->attributes($data));
            $category->slug = filled($data['slug'] ?? null) ? $data['slug'] : $this->uniqueSlug($data['name']);
            $category->forceFill([
                'status' => $data['status'] ?? CatalogStatus::Active->value,
                'image_path' => $path,
            ])->save();

            return $this->loadManagedCounts($category->refresh());
        });
    }

    /**
     * The slug only changes when one is sent: public links (/waste-categories/{slug})
     * keep working after a rename.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(WasteCategory $category, array $data, ?UploadedFile $image = null, bool $removeImage = false): WasteCategory
    {
        return $this->images->replace($image, $removeImage, $category->image_path, self::IMAGE_DIR,
            function (?string $path) use ($category, $data, $removeImage) {
                $category->fill($this->attributes($data));

                if (filled($data['slug'] ?? null)) {
                    $category->slug = $data['slug'];
                }
                if (isset($data['status'])) {
                    $category->forceFill(['status' => $data['status']]);
                }
                if ($path !== null || $removeImage) {
                    $category->forceFill(['image_path' => $path]);
                }

                $category->save();

                return $this->loadManagedCounts($category->refresh());
            });
    }

    public function setStatus(WasteCategory $category, CatalogStatus $status): WasteCategory
    {
        $category->forceFill(['status' => $status])->save();

        return $this->loadManagedCounts($category->refresh());
    }

    /**
     * Records that still point at the category. They are kept as they are; this is
     * why categories are archived rather than deleted.
     *
     * @return array{waste_reports: int, smart_bins: int, recycling_transactions: int, waste_transactions: int, total: int}
     */
    public function historyCounts(WasteCategory $category): array
    {
        $counts = [
            'waste_reports' => $category->wasteReports()->withTrashed()->count(),
            'smart_bins' => $category->smartBins()->withTrashed()->count(),
            'recycling_transactions' => $category->recyclingTransactions()->count(),
            'waste_transactions' => $category->wasteTransactions()->count(),
        ];

        return $counts + ['total' => array_sum($counts)];
    }

    /** Soft delete. Its items stay attached and come back on restore. */
    public function archive(WasteCategory $category): void
    {
        if (! $category->trashed()) {
            $category->delete();
        }
    }

    /** Restores an archived category as inactive, so an admin reviews it before it goes public. */
    public function restore(WasteCategory $category): WasteCategory
    {
        DB::transaction(function () use ($category) {
            $category->restore();
            $category->forceFill(['status' => CatalogStatus::Inactive])->save();
        });

        return $this->loadManagedCounts($category->refresh());
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters, bool $publicOnly): void
    {
        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q
                ->where('name', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhereHas('wasteItems', fn ($items) => $items
                    ->where('name', 'like', $like)
                    ->when($publicOnly, fn ($i) => $i->active())));
        }

        $recyclable = $filters['recyclable'] ?? null;
        if ($recyclable === 'any') {
            $query->recyclable();
        } elseif ($recyclable) {
            $query->where('recyclable', $recyclable);
        } elseif (isset($filters['is_recyclable'])) {
            filter_var($filters['is_recyclable'], FILTER_VALIDATE_BOOLEAN)
                ? $query->recyclable()
                : $query->where('recyclable', Recyclability::No->value);
        }

        if ($biodegradable = $filters['biodegradable'] ?? null) {
            $query->where('biodegradable', $biodegradable);
        }

        $sort = $filters['sort'] ?? 'sort_order';
        $query->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('name')->orderBy('id');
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
        return array_intersect_key($data, array_flip((new WasteCategory)->getFillable()));
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'category';
        $slug = $base;

        for ($i = 2; WasteCategory::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
