<?php

namespace App\Services\SmartBins\Estimation;

use App\Enums\BinReadingSource;
use App\Enums\FillEstimateState;
use App\Models\SmartBin;
use App\Models\SmartBinEstimateCheck;
use App\Models\SmartBinFillEstimate;
use App\Models\SmartBinReading;
use App\Services\SmartBins\SmartBinBroadcaster;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stores and shows fill estimates (STEP 15). The estimate itself comes from the bound
 * FillLevelEstimator; this class only keeps the latest one per bin in smart_bin_fill_estimates.
 *
 * - NEVER writes a reading and never touches the bin's level, status, condition or overflow.
 * - Refreshed after every new reading (refreshBin, inside the reading's transaction) and every
 *   hour for all bins (refreshAll: a fixed number of queries per chunk of bins).
 * - Live: the hourly refresh pushes a bin only when its estimate really changed (state, rate,
 *   full time or confidence); pages count the estimated level up from the rate themselves.
 * - Accuracy: when a real manual reading arrives, what the stored estimate said for that moment
 *   is saved next to the real level in smart_bin_estimate_checks.
 */
class FillEstimateService
{
    public function __construct(private readonly FillLevelEstimator $estimator) {}

    /** Recalculates one bin. $reading: the reading that just arrived (for the accuracy check). */
    public function refreshBin(SmartBin $bin, ?SmartBinReading $reading = null, ?CarbonInterface $now = null): SmartBinFillEstimate
    {
        $now ??= now();
        if ($reading) {
            $this->check($bin, $reading);
        }
        $readings = SmartBinReading::query()->where('smart_bin_id', $bin->id)
            ->where('recorded_at', '>=', $now->copy()->subDays($this->historyDays()))
            ->orderBy('recorded_at')->orderBy('id')
            ->get(['id', 'smart_bin_id', 'fill_percentage', 'recorded_at', 'source']);
        $this->save([$this->row($bin, $this->estimator->estimate($bin, $readings, $now), $now)]);

        return SmartBinFillEstimate::query()->where('smart_bin_id', $bin->id)->firstOrFail();
    }

    /**
     * Every bin (archived ones get "not applicable"), in chunks: per chunk one query for the
     * bins, one for their readings and one upsert, whatever the number of bins.
     *
     * @return array{bins: int, estimated: int}
     */
    public function refreshAll(int $chunk = 200, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $total = 0;
        $estimated = 0;
        SmartBin::withTrashed()->orderBy('id')->chunkById($chunk, function (Collection $bins) use ($now, &$total, &$estimated) {
            $before = DB::table('smart_bin_fill_estimates')->whereIn('smart_bin_id', $bins->modelKeys())
                ->get(['smart_bin_id', 'state', 'rate_per_hour', 'full_at', 'confidence'])->keyBy('smart_bin_id');
            $readings = SmartBinReading::query()->whereIn('smart_bin_id', $bins->modelKeys())
                ->where('recorded_at', '>=', $now->copy()->subDays($this->historyDays()))
                ->orderBy('recorded_at')->orderBy('id')
                ->get(['id', 'smart_bin_id', 'fill_percentage', 'recorded_at', 'source'])
                ->groupBy('smart_bin_id');
            $rows = $bins->map(function (SmartBin $bin) use ($readings, $now, &$estimated) {
                $result = $this->estimator->estimate($bin, $readings->get($bin->id, collect()), $now);
                $estimated += $result->state === FillEstimateState::Estimated ? 1 : 0;

                return $this->row($bin, $result, $now);
            })->all();
            $this->save($rows);
            $total += count($rows);
            $this->announceChanged($rows, $before);
        });

        return ['bins' => $total, 'estimated' => $estimated];
    }

    /**
     * For the API. The level is worked out again for "now" from the stored rate (so it moves
     * between hourly refreshes), and a bin no longer in use shows no estimate at once.
     *
     * @return array<string, mixed>
     */
    public function present(SmartBin $bin, ?SmartBinFillEstimate $e, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $maxAge = (int) config('ecocycle.bin_monitoring.estimate.max_reading_age_days');
        $state = $e?->state ?? FillEstimateState::NotEnoughData;
        $reason = $e?->reason ?? 'Not calculated yet.';
        if (! $bin->inService()) {
            [$state, $reason] = [FillEstimateState::NotApplicable, 'No estimate while the bin is not in use.'];
        } elseif ($state === FillEstimateState::Estimated && ($e->based_on_reading_at->lt($now->copy()->subDays($maxAge))
            || ($bin->last_reading_at && $bin->last_reading_at->gt($e->based_on_reading_at)))) {
            // A newer reading than the estimate (refresh pending) or a reading that became too old.
            [$state, $reason] = $bin->last_reading_at->lt($now->copy()->subDays($maxAge))
                ? [FillEstimateState::NotApplicable, "The last reading is older than {$maxAge} days."]
                : [FillEstimateState::NotEnoughData, 'Recalculating after the latest reading.'];
        }
        if ($state !== FillEstimateState::Estimated) {
            return ['state' => $state->value, 'label' => $state->label(), 'reason' => $reason, 'estimated_level' => null];
        }

        $level = $this->levelAt($e, $now);

        return [
            'state' => $state->value,
            'label' => 'Estimated',
            'reason' => null,
            'estimated_level' => $level,
            'rate_per_hour' => $e->rate_per_hour,
            'based_on_level' => $e->based_on_level,
            'based_on_reading_at' => $e->based_on_reading_at?->toIso8601String(),
            'almost_full_at' => $e->almost_full_at?->toIso8601String(),
            'full_at' => $e->full_at?->toIso8601String(),
            'almost_full_reached' => $e->based_on_level >= (int) config('ecocycle.smart_bins.almost_full'),
            'full_reached' => $e->based_on_level >= 100,
            'confidence' => $e->confidence?->value,
            'confidence_reason' => $e->confidence_reason,
            'periods_used' => $e->periods_used,
            'readings_used' => $e->readings_used,
            'method' => $e->method,
            'calculated_at' => $e->calculated_at?->toIso8601String(),
        ];
    }

    /** The stored estimate's level at $at: last real level + rate × hours, kept within [last, 100]. */
    public function levelAt(SmartBinFillEstimate $e, CarbonInterface $at): int
    {
        $hours = max(0, ($at->getTimestamp() - $e->based_on_reading_at->getTimestamp()) / 3600);

        return (int) min(100, max($e->based_on_level, round($e->based_on_level + $e->rate_per_hour * $hours)));
    }

    // ---------------------------------------------------------------- helpers

    /** Saves "estimate vs. this real reading" when the stored estimate is older than the reading. */
    private function check(SmartBin $bin, SmartBinReading $reading): void
    {
        if ($reading->source !== BinReadingSource::Manual) {
            return;
        }
        $e = SmartBinFillEstimate::query()->where('smart_bin_id', $bin->id)->first();
        if (! $e || $e->state !== FillEstimateState::Estimated || ! $e->based_on_reading_at?->lt($reading->recorded_at)) {
            return;
        }
        // A clear drop means the bin was emptied without anyone recording it: no fair comparison.
        if ($reading->fill_percentage <= $e->based_on_level - (int) config('ecocycle.bin_monitoring.estimate.drop_points')) {
            return;
        }
        $estimated = $this->levelAt($e, $reading->recorded_at);
        SmartBinEstimateCheck::query()->insertOrIgnore([
            'smart_bin_id' => $bin->id,
            'reading_id' => $reading->id,
            'estimated_level' => $estimated,
            'actual_level' => $reading->fill_percentage,
            'error' => $reading->fill_percentage - $estimated,
            'hours_ahead' => round(($reading->recorded_at->getTimestamp() - $e->based_on_reading_at->getTimestamp()) / 3600, 2),
            'confidence' => $e->confidence?->value,
            'method' => $e->method,
            'estimate_calculated_at' => $e->calculated_at,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(SmartBin $bin, FillEstimate $r, CarbonInterface $now): array
    {
        $t = fn (?CarbonInterface $d) => $d?->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        return [
            'smart_bin_id' => $bin->id,
            'state' => $r->state->value,
            'reason' => $r->reason,
            'estimated_level' => $r->estimatedLevel,
            'rate_per_hour' => $r->ratePerHour,
            'based_on_level' => $r->basedOnLevel,
            'based_on_reading_at' => $t($r->basedOnReadingAt),
            'almost_full_at' => $t($r->almostFullAt),
            'full_at' => $t($r->fullAt),
            'confidence' => $r->confidence?->value,
            'confidence_reason' => $r->confidenceReason,
            'periods_used' => $r->periodsUsed,
            'readings_used' => $r->readingsUsed,
            'method' => $this->estimator->method(),
            'calculated_at' => $t($now),
            'created_at' => $t(now()),
            'updated_at' => $t(now()),
        ];
    }

    /**
     * Live updates for bins whose estimate changed in a way people see (not the steady rise of
     * the level, which pages work out from the rate). One message per changed bin.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function announceChanged(array $rows, Collection $before): void
    {
        $broadcaster = app(SmartBinBroadcaster::class);
        // What people see change: state, rate (2 decimals), full time (to the minute), confidence.
        $sig = fn ($state, $rate, $fullAt, $confidence) => implode('|', [$state, round((float) $rate, 2), substr((string) $fullAt, 0, 16), (string) $confidence]);
        $any = false;
        foreach ($rows as $row) {
            $old = $before->get($row['smart_bin_id']);
            $new = $sig($row['state'], $row['rate_per_hour'], $row['full_at'], $row['confidence']);
            if (! $old || $sig($old->state, $old->rate_per_hour, $old->full_at, $old->confidence) !== $new) {
                $broadcaster->touched($row['smart_bin_id'], 'estimate');
                $any = true;
            }
        }
        if ($any) {
            $broadcaster->flush();
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function save(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $update = array_values(array_diff(array_keys($rows[0]), ['smart_bin_id', 'created_at']));
        DB::table('smart_bin_fill_estimates')->upsert($rows, ['smart_bin_id'], $update);
    }

    private function historyDays(): int
    {
        return (int) config('ecocycle.bin_monitoring.estimate.history_days');
    }
}
