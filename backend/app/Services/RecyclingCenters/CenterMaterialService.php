<?php

namespace App\Services\RecyclingCenters;

use App\Enums\CatalogStatus;
use App\Enums\MaterialApproval;
use App\Enums\PermissionSlug;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterMaterial;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accepted materials (STEP 17), from active waste categories and items. A category means all
 * its items, unless some are excluded (an item row with is_excluded). Hazardous waste, e-waste
 * and medical waste (config approval_category_slugs) set by a manager wait for an admin before
 * they show as accepted. No duplicates (UNIQUE center, category, item).
 */
class CenterMaterialService
{
    /**
     * Replaces the center's list with $rows.
     *
     * @param  list<array{waste_category_id: int, waste_item_id?: ?int, is_excluded?: bool, min_kg?: ?float, max_kg?: ?float, daily_limit_kg?: ?float, condition_note?: ?string, active?: bool}>  $rows
     * @return Collection<int, RecyclingCenterMaterial>
     */
    public function sync(RecyclingCenter $center, User $by, array $rows): Collection
    {
        $admin = $by->hasPermission(PermissionSlug::RecyclingCentersManage);
        $categories = WasteCategory::query()->whereIn('id', array_column($rows, 'waste_category_id'))->get()->keyBy('id');
        $items = WasteItem::query()->whereIn('id', array_filter(array_column($rows, 'waste_item_id')))->get()->keyBy('id');
        $needApproval = config('ecocycle.recycling_centers.approval_category_slugs');

        $seen = [];
        $clean = [];
        foreach (array_values($rows) as $i => $r) {
            $cat = $categories->get($r['waste_category_id']);
            if (! $cat || $cat->status !== CatalogStatus::Active) {
                throw ValidationException::withMessages(["materials.{$i}.waste_category_id" => 'Choose an active waste category.']);
            }
            $itemId = $r['waste_item_id'] ?? null;
            if ($itemId) {
                $item = $items->get($itemId);
                if (! $item || (int) $item->waste_category_id !== (int) $cat->id || $item->status !== CatalogStatus::Active) {
                    throw ValidationException::withMessages(["materials.{$i}.waste_item_id" => "Choose an active item of {$cat->name}."]);
                }
            }
            if (! $itemId && ! empty($r['is_excluded'])) {
                throw ValidationException::withMessages(["materials.{$i}.is_excluded" => 'Only single items can be excluded, not a whole category.']);
            }
            if (isset($r['min_kg'], $r['max_kg']) && $r['min_kg'] !== null && $r['max_kg'] !== null && $r['min_kg'] > $r['max_kg']) {
                throw ValidationException::withMessages(["materials.{$i}.max_kg" => 'The maximum must be at least the minimum.']);
            }
            $key = $cat->id.':'.($itemId ?? 0);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["materials.{$i}" => 'This material is in the list twice.']);
            }
            $seen[$key] = true;
            $clean[] = $r + ['category' => $cat, 'item_key' => (int) ($itemId ?? 0), 'approval' => in_array($cat->slug, $needApproval, true) && ! $admin && empty($r['is_excluded'])];
        }

        return DB::transaction(function () use ($center, $by, $admin, $clean, $seen) {
            $existing = RecyclingCenterMaterial::query()->where('recycling_center_id', $center->id)->lockForUpdate()->get()
                ->keyBy(fn ($m) => $m->waste_category_id.':'.$m->item_key);
            foreach ($existing as $key => $m) {
                if (! isset($seen[$key])) {
                    $m->delete();
                }
            }
            foreach ($clean as $r) {
                $key = $r['category']->id.':'.$r['item_key'];
                $m = $existing->get($key) ?? new RecyclingCenterMaterial;
                $m->fill(array_intersect_key($r, array_flip(['min_kg', 'max_kg', 'daily_limit_kg', 'condition_note'])));
                // An approved hazardous row stays approved while unchanged; a new one waits for an admin.
                $approval = match (true) {
                    $admin, ! $r['approval'] => MaterialApproval::Approved,
                    $m->exists && $m->approval_status === MaterialApproval::Approved => MaterialApproval::Approved,
                    default => MaterialApproval::Pending,
                };
                $m->forceFill([
                    'recycling_center_id' => $center->id, 'waste_category_id' => $r['category']->id,
                    'waste_item_id' => $r['waste_item_id'] ?? null, 'item_key' => $r['item_key'],
                    'is_excluded' => (bool) ($r['is_excluded'] ?? false), 'active' => (bool) ($r['active'] ?? true),
                    'approval_status' => $approval,
                    'approved_by' => $approval === MaterialApproval::Approved && $admin ? $by->id : $m->approved_by,
                    'approved_at' => $approval === MaterialApproval::Approved && $admin ? now() : $m->approved_at,
                ])->save();
            }

            return $center->materials()->with(['category', 'item'])->get();
        });
    }

    public function decide(RecyclingCenterMaterial $material, User $admin, bool $approve): RecyclingCenterMaterial
    {
        $material->forceFill(['approval_status' => $approve ? MaterialApproval::Approved : MaterialApproval::Rejected, 'approved_by' => $admin->id, 'approved_at' => now()])->save();

        return $material;
    }

    /**
     * STEP 18: the row that decides whether this center accepts one material: an item row first
     * (accepted, or excluded = no), else the whole-category row. Null = not accepted.
     */
    public function ruleFor(RecyclingCenter $center, int $categoryId, ?int $itemId): ?RecyclingCenterMaterial
    {
        $rows = $center->relationLoaded('materials') ? $center->materials : $center->materials()->get();
        if ($itemId) {
            $item = $rows->first(fn ($m) => (int) $m->waste_category_id === $categoryId && (int) $m->item_key === $itemId);
            if ($item) {
                return $item->isAccepted() ? $item : null;
            }
        }
        $whole = $rows->first(fn ($m) => (int) $m->waste_category_id === $categoryId && (int) $m->item_key === 0);

        return $whole?->isAccepted() ? $whole : null;
    }

    /**
     * What residents see: accepted categories (with excluded items) and single items.
     *
     * @return list<array<string, mixed>>
     */
    public function accepted(RecyclingCenter $center): array
    {
        $rows = $center->relationLoaded('materials') ? $center->materials : $center->materials()->with(['category', 'item'])->get();
        $excluded = $rows->filter(fn ($m) => $m->is_excluded && $m->active)->groupBy('waste_category_id');

        return $rows->filter->isAccepted()->values()->map(fn ($m) => [
            'category' => $m->category ? ['id' => $m->category->id, 'name' => $m->category->name, 'slug' => $m->category->slug] : null,
            'item' => $m->item ? ['id' => $m->item->id, 'name' => $m->item->name] : null,
            'scope' => $m->waste_item_id ? 'item' : 'category',
            'excluded_items' => $m->waste_item_id ? [] : $excluded->get($m->waste_category_id, collect())->map(fn ($x) => $x->item?->name)->filter()->values()->all(),
            'min_kg' => $m->min_kg, 'max_kg' => $m->max_kg, 'daily_limit_kg' => $m->daily_limit_kg, 'condition_note' => $m->condition_note,
        ])->all();
    }
}
