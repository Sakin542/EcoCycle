<?php

namespace App\Services\SmartBins;

use App\Events\RecordChanged;
use App\Events\SmartBinChanged;
use App\Models\SmartBin;
use App\Services\SmartBins\Alerts\BinAlertQueue;
use App\Services\SmartBins\Estimation\FillEstimateService;
use Illuminate\Support\Facades\DB;

/**
 * Real-time smart bins (STEP 14). Collects bin changes made during a request or job and pushes
 * one `smart-bin.changed` per bin after the transaction commits (never for rolled-back
 * changes). A WebSocket server that is down never breaks the request (rescue).
 */
class SmartBinBroadcaster
{
    /** @var array<int, array<string, true>> */
    private array $pending = [];

    private bool $scheduled = false;

    public function touched(?int $binId, string $part): void
    {
        if (! $binId) {
            return;
        }
        $this->pending[$binId][$part] = true;
        // STEP 16: any saved change to the bin may open or resolve alerts (checked after commit).
        // Alerts, tasks and estimates themselves never do.
        if (! in_array($part, ['alert', 'task', 'estimate'], true)) {
            app(BinAlertQueue::class)->touched($binId);
        }
        if (! $this->scheduled) {
            $this->scheduled = true;
            DB::afterCommit(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->scheduled = false;
        if ($pending === []) {
            return;
        }
        $bins = SmartBin::withTrashed()->with(['openOverflow', 'fillEstimate', 'openProblems'])->withCount(['problemReports as open_problems_count' => fn ($q) => $q->whereIn('status', ['open', 'in_progress']), 'openAlerts as open_alerts_count'])
            ->whereKey(array_keys($pending))->get()->keyBy('id');
        foreach ($pending as $binId => $parts) {
            $bin = $bins[$binId] ?? null;
            rescue(fn () => event(new SmartBinChanged($binId, array_keys($parts), $bin ? $this->snapshot($bin) : null)));
            // STEP 15: residents' map refetches public bins (the payload has no level or history).
            if (! $bin || $bin->bin_type?->value !== 'household') {
                rescue(fn () => event(new RecordChanged('public-bins', $binId)));
            }
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(SmartBin $bin): array
    {
        $condition = $bin->condition();

        return [
            'id' => $bin->id,
            'bin_code' => $bin->bin_code,
            'status' => $bin->status?->value,
            'status_label' => $bin->status?->label(),
            'condition' => $condition->value,
            'condition_label' => $condition->label(),
            'fill_percentage' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
            'last_reading_at' => $bin->last_reading_at?->toIso8601String(),
            'last_emptied_at' => $bin->last_emptied_at?->toIso8601String(),
            'open_problems_count' => (int) $bin->open_problems_count,
            'open_alerts_count' => (int) $bin->open_alerts_count,
            'freshness' => $bin->freshness()?->value,
            'freshness_label' => $bin->freshness()?->label(),
            // STEP 15: the estimate (never a reading) and residents' reports waiting, for live cards.
            'estimate' => app(FillEstimateService::class)->present($bin, $bin->fillEstimate),
            'waiting_reports_count' => $bin->openProblems->filter(fn ($p) => $p->awaitingReview())->sum('reporter_count'),
            'archived' => $bin->trashed(),
        ];
    }
}
