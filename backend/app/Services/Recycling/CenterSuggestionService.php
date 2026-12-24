<?php

namespace App\Services\Recycling;

use App\Models\Address;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Services\RecyclingCenters\CenterCapacityService;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterReviewService;
use App\Support\GeoDistance;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Nearest-center suggestions for a submission (STEP 18). Only verified, active centers that
 * accept ALL the materials and are open that day; ordered by distance, then free storage, then
 * rating; up to 5, each with a plain reason. The search area is cut down in SQL (a bounding box)
 * before distances are worked out. Distances are straight-line, so approximate.
 * The phone position is used for this request only and never stored.
 */
class CenterSuggestionService
{
    public function __construct(
        private readonly SubmissionRules $rules,
        private readonly CenterHoursService $hours,
        private readonly CenterCapacityService $capacity,
        private readonly CenterReviewService $reviews,
    ) {}

    /**
     * @param  array<string, mixed>  $f  address_id | latitude+longitude | area; items; planned_date
     * @return array<string, mixed>
     */
    public function suggest(User $resident, array $f): array
    {
        $items = array_values($f['items']);
        $resolved = $this->rules->checkMaterials($items);
        $date = Carbon::parse($f['planned_date'], $this->rules->tz())->toDateString();
        [$lat, $lng, $origin] = $this->origin($resident, $f);
        $radiusKm = (float) ($f['radius_km'] ?? config('ecocycle.recycling.suggestion_radius_km'));

        $query = RecyclingCenter::query()->publicVisible()->with(['materials', 'hours', 'specialHours'])
            ->withCount(['publishedReviews as reviews_count'])->withAvg('publishedReviews as rating_avg', 'rating');
        if ($lat !== null) {
            [$dLat, $dLng] = GeoDistance::box($lat, $radiusKm * 1000);
            $query->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng]);
        } elseif ($origin['area'] ?? null) {
            $like = '%'.addcslashes($origin['area'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('area', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('district', 'like', $like)->orWhere('division', 'like', $like));
        }
        $centers = $query->limit(200)->get();

        $rows = $centers->map(function (RecyclingCenter $c) use ($items, $resolved, $date, $lat, $lng) {
            $distance = $lat !== null && $c->latitude !== null ? (int) round(GeoDistance::meters($lat, $lng, (float) $c->latitude, (float) $c->longitude)) : null;

            return [
                'center' => $c, 'distance_m' => $distance,
                'closed' => $this->rules->centerProblem($c, $date),
                'problems' => $this->rules->materialProblems($c, $items, $resolved),
            ];
        })->filter(fn ($r) => $lat === null || ($r['distance_m'] !== null && $r['distance_m'] <= $radiusKm * 1000));

        $full = $rows->filter(fn ($r) => ! $r['closed'] && collect($r['problems'])->filter()->isEmpty())
            ->map(fn ($r) => $r + ['free_kg' => $this->freeKg($r['center'])]);
        $sorted = $full->sort(function ($a, $b) {
            return [$a['distance_m'] ?? PHP_INT_MAX, -($a['free_kg'] ?? -1), -((float) $a['center']->rating_avg)]
                <=> [$b['distance_m'] ?? PHP_INT_MAX, -($b['free_kg'] ?? -1), -((float) $b['center']->rating_avg)];
        })->take((int) config('ecocycle.recycling.suggestion_limit'))->values();

        $count = count($items);
        $out = [
            'origin' => $origin,
            'approximate' => true,
            'note' => 'Distances are straight-line and approximate.',
            'suggestions' => $sorted->map(fn ($r) => $this->present($r, $date, $count))->all(),
            'by_material' => [],
            'can_split' => false,
        ];
        if ($sorted->isEmpty()) {
            // Nobody takes everything: the best center for each material, so the resident can split.
            foreach ($items as $i => $row) {
                $best = $rows->filter(fn ($r) => ! $r['closed'] && array_key_exists($i, $r['problems']) && $r['problems'][$i] === null)
                    ->sortBy(fn ($r) => $r['distance_m'] ?? PHP_INT_MAX)->first();
                $out['by_material'][] = [
                    'index' => $i,
                    'material' => $this->rules->label($resolved[$i]['category'], $resolved[$i]['item']),
                    'center' => $best ? $this->present($best + ['free_kg' => $this->freeKg($best['center'])], $date, 1) : null,
                ];
            }
            $out['can_split'] = collect($out['by_material'])->filter(fn ($m) => $m['center'])->count() > 0 && $count > 1;
        }

        return $out;
    }

    /** @return array{0: ?float, 1: ?float, 2: array<string, mixed>} */
    private function origin(User $resident, array $f): array
    {
        if (! empty($f['address_id'])) {
            $a = Address::query()->where('user_id', $resident->id)->find($f['address_id']);
            if (! $a || $a->latitude === null) {
                throw ValidationException::withMessages(['address_id' => 'Choose one of your saved addresses with a map location.']);
            }

            return [(float) $a->latitude, (float) $a->longitude, ['type' => 'address', 'label' => $a->display_label ?? 'Saved address']];
        }
        if (isset($f['latitude'], $f['longitude'])) {
            return [(float) $f['latitude'], (float) $f['longitude'], ['type' => 'location', 'label' => 'Your current location (not saved)']];
        }
        if (! empty($f['area'])) {
            return [null, null, ['type' => 'area', 'label' => trim($f['area']), 'area' => trim($f['area'])]];
        }
        throw ValidationException::withMessages(['address_id' => 'Choose a saved address, share your location or type an area.']);
    }

    private function freeKg(RecyclingCenter $c): ?float
    {
        $s = $this->capacity->usage($c)['storage'];

        return $s['capacity_kg'] ? round(max(0, $s['capacity_kg'] - $s['used_kg']), 2) : null;
    }

    /** @param array<string, mixed> $r */
    private function present(array $r, string $date, int $count): array
    {
        $c = $r['center'];
        $periods = $this->hours->periodsOn($c, $date);
        $closes = $periods ? collect($periods)->max(fn ($p) => $p[1])->format('H:i') : null;
        $opens = $periods ? collect($periods)->min(fn ($p) => $p[0])->format('H:i') : null;
        $parts = array_filter([
            $r['distance_m'] !== null ? ($r['distance_m'] < 1000 ? $r['distance_m'].' m' : number_format($r['distance_m'] / 1000, 1).' km') : null,
            $closes ? "open {$opens}–{$closes}" : null,
            $count > 1 ? "accepts all {$count} materials" : 'accepts it',
        ]);

        return [
            'id' => $c->id, 'name' => $c->name, 'center_code' => $c->center_code, 'location_text' => $c->locationText(),
            'latitude' => $c->latitude !== null ? (float) $c->latitude : null, 'longitude' => $c->longitude !== null ? (float) $c->longitude : null,
            'distance_m' => $r['distance_m'], 'free_storage_kg' => $r['free_kg'] ?? null,
            'opens_at' => $opens, 'closes_at' => $closes,
            'rating' => $this->reviews->present((int) $c->reviews_count, $c->rating_avg),
            'reason' => ucfirst(implode(', ', $parts)),
        ];
    }
}
