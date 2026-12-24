<?php

namespace App\Services\SmartBins\Estimation;

use App\Enums\BinReadingSource;
use App\Enums\EstimateConfidence;
use App\Enums\FillEstimateState;
use App\Models\SmartBin;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * "median-rate-v1" (STEP 15): how fast the bin usually fills, applied to its last real level.
 * Every number is in config('ecocycle.bin_monitoring.estimate'); bin-monitoring.md has a worked
 * example.
 *
 *  1. Readings from the last history_days (60), oldest first.
 *  2. Split into fill periods. A new period starts at an "emptied" reading, or when the level
 *     drops by drop_points (15) or more from the reading before.
 *  3. Each period's rate = rise ÷ hours, from its first reading to its last (or to the first
 *     reading at 100 %, because a full bin cannot rise further). Periods shorter than
 *     min_period_hours (1) are ignored; a period that went down counts as 0.
 *  4. Needs min_periods (3) periods and min_readings (6) readings, else "Not enough data".
 *  5. Rate = the median of the period rates (one odd period does not move it).
 *  6. Estimate = last real level + rate × hours since that reading, never below the last real
 *     level and never above 100. Times to almost full (80 %) and full (100 %) follow the rate.
 *  7. Confidence: high with ≥ 6 periods, spread ≤ 0.35 and a reading in the last 24 h; medium
 *     with ≥ 4 periods, spread ≤ 0.75 and a reading in the last 72 h; low otherwise.
 *     spread = (upper quartile − lower quartile) ÷ median of the period rates.
 *
 * No estimate for bins not in use (maintenance, inactive, archived), with no reading yet, or
 * whose last reading is older than max_reading_age_days (14).
 */
class BinFillEstimator implements FillLevelEstimator
{
    public function method(): string
    {
        return (string) config('ecocycle.bin_monitoring.estimate.method');
    }

    public function estimate(SmartBin $bin, Collection $readings, CarbonInterface $now): FillEstimate
    {
        $c = config('ecocycle.bin_monitoring.estimate');
        if (! $bin->inService()) {
            return FillEstimate::notApplicable($bin->trashed() ? 'The bin is archived.' : "The bin is {$bin->status->label()}.");
        }
        if ($bin->last_reading_at === null) {
            return FillEstimate::notEnoughData('No reading yet.');
        }
        if ($bin->last_reading_at->lt($now->copy()->subDays((int) $c['max_reading_age_days']))) {
            return FillEstimate::notApplicable("The last reading is older than {$c['max_reading_age_days']} days. Record a level first.");
        }

        $since = $now->copy()->subDays((int) $c['history_days']);
        $readings = $readings->filter(fn ($r) => $r->recorded_at->gte($since) && $r->recorded_at->lte($now))
            ->sortBy(fn ($r) => [$r->recorded_at->getTimestamp(), $r->id])->values();
        $rates = $this->periodRates($readings, (int) $c['drop_points'], (float) $c['min_period_hours']);
        $periods = count($rates);

        if ($periods < (int) $c['min_periods'] || $readings->count() < (int) $c['min_readings']) {
            return FillEstimate::notEnoughData(
                "Needs at least {$c['min_periods']} fill periods and {$c['min_readings']} readings in the last {$c['history_days']} days (has {$periods} and {$readings->count()}).",
                $periods, $readings->count(),
            );
        }

        sort($rates);
        $rate = $this->quantile($rates, 0.5);
        $last = (int) $bin->current_fill_percentage;
        $lastAt = $bin->last_reading_at->copy();
        $hours = max(0, ($now->getTimestamp() - $lastAt->getTimestamp()) / 3600);
        $level = (int) min(100, max($last, round($last + $rate * $hours)));

        $almost = (int) config('ecocycle.smart_bins.almost_full');
        [$confidence, $why] = $this->confidence($rates, $rate, $hours);

        return new FillEstimate(
            state: FillEstimateState::Estimated,
            estimatedLevel: $level,
            ratePerHour: round($rate, 4),
            basedOnLevel: $last,
            basedOnReadingAt: $lastAt,
            almostFullAt: $this->reachesAt($last, $almost, $rate, $lastAt),
            fullAt: $this->reachesAt($last, 100, $rate, $lastAt),
            confidence: $confidence,
            confidenceReason: $why,
            periodsUsed: $periods,
            readingsUsed: $readings->count(),
        );
    }

    /**
     * Percent per hour for each fill period of at least $minHours.
     *
     * @return list<float>
     */
    public function periodRates(Collection $readings, int $dropPoints, float $minHours): array
    {
        $periods = [];
        $current = [];
        foreach ($readings as $r) {
            $prev = end($current) ?: null;
            if ($prev && ($r->source === BinReadingSource::Emptied || $r->fill_percentage <= $prev->fill_percentage - $dropPoints)) {
                $periods[] = $current;
                $current = [];
            }
            $current[] = $r;
        }
        if ($current) {
            $periods[] = $current;
        }

        $rates = [];
        foreach ($periods as $period) {
            $first = $period[0];
            $end = collect($period)->first(fn ($r) => $r->fill_percentage >= 100) ?? end($period);
            $hours = ($end->recorded_at->getTimestamp() - $first->recorded_at->getTimestamp()) / 3600;
            if (count($period) < 2 || $hours < $minHours) {
                continue;
            }
            $rates[] = max(0, $end->fill_percentage - $first->fill_percentage) / $hours;
        }

        return $rates;
    }

    /** When the level reaches $target at $rate, or NULL (already there, or not rising). */
    private function reachesAt(int $last, int $target, float $rate, CarbonInterface $lastAt): ?CarbonInterface
    {
        if ($last >= $target || $rate <= 0) {
            return null;
        }

        return $lastAt->copy()->addSeconds((int) round(($target - $last) / $rate * 3600));
    }

    /** @param list<float> $sorted @return array{0: EstimateConfidence, 1: string} */
    private function confidence(array $sorted, float $median, float $hoursSince): array
    {
        $c = config('ecocycle.bin_monitoring.estimate.confidence');
        $spread = $median > 0 ? ($this->quantile($sorted, 0.75) - $this->quantile($sorted, 0.25)) / $median : ($sorted[count($sorted) - 1] > 0 ? INF : 0.0);
        $n = count($sorted);
        $facts = sprintf('%d fill periods, spread %s, last reading %s h ago', $n, is_finite($spread) ? number_format($spread, 2) : 'very wide', number_format($hoursSince, 1));

        foreach (['high' => EstimateConfidence::High, 'medium' => EstimateConfidence::Medium] as $key => $level) {
            $rule = $c[$key];
            if ($n >= $rule['periods'] && $spread <= $rule['spread'] && $hoursSince <= $rule['max_age_hours']) {
                return [$level, ucfirst($key).": {$facts} (needs at least {$rule['periods']} periods, spread ≤ {$rule['spread']}, a reading in the last {$rule['max_age_hours']} h)."];
            }
        }

        return [EstimateConfidence::Low, "Low: {$facts}. More regular readings raise it."];
    }

    /** Linear-interpolated quantile of a sorted list. @param list<float> $sorted */
    private function quantile(array $sorted, float $q): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $pos = ($n - 1) * $q;
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);

        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($pos - $lo);
    }
}
