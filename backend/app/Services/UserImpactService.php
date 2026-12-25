<?php

namespace App\Services;

use App\Enums\CollectionRequestStatus;
use App\Enums\LedgerDirection;
use App\Enums\RewardStatus;
use App\Enums\RewardType;
use App\Models\CollectionRequest;
use App\Models\RecyclingTransaction;
use App\Models\Reward;
use App\Models\User;
use App\Models\WasteTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * A user's own figures for the dashboard, "My waste" and "Rewards": waste handed over
 * (waste_transactions), how much of it was recycled (recycling_transactions of their
 * collections), the estimated CO2 saved, and the points ledger (rewards).
 * Days and months follow the collection timezone (Asia/Dhaka).
 */
class UserImpactService
{
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('ecocycle.collection.timezone'));
    }

    /** Waste (kg), recycled (kg), CO2 (kg) and points between two moments. @return array<string, float|int> */
    public function totals(User $user, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $waste = WasteTransaction::query()->forUser($user)
            ->when($from, fn ($q) => $q->where('transaction_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('transaction_date', '<', $to));
        $recycled = (float) $this->recyclingFor($waste)->sum('recycled_weight');
        $inPeriod = Reward::query()->where('user_id', $user->id)->where('status', RewardStatus::Approved->value)
            ->when($from, fn ($q) => $q->where('awarded_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('awarded_at', '<', $to));
        // STEP 19: points taken back after a correction lower what was earned.
        $points = max(0, (int) (clone $inPeriod)->where('transaction_type', LedgerDirection::Credit->value)->sum('points')
            - (int) (clone $inPeriod)->where('transaction_type', LedgerDirection::Debit->value)->where('reward_type', RewardType::Reversal->value)->sum('points'));

        return [
            'collected_kg' => round((float) (clone $waste)->sum('quantity'), 2),
            'recycled_kg' => round($recycled, 2),
            'co2_saved_kg' => round($recycled * (float) config('ecocycle.impact.co2_kg_per_kg_recycled'), 2),
            'points_earned' => $points,
        ];
    }

    /** This month and last month, with the change in percent (null when last month was 0). @return array<string, mixed> */
    public function monthImpact(User $user): array
    {
        $start = $this->now()->startOfMonth();
        $current = $this->totals($user, $start, $start->addMonth());
        $previous = $this->totals($user, $start->subMonth(), $start);

        return [
            'month' => $start->format('Y-m'),
            'current' => $current,
            'previous' => $previous,
            'change_percent' => collect($current)->map(fn ($v, $k) => $previous[$k] > 0 ? (int) round(($v - $previous[$k]) / $previous[$k] * 100) : null)->all(),
        ];
    }

    /** "My waste": totals, by category, per day for the last `$days`, per month for the last 6 months. @return array<string, mixed> */
    public function waste(User $user, int $days = 7): array
    {
        $now = $this->now();
        $tz = config('ecocycle.collection.timezone');
        $rows = WasteTransaction::query()->forUser($user)->with('category:id,name,slug')->get(['id', 'waste_category_id', 'quantity', 'unit', 'transaction_date']);

        $byCategory = $rows->groupBy('waste_category_id')->map(fn ($g) => [
            'slug' => $g->first()->category?->slug,
            'name' => $g->first()->category?->name ?? 'Other',
            'kg' => round((float) $g->sum('quantity'), 2),
            'count' => $g->count(),
        ])->sortByDesc('kg')->values();

        $daily = collect(range($days - 1, 0))->map(function ($ago) use ($rows, $now, $tz) {
            $day = $now->subDays($ago)->toDateString();
            $onDay = $rows->filter(fn ($r) => $r->transaction_date->setTimezone($tz)->toDateString() === $day);

            return ['date' => $day, 'by_category' => $onDay->groupBy(fn ($r) => $r->category?->slug ?? 'other')->map(fn ($g) => round((float) $g->sum('quantity'), 2))];
        })->values();

        $monthly = collect(range(5, 0))->map(function ($ago) use ($rows, $now, $tz) {
            $month = $now->startOfMonth()->subMonths($ago)->format('Y-m');

            return ['month' => $month, 'kg' => round((float) $rows->filter(fn ($r) => $r->transaction_date->setTimezone($tz)->format('Y-m') === $month)->sum('quantity'), 2)];
        })->values();

        return [
            'totals' => $this->totals($user),
            'this_month' => $this->monthImpact($user),
            'by_category' => $byCategory,
            'daily' => $daily,
            'monthly' => $monthly,
            'co2_factor' => (float) config('ecocycle.impact.co2_kg_per_kg_recycled'),
        ];
    }

    public function wasteEntries(User $user, int $perPage = 15): LengthAwarePaginator
    {
        return WasteTransaction::query()->forUser($user)
            ->with(['category:id,name,slug', 'item:id,name', 'collection:id,collection_request_id'])
            ->latest('transaction_date')->latest('id')
            ->paginate($perPage);
    }

    /** Balance, level and what the points came from. @return array<string, mixed> */
    public function rewards(User $user): array
    {
        $balance = $user->rewardPointsBalance();
        $approved = Reward::query()->where('user_id', $user->id)->where('status', RewardStatus::Approved->value);
        // STEP 19: earned = credits minus points taken back (reversals); spent = real redemptions only.
        $earned = app(RewardService::class)->earned($user);
        $spent = (int) (clone $approved)->where('transaction_type', LedgerDirection::Debit->value)->where('reward_type', '!=', RewardType::Reversal->value)->sum('points');

        $levels = config('ecocycle.rewards.levels');
        $index = 0;
        foreach ($levels as $i => $level) {
            if ($earned >= $level['points']) {
                $index = $i;
            }
        }
        $next = $levels[$index + 1] ?? null;

        return [
            'balance' => $balance,
            'earned_total' => $earned,
            'spent_total' => $spent,
            'pending' => (int) Reward::query()->where('user_id', $user->id)->where('status', RewardStatus::Pending->value)->sum('points'),
            'level' => [
                'name' => $levels[$index]['name'],
                'number' => $index + 1,
                'from' => $levels[$index]['points'],
                'next_name' => $next['name'] ?? null,
                'next_at' => $next['points'] ?? null,
                'progress_percent' => $next ? (int) min(100, round(($earned - $levels[$index]['points']) / ($next['points'] - $levels[$index]['points']) * 100)) : 100,
            ],
            'levels' => $levels,
            'by_type' => (clone $approved)->where('transaction_type', LedgerDirection::Credit->value)
                ->selectRaw('reward_type, SUM(points) as points, COUNT(*) as entries')->groupBy('reward_type')
                ->get()->map(fn ($r) => ['type' => $r->reward_type?->value ?? $r->reward_type, 'label' => $r->reward_type?->label() ?? (string) $r->reward_type, 'points' => (int) $r->points, 'entries' => (int) $r->entries])
                ->sortByDesc('points')->values(),
        ];
    }

    public function ledger(User $user, ?string $direction = null, int $perPage = 15): LengthAwarePaginator
    {
        return Reward::query()->where('user_id', $user->id)
            ->when($direction, fn ($q) => $q->where('transaction_type', $direction))
            ->latest('awarded_at')->latest('id')
            ->paginate($perPage);
    }

    /** The resident's next pickups (booked, not yet done). @return \Illuminate\Support\Collection<int, CollectionRequest> */
    public function upcomingPickups(User $user, int $limit = 3)
    {
        return CollectionRequest::query()->where('user_id', $user->id)
            ->whereIn('status', [CollectionRequestStatus::Pending->value, CollectionRequestStatus::Approved->value, CollectionRequestStatus::Scheduled->value, CollectionRequestStatus::Assigned->value, CollectionRequestStatus::InProgress->value])
            ->whereDate('requested_date', '>=', $this->now()->toDateString())
            ->with(['category:id,name,slug', 'timeSlot', 'address'])
            ->orderBy('requested_date')->limit($limit)->get();
    }

    /**
     * The Impact page: all-time and this-month totals, recycling rate, everyday equivalents,
     * six months of trend, recycling by material, and the community's month for context.
     *
     * @return array<string, mixed>
     */
    public function impact(User $user): array
    {
        $now = $this->now();
        $co2 = (float) config('ecocycle.impact.co2_kg_per_kg_recycled');
        $totals = $this->totals($user);
        $start = $now->startOfMonth();

        $recycling = $this->recyclingFor(WasteTransaction::query()->forUser($user))->with('category:id,name,slug')->get();

        $monthly = collect(range(5, 0))->map(function ($ago) use ($user, $start) {
            $from = $start->subMonths($ago);
            $t = $this->totals($user, $from, $from->addMonth());

            return ['month' => $from->format('Y-m'), 'collected_kg' => $t['collected_kg'], 'recycled_kg' => $t['recycled_kg'], 'co2_saved_kg' => $t['co2_saved_kg']];
        })->values();

        $community = $this->communityMonth($start, $start->addMonth());
        $mine = $this->totals($user, $start, $start->addMonth());

        return [
            'totals' => $totals + [
                'recycling_rate_percent' => $totals['collected_kg'] > 0 ? (int) round($totals['recycled_kg'] / $totals['collected_kg'] * 100) : null,
                'landfill_diverted_kg' => $totals['recycled_kg'],
            ],
            'this_month' => $mine,
            'equivalents' => [
                'tree_years' => round($totals['co2_saved_kg'] / max(0.01, (float) config('ecocycle.impact.tree_co2_kg_per_year')), 1),
                'car_km' => (int) round($totals['co2_saved_kg'] / max(0.001, (float) config('ecocycle.impact.car_co2_kg_per_km'))),
            ],
            'monthly' => $monthly,
            'by_material' => $recycling->groupBy('waste_category_id')->map(fn ($g) => [
                'slug' => $g->first()->category?->slug,
                'name' => $g->first()->category?->name ?? 'Other',
                'recycled_kg' => round((float) $g->sum('recycled_weight'), 2),
                'co2_saved_kg' => round((float) $g->sum('recycled_weight') * $co2, 2),
            ])->sortByDesc('recycled_kg')->values(),
            'community' => $community + [
                'my_share_percent' => $community['collected_kg'] > 0 ? round($mine['collected_kg'] / $community['collected_kg'] * 100, 1) : null,
            ],
            'factors' => [
                'co2_kg_per_kg_recycled' => $co2,
                'tree_co2_kg_per_year' => (float) config('ecocycle.impact.tree_co2_kg_per_year'),
                'car_co2_kg_per_km' => (float) config('ecocycle.impact.car_co2_kg_per_km'),
            ],
        ];
    }

    /**
     * The processing records behind the user's ledger rows: through a pickup (collection_id,
     * as before) or, since STEP 18, through a submitted material (recycling_submission_item_id).
     * A pickup submission's records carry only the item key, so nothing is counted twice.
     */
    private function recyclingFor($waste)
    {
        $collectionIds = (clone $waste)->whereNotNull('collection_id')->pluck('collection_id');
        $itemIds = (clone $waste)->whereNotNull('recycling_submission_item_id')->pluck('recycling_submission_item_id');

        return RecyclingTransaction::query()->where(fn ($q) => $q->whereIn('collection_id', $collectionIds)->orWhereIn('recycling_submission_item_id', $itemIds));
    }

    /** Everyone's waste and recycling in a period (no personal data). @return array<string, float|int> */
    private function communityMonth(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $waste = WasteTransaction::query()->where('transaction_date', '>=', $from)->where('transaction_date', '<', $to);
        $recycled = (float) RecyclingTransaction::query()->where('transaction_date', '>=', $from)->where('transaction_date', '<', $to)->sum('recycled_weight');

        return [
            'collected_kg' => round((float) (clone $waste)->sum('quantity'), 2),
            'recycled_kg' => round($recycled, 2),
            'co2_saved_kg' => round($recycled * (float) config('ecocycle.impact.co2_kg_per_kg_recycled'), 2),
            'households' => (int) (clone $waste)->distinct()->count('user_id'),
        ];
    }
}
