<?php

namespace App\Services\RecyclingCenters;

use App\Enums\ProcessingStatus;
use App\Models\RecyclingCenter;
use App\Models\RecyclingTransaction;
use Illuminate\Support\Carbon;

/**
 * Capacity (STEP 17). Today's use = weight received today (Asia/Dhaka) against
 * processing_capacity (kg a day); storage use = weight received and not processed yet against
 * storage_capacity_kg. Empty or 0 capacity = "Not set", never "Full". A warning from 80 %;
 * at 100 % storage the manager is advised to set the status "full" (never changed automatically).
 */
class CenterCapacityService
{
    /** @return array<string, mixed> */
    public function usage(RecyclingCenter $center, ?Carbon $at = null): array
    {
        $tz = (string) config('ecocycle.recycling_centers.timezone');
        $day = ($at ?? now())->copy()->setTimezone($tz)->startOfDay();
        $today = (float) RecyclingTransaction::query()->where('recycling_center_id', $center->id)
            ->whereBetween('transaction_date', [$day->copy()->setTimezone(config('app.timezone')), $day->copy()->endOfDay()->setTimezone(config('app.timezone'))])
            ->sum('received_weight');
        $storage = (float) RecyclingTransaction::query()->where('recycling_center_id', $center->id)
            ->whereIn('processing_status', ProcessingStatus::inStorageValues())->sum('received_weight');

        $daily = $this->part($today, (float) $center->processing_capacity);
        $store = $this->part($storage, (float) $center->storage_capacity_kg);

        return [
            'today' => $daily,
            'storage' => $store,
            'suggest_full' => $store['percent'] !== null && $store['percent'] >= 100 && $center->operating_status?->value === 'open',
        ];
    }

    /**
     * What a new delivery of $kg would do: warnings when it goes over a limit (the caller asks
     * the person to confirm).
     *
     * @return list<string>
     */
    public function wouldExceed(RecyclingCenter $center, float $kg): array
    {
        $u = $this->usage($center);
        $out = [];
        if ($u['today']['capacity_kg'] && $u['today']['used_kg'] + $kg > $u['today']['capacity_kg']) {
            $out[] = 'This goes over today\'s processing capacity ('.round($u['today']['used_kg'] + $kg).' of '.round($u['today']['capacity_kg']).' kg).';
        }
        if ($u['storage']['capacity_kg'] && $u['storage']['used_kg'] + $kg > $u['storage']['capacity_kg']) {
            $out[] = 'This goes over the storage capacity ('.round($u['storage']['used_kg'] + $kg).' of '.round($u['storage']['capacity_kg']).' kg waiting).';
        }

        return $out;
    }

    /** @return array{used_kg: float, capacity_kg: ?float, percent: ?int, state: string, label: string} */
    private function part(float $used, float $capacity): array
    {
        if ($capacity <= 0) {
            return ['used_kg' => round($used, 2), 'capacity_kg' => null, 'percent' => null, 'state' => 'not_set', 'label' => 'Not set'];
        }
        $percent = (int) round($used / $capacity * 100);
        $warn = (int) config('ecocycle.recycling_centers.capacity_warning_percent');

        return [
            'used_kg' => round($used, 2), 'capacity_kg' => round($capacity, 2), 'percent' => $percent,
            'state' => $percent >= 100 ? 'full' : ($percent >= $warn ? 'warning' : 'ok'),
            'label' => $percent >= 100 ? 'At or over capacity' : ($percent >= $warn ? 'Nearly full' : 'OK'),
        ];
    }
}
