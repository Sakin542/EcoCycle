<?php

namespace App\Services\Recycling;

use App\Models\MaterialGradingGuide;
use App\Models\User;
use App\Models\WasteItem;
use App\Support\CleanImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Grading guides (STEP 18): what A, B, C and rejected mean for a category or one item. Admins
 * edit them; the counter shows them beside the grade buttons and residents see them before they
 * submit. An item's own guide replaces the category's for that grade.
 */
class GradingGuideService
{
    /** @param array<string, mixed> $data */
    public function save(User $admin, array $data, ?UploadedFile $photo = null, ?MaterialGradingGuide $guide = null): MaterialGradingGuide
    {
        $itemId = $data['waste_item_id'] ?? null;
        if ($itemId && (int) WasteItem::query()->whereKey($itemId)->value('waste_category_id') !== (int) $data['waste_category_id']) {
            throw ValidationException::withMessages(['waste_item_id' => 'The item must belong to the chosen material.']);
        }

        return DB::transaction(function () use ($admin, $data, $photo, $guide, $itemId) {
            $guide ??= MaterialGradingGuide::query()->firstOrNew(['waste_category_id' => $data['waste_category_id'], 'item_key' => (int) ($itemId ?? 0), 'grade' => $data['grade']]);
            $guide->fill(['description' => trim(strip_tags($data['description'])), 'active' => (bool) ($data['active'] ?? true)]);
            $guide->forceFill(['waste_category_id' => $data['waste_category_id'], 'waste_item_id' => $itemId, 'item_key' => (int) ($itemId ?? 0), 'grade' => $data['grade'], 'updated_by' => $admin->id]);
            if (! empty($data['remove_photo']) && $guide->example_photo_path) {
                Storage::disk(RecyclingSubmissionService::DISK)->delete($guide->example_photo_path);
                $guide->example_photo_path = null;
            }
            if ($photo) {
                [$bytes, $ext] = CleanImage::from($photo, 'photo', (int) config('ecocycle.recycling.max_photo_kb'));
                $path = 'grading-guides/'.Str::uuid().".{$ext}";
                Storage::disk(RecyclingSubmissionService::DISK)->put($path, $bytes);
                if ($guide->example_photo_path) {
                    Storage::disk(RecyclingSubmissionService::DISK)->delete($guide->example_photo_path);
                }
                $guide->example_photo_path = $path;
            }
            $guide->save();

            return $guide;
        });
    }

    /**
     * Active guides for these materials: item guides first, else the category's.
     *
     * @param  list<int>  $categoryIds
     * @return Collection<int, array<string, mixed>>
     */
    public function forCategories(array $categoryIds, bool $includeInactive = false): Collection
    {
        $links = app(RecyclingSubmissionService::class);

        return MaterialGradingGuide::query()->whereIn('waste_category_id', $categoryIds ?: [0])
            ->when(! $includeInactive, fn ($q) => $q->where('active', true))->with(['category:id,name,slug', 'item:id,name'])
            ->orderBy('waste_category_id')->orderBy('item_key')->get()
            ->map(fn (MaterialGradingGuide $g) => [
                'id' => $g->id, 'waste_category_id' => $g->waste_category_id, 'waste_item_id' => $g->waste_item_id,
                'material' => $g->item?->name ? "{$g->category?->name} · {$g->item->name}" : $g->category?->name,
                'grade' => $g->grade->value, 'grade_label' => $g->grade->short(), 'grade_icon' => $g->grade->icon(),
                'description' => $g->description, 'active' => $g->active, 'example_photo_url' => $links->link($g->example_photo_path),
            ])->values();
    }
}
