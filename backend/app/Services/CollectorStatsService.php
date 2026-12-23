<?php

namespace App\Services;

use App\Enums\CollectionStatus;
use App\Enums\VerificationStatus;
use App\Models\Collection as CollectionRun;
use App\Models\Collector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Daily collection statistics (STEP 11). A day is a service day in
 * ecocycle.collection.timezone (Asia/Dhaka): pickups count towards the day they were
 * scheduled for, which is a local date. Timestamps are stored in UTC, so "today" is
 * worked out in that timezone, never from the server clock's date.
 *
 * Per day: due (not cancelled), open, completed (collected, partly collected or
 * delivered), failed (missed or failed), weight in kg collected, proofs verified, proofs
 * awaiting a check, and completion rate = completed / (completed + failed).
 */
class CollectorStatsService
{
    private const COMPLETED = ['collected', 'partially_collected', 'delivered'];

    private const FAILED = ['missed', 'failed'];

    /** Today's service date, e.g. 2027-01-05 at 00:30 Dhaka even though UTC is still the 4th. */
    public function today(): Carbon
    {
        return Carbon::now(config('ecocycle.collection.timezone'))->startOfDay();
    }

    /** Parse ?date=Y-m-d as a service date (default today). */
    public function date(?string $value): Carbon
    {
        return $value ? Carbon::createFromFormat('Y-m-d', $value, config('ecocycle.collection.timezone'))->startOfDay() : $this->today();
    }

    /** @return array<string, mixed> */
    public function forCollector(Collector $collector, Carbon $date): array
    {
        $from = $date->copy()->subDays(6);
        $rows = $this->rows($from, $date, $collector->id)->get($collector->id, collect());

        return [
            'date' => $date->toDateString(),
            'timezone' => config('ecocycle.collection.timezone'),
            'day' => $this->summarise($rows->where('day', $date->toDateString())),
            'last_7_days' => collect(range(6, 0))->map(function ($back) use ($date, $rows) {
                $day = $date->copy()->subDays($back)->toDateString();

                return ['date' => $day] + $this->summarise($rows->where('day', $day));
            })->values(),
        ];
    }

    /** @return array<string, mixed> team totals for the day plus one row per collector */
    public function forTeam(Carbon $date): array
    {
        $rows = $this->rows($date, $date);
        // Every verified collector gets a row (zeros on a quiet day), plus anyone who had pickups.
        $collectors = Collector::query()->with('user')
            ->where(fn ($q) => $q->where('verification_status', VerificationStatus::Verified->value)->orWhereIn('id', $rows->keys()))
            ->get();

        return [
            'date' => $date->toDateString(),
            'timezone' => config('ecocycle.collection.timezone'),
            'totals' => $this->summarise($rows->flatten(1)),
            'collectors' => $collectors->map(fn (Collector $c) => [
                'collector_id' => $c->id,
                'name' => $c->user?->name,
                'employee_code' => $c->employee_code,
                'availability_status' => $c->availability_status?->value,
            ] + $this->summarise($rows->get($c->id, collect())))->sortByDesc('due')->values(),
        ];
    }

    /**
     * Runs scheduled between two service dates, grouped by collector.
     *
     * @return Collection<int|string, Collection<int, array{day: string, status: string, weight: float, proof: ?string}>>
     */
    private function rows(Carbon $from, Carbon $to, ?int $collectorId = null): Collection
    {
        return CollectionRun::query()
            ->whereDate('scheduled_date', '>=', $from->toDateString())
            ->whereDate('scheduled_date', '<=', $to->toDateString())
            ->where('collection_status', '!=', CollectionStatus::Cancelled->value)
            ->when($collectorId, fn ($q) => $q->where('collector_id', $collectorId))
            ->get(['collector_id', 'scheduled_date', 'collection_status', 'actual_weight', 'verification_status'])
            ->map(fn (CollectionRun $r) => [
                'collector_id' => $r->collector_id,
                'day' => $r->scheduled_date->toDateString(),
                'status' => $r->collection_status->value,
                'weight' => (float) $r->actual_weight,
                'proof' => $r->verification_status?->value,
            ])
            ->groupBy('collector_id');
    }

    /** @return array<string, int|float|null> */
    private function summarise(Collection $rows): array
    {
        $completed = $rows->whereIn('status', self::COMPLETED);
        $failed = $rows->whereIn('status', self::FAILED)->count();
        $done = $completed->count() + $failed;

        return [
            'due' => $rows->count(),
            'open' => $rows->whereIn('status', CollectionStatus::activeValues())->count(),
            'completed' => $completed->count(),
            'failed' => $failed,
            'weight_kg' => round($completed->sum('weight'), 2),
            'verified' => $rows->where('proof', VerificationStatus::Verified->value)->count(),
            'awaiting_check' => $rows->where('proof', VerificationStatus::Pending->value)->count(),
            'completion_rate' => $done === 0 ? null : round($completed->count() / $done, 4),
        ];
    }
}
