<?php

namespace App\Services\SmartBins;

use App\Enums\BinCondition;
use App\Enums\BinFreshness;
use App\Enums\BinProblemSource;
use App\Enums\BinProblemType;
use App\Enums\BinReportReview;
use App\Models\Collector;
use App\Models\SmartBin;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Support\GeoDistance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The bin monitoring dashboard and the collector "Quick update" list (STEP 15).
 *
 * overview() loads the matching bins once, with their open overflow, open problem reports,
 * fill estimate, due inspections and category, in six queries whatever the number of bins,
 * and works out the cards, the "Needs attention" list and the map points from that.
 *
 * Needs attention, most urgent first (each bin once, under its most urgent reason, with every
 * reason listed): overflowing, confirmed full, reported full (not confirmed), damaged /
 * blocked / lid broken, no recent update (or never updated), expected full within 24 h
 * (estimated). Only bins in use (active or full).
 */
class BinMonitoringService
{
    public const PRIORITY = ['overflowing', 'confirmed_full', 'reported_full', 'damaged', 'no_recent_update', 'expected_full'];

    public function __construct(
        private readonly SmartBinService $bins,
        private readonly FillEstimateService $estimates,
    ) {}

    /**
     * @param  array<string, mixed>  $f  area, bin_type, waste_category_id
     * @return array{summary: array<string, int>, attention: list<array<string, mixed>>, bins: list<array<string, mixed>>, refreshed_at: string}
     */
    public function overview(array $f, ?Carbon $now = null): array
    {
        $now ??= now();
        $today = $now->copy()->setTimezone(config('ecocycle.collection.timezone'))->startOfDay();
        $bins = $this->bins->filtered(array_intersect_key($f, ['area' => 1, 'bin_type' => 1, 'waste_category_id' => 1]))
            ->with(['category', 'openOverflow', 'openProblems', 'fillEstimate', 'dueInspections', 'openAlerts'])
            ->orderBy('bin_code')->limit(5000)->get();

        $summary = [
            'total' => $bins->count(), 'overflowing' => 0, 'full' => 0, 'almost_full' => 0,
            'no_recent_update' => 0, 'never_updated' => 0, 'waiting_reports' => 0,
            'inspections_due' => 0, 'inspections_overdue' => 0, 'expected_full_24h' => 0, 'open_alerts' => 0,
        ];
        $attention = [];
        $points = [];
        foreach ($bins as $bin) {
            $row = $this->describe($bin, $now, $today);
            $points[] = $row['point'];
            if ($bin->inService()) {
                $summary['overflowing'] += $row['condition'] === BinCondition::Overflowing ? 1 : 0;
                $summary['full'] += $row['condition'] === BinCondition::Full ? 1 : 0;
                $summary['almost_full'] += $row['condition'] === BinCondition::AlmostFull ? 1 : 0;
                $summary['no_recent_update'] += $row['freshness'] === BinFreshness::NoRecentUpdate ? 1 : 0;
                $summary['never_updated'] += $row['freshness'] === BinFreshness::NeverUpdated ? 1 : 0;
                $summary['expected_full_24h'] += $row['expected_full'] ? 1 : 0;
            }
            $summary['waiting_reports'] += $row['waiting'];
            $summary['open_alerts'] += $bin->openAlerts->count();
            $summary['inspections_due'] += $row['due'];
            $summary['inspections_overdue'] += $row['overdue'];
            if ($row['reasons']) {
                $attention[] = $row['attention'];
            }
        }
        usort($attention, fn ($a, $b) => [$a['rank'], $a['since'] ?? PHP_INT_MAX, $a['bin_code']] <=> [$b['rank'], $b['since'] ?? PHP_INT_MAX, $b['bin_code']]);

        return [
            'summary' => $summary,
            'attention' => array_values(array_map(fn ($a) => array_diff_key($a, ['since' => 1]), $attention)),
            'bins' => $points,
            'refreshed_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Collector "Quick update": bins in use near them (or in their service area), the oldest
     * update first; never updated bins come first of all.
     *
     * @return Collection<int, array{bin: SmartBin, distance_m: ?int}>
     */
    public function quickUpdate(?Collector $collector, ?float $lat, ?float $lng): Collection
    {
        $c = config('ecocycle.bin_monitoring');
        $query = SmartBin::query()->whereIn('status', ['active', 'full'])->with(['category', 'openOverflow', 'fillEstimate', 'openProblems'])
            ->orderByRaw('last_reading_at IS NOT NULL')->orderBy('last_reading_at')->orderBy('bin_code');

        if ($lat !== null && $lng !== null) {
            $radius = (float) $c['quick_update_radius_km'] * 1000;
            [$dLat, $dLng] = GeoDistance::box($lat, $radius);

            return $query->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
                ->limit(500)->get()
                ->map(fn (SmartBin $b) => ['bin' => $b, 'distance_m' => (int) round(GeoDistance::meters($lat, $lng, (float) $b->latitude, (float) $b->longitude))])
                ->filter(fn ($r) => $r['distance_m'] <= $radius)->take((int) $c['quick_update_limit'])->values();
        }
        if ($area = trim((string) $collector?->service_area)) {
            $like = '%'.addcslashes($area, '%_\\').'%';
            $query->where(fn ($q) => $q->where('area', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('district', 'like', $like));
        }

        return $query->limit((int) $c['quick_update_limit'])->get()->map(fn (SmartBin $b) => ['bin' => $b, 'distance_m' => null]);
    }

    /** @return array<string, mixed> */
    private function describe(SmartBin $bin, Carbon $now, Carbon $today): array
    {
        $condition = $bin->condition();
        $freshness = $bin->freshness($now);
        $estimate = $this->estimates->present($bin, $bin->fillEstimate, $now);
        $window = (int) config('ecocycle.bin_monitoring.expected_full_within_hours');
        $fullAt = $estimate['full_at'] ?? null;
        // Not yet full, and the estimate says it will be within the window.
        $expectedFull = $bin->inService() && $fullAt && in_array($condition, [BinCondition::Normal, BinCondition::AlmostFull], true)
            && Carbon::parse($fullAt)->lte($now->copy()->addHours($window));

        $problems = $bin->openProblems;
        $waiting = $problems->filter(fn ($p) => $p->source === BinProblemSource::Resident && $p->review_result === null && $p->status->value === 'open');
        $reportedFull = $waiting->first(fn ($p) => $p->type->isFillProblem());
        $damage = $problems->first(fn ($p) => in_array($p->type, [BinProblemType::Damaged, BinProblemType::Blocked, BinProblemType::LidBroken], true)
            && $p->review_result !== BinReportReview::Rejected);
        $due = $bin->dueInspections;
        $overdue = $due->filter(fn ($i) => $i->due_on->lt($today))->count();

        $reasons = [];
        $since = null;
        if ($bin->inService()) {
            if ($condition === BinCondition::Overflowing) {
                $reasons[] = ['key' => 'overflowing', 'text' => $bin->openOverflow ? 'Overflowing since '.$this->when($bin->openOverflow->started_at) : "Overflowing ({$bin->current_fill_percentage}%)"];
                $since = $bin->openOverflow?->started_at?->getTimestamp();
            }
            if ($condition === BinCondition::Full) {
                $reasons[] = ['key' => 'confirmed_full', 'text' => "Full: {$bin->current_fill_percentage}% at ".$this->when($bin->last_reading_at)];
            }
            if ($reportedFull) {
                $n = $waiting->filter(fn ($p) => $p->type->isFillProblem())->sum('reporter_count');
                $reasons[] = ['key' => 'reported_full', 'text' => 'Reported '.mb_strtolower($reportedFull->type->label())." by {$n} ".($n === 1 ? 'person' : 'people').', not confirmed'];
            }
            if ($damage) {
                $reasons[] = ['key' => 'damaged', 'text' => $damage->type->label().($damage->review_result === null && $damage->source === BinProblemSource::Resident ? ' (reported, not confirmed)' : '')];
            }
            if ($freshness === BinFreshness::NoRecentUpdate) {
                $reasons[] = ['key' => 'no_recent_update', 'text' => 'No update since '.$this->when($bin->last_reading_at)];
            } elseif ($freshness === BinFreshness::NeverUpdated) {
                $reasons[] = ['key' => 'no_recent_update', 'text' => 'Never updated'];
            }
            if ($expectedFull) {
                $reasons[] = ['key' => 'expected_full', 'text' => 'Estimated full by '.$this->when(Carbon::parse($fullAt))];
            }
        }
        $rank = $reasons ? min(array_map(fn ($r) => array_search($r['key'], self::PRIORITY, true), $reasons)) : null;

        $base = [
            'id' => $bin->id,
            'bin_code' => $bin->bin_code,
            'name' => $bin->name,
            'bin_type' => $bin->bin_type?->value,
            'status' => $bin->status?->value,
            'status_label' => $bin->status?->label(),
            'condition' => $condition->value,
            'condition_label' => $condition->label(),
            'fill_percentage' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
            'last_reading_at' => $bin->last_reading_at?->toIso8601String(),
            'freshness' => $freshness?->value,
            'freshness_label' => $freshness?->label(),
            'location_text' => $bin->locationText(),
            'area' => $bin->area,
            'category' => $bin->category?->name,
            'latitude' => (float) $bin->latitude,
            'longitude' => (float) $bin->longitude,
            'estimate' => $estimate,
            // STEP 16: unresolved alerts, most severe first.
            'alerts' => $bin->openAlerts->sortByDesc(fn ($a) => $a->severity->rank())->values()->map(fn ($a) => [
                'id' => $a->id, 'type' => $a->type->value, 'type_label' => $a->type->label(), 'severity' => $a->severity->value, 'title' => $a->title, 'status' => $a->status->value,
            ])->all(),
        ];

        return [
            'condition' => $condition,
            'freshness' => $freshness,
            'expected_full' => (bool) $expectedFull,
            'waiting' => $waiting->count(),
            'due' => $due->count() - $overdue,
            'overdue' => $overdue,
            'reasons' => $reasons,
            'point' => $base + ['attention' => $rank !== null ? self::PRIORITY[$rank] : null, 'reported' => $waiting->isNotEmpty(), 'problem' => (bool) $damage],
            'attention' => $base + ['rank' => $rank, 'reason' => self::PRIORITY[$rank ?? 0], 'reasons' => $reasons, 'since' => $since ?? ($bin->last_reading_at?->getTimestamp() ?? 0)],
        ];
    }

    private function when(?\DateTimeInterface $at): string
    {
        return $at ? Carbon::instance($at)->setTimezone(config('ecocycle.collection.timezone'))->format('H:i, j M') : 'never';
    }
}
