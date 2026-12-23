<?php

namespace App\Services;

use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteReportImageAnalysis;
use Illuminate\Support\Collection;

/**
 * Turns the per-photo vision results of a report into one detailed suggestion for staff.
 *
 *  - The best category, with its confidence averaged over the analysed photos, and
 *    `confident` only when that reaches services.vision.confident_threshold (0.85 by
 *    default; below it the screen says "not sure" instead of naming a category).
 *  - The top three guesses, how many photos agree, every detected item grouped by
 *    material, and a hazard flag with the items that raised it.
 *  - What the catalogue says about the category: recyclable, biodegradable, recycling
 *    information, disposal guidance and safety notice.
 *  - A staff correction, when one was made, which always wins over the model.
 *
 * Only staff see this. The AI advises; it never decides anything on its own.
 */
class VisionSuggestionService
{
    /** @return array<string, mixed>|null */
    public function summarize(WasteReport $report): ?array
    {
        $images = $report->images;
        $analyses = $images->map(fn ($img) => $img->relationLoaded('analysis') ? $img->analysis : null)->filter()->values();
        if ($analyses->isEmpty()) {
            return null;
        }

        $done = $analyses->where('status', WasteReportImageAnalysis::COMPLETED)->values();
        $status = $done->isNotEmpty() ? 'completed' : ($analyses->contains('status', WasteReportImageAnalysis::PENDING) ? 'pending' : 'failed');
        $threshold = (float) config('services.vision.confident_threshold', 0.85);

        $top = $this->averagePredictions($done);
        $best = $top->first();
        $confidence = $best['confidence'] ?? null;
        $confident = $confidence !== null && $confidence >= $threshold;

        $items = $this->items($done);
        $hazardItems = $items->filter(fn ($i) => $i['category'] === 'hazardous')->pluck('item')->values();
        $correction = $this->correction($done);
        $guideFor = $correction['category'] ?? ($confident ? $best['category'] : null);
        $catalogue = $this->catalogue(collect([$guideFor, ...$top->pluck('category'), ...$items->pluck('category')])->filter()->unique());

        return [
            'status' => $status,
            'analysed_photos' => $done->count(),
            'total_photos' => $images->count(),

            // Best guess across photos; `confident` says whether to show it as an answer.
            'category' => $best['category'] ?? null,
            'category_name' => $best ? $this->name($best['category'], $catalogue) : null,
            'confidence' => $confidence,
            'confident' => $confident,
            'threshold' => $threshold,
            'verdict' => $correction ? 'corrected' : ($status !== 'completed' ? $status : ($confident ? 'confident' : 'uncertain')),
            'top_predictions' => $top->take(3)->map(fn ($p) => $p + ['name' => $this->name($p['category'], $catalogue)])->values(),
            'photo_agreement' => [
                'agree' => $best ? $done->filter(fn ($a) => $a->predicted_category === $best['category'])->count() : 0,
                'total' => $done->count(),
            ],
            'matches_reporter' => $best && $report->relationLoaded('category') && $report->category ? $best['category'] === $report->category->slug : null,

            // What the detector found, item by item and grouped by material.
            'items' => $items->map(fn ($i) => $i + ['name' => $this->itemName($i['item'])])->values(),
            'item_total' => $items->sum('count'),
            'materials' => $items->groupBy('category')->map(fn ($group, $category) => [
                'category' => $category,
                'name' => $this->name($category, $catalogue),
                'count' => $group->sum('count'),
                'items' => $group->map(fn ($i) => ['item' => $i['item'], 'name' => $this->itemName($i['item']), 'count' => $i['count']])->values(),
            ])->sortByDesc('count')->values(),
            'possibly_hazardous' => $hazardItems->isNotEmpty() || ($best['category'] ?? null) === 'hazardous',
            'hazard_items' => $hazardItems->map(fn ($i) => $this->itemName($i))->values(),

            // Handling advice for the trusted category (the correction, or a confident answer).
            'guidance' => $guideFor && isset($catalogue[$guideFor]) ? $this->guidance($catalogue[$guideFor]) : null,
            'correction' => $correction,
            'models' => [
                'classifier' => $done->pluck('classifier_model')->filter()->first(),
                'detector' => $done->pluck('detector_model')->filter()->first(),
            ],
        ];
    }

    /**
     * Average each category's probability over the analysed photos (a photo that does not
     * list a category counts as 0 for it), highest first.
     *
     * @return Collection<int, array{category: string, confidence: float}>
     */
    private function averagePredictions(Collection $done): Collection
    {
        if ($done->isEmpty()) {
            return collect();
        }

        $sums = [];
        foreach ($done as $analysis) {
            $predictions = collect($analysis->top_predictions ?? []);
            if ($predictions->isEmpty() && $analysis->predicted_category) {
                $predictions = collect([['category' => $analysis->predicted_category, 'confidence' => (float) $analysis->confidence]]);
            }
            foreach ($predictions as $p) {
                $sums[$p['category']] = ($sums[$p['category']] ?? 0) + (float) $p['confidence'];
            }
        }

        return collect($sums)
            ->map(fn ($sum, $category) => ['category' => $category, 'confidence' => round($sum / $done->count(), 4)])
            ->sortByDesc('confidence')
            ->values();
    }

    /** @return Collection<int, array{item: string, category: string, count: int, max_confidence: float}> */
    private function items(Collection $done): Collection
    {
        return $done->flatMap(fn ($a) => $a->detections ?? [])
            ->groupBy('item')
            ->map(fn ($group, $item) => [
                'item' => $item,
                'category' => $group->first()['category'],
                'count' => $group->count(),
                'max_confidence' => round((float) $group->max('confidence'), 4),
            ])
            ->sortByDesc('count')
            ->values();
    }

    /** The staff correction shared by the report's photos, if any. @return array<string, mixed>|null */
    private function correction(Collection $done): ?array
    {
        $corrected = $done->filter(fn ($a) => $a->corrected_category !== null);
        if ($corrected->isEmpty()) {
            return null;
        }
        $latest = $corrected->sortByDesc('corrected_at')->first();
        $category = $corrected->countBy('corrected_category')->sortDesc()->keys()->first();

        return [
            'category' => $category,
            'name' => WasteCategory::withTrashed()->where('slug', $category)->value('name') ?? $category,
            'note' => $latest->correction_note,
            'by' => $latest->relationLoaded('corrector') ? $latest->corrector?->name : null,
            'at' => $latest->corrected_at?->toIso8601String(),
            'photos' => $corrected->count(),
        ];
    }

    /** @return array<string, WasteCategory> keyed by slug */
    private function catalogue(Collection $slugs): array
    {
        return $slugs->isEmpty() ? [] : WasteCategory::withTrashed()->whereIn('slug', $slugs->all())->get()->keyBy('slug')->all();
    }

    /** @return array<string, mixed> */
    private function guidance(WasteCategory $category): array
    {
        return [
            'category' => $category->slug,
            'name' => $category->name,
            'recyclable' => $category->recyclable?->value,
            'biodegradable' => $category->biodegradable?->value,
            'recycling_info' => $category->recycling_info,
            'disposal_guidance' => $category->disposal_guidance,
            'safety_notice' => $category->safety_notice,
        ];
    }

    /** @param array<string, WasteCategory> $catalogue */
    private function name(string $slug, array $catalogue): string
    {
        return $catalogue[$slug]->name ?? ucwords(str_replace(['-', '_'], ' ', $slug));
    }

    private function itemName(string $item): string
    {
        return ucfirst(str_replace('_', ' ', $item));
    }
}
