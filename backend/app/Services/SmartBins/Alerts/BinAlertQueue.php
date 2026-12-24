<?php

namespace App\Services\SmartBins\Alerts;

use Illuminate\Support\Facades\DB;

/**
 * Bins whose alerts need checking (STEP 16). SmartBinBroadcaster reports every saved bin change
 * here; after the transaction commits (never for a rolled-back change) BinAlertService checks
 * each bin once. A failure is logged and never breaks the request; the 15-minute command
 * catches anything missed.
 */
class BinAlertQueue
{
    /** @var array<int, true> */
    private array $pending = [];

    private bool $scheduled = false;

    private bool $running = false;

    public function touched(?int $binId): void
    {
        if (! $binId || $this->running) {
            return;
        }
        $this->pending[$binId] = true;
        if (! $this->scheduled) {
            $this->scheduled = true;
            DB::afterCommit(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $ids = array_keys($this->pending);
        $this->pending = [];
        $this->scheduled = false;
        $this->running = true;
        try {
            foreach ($ids as $id) {
                rescue(fn () => app(BinAlertService::class)->evaluate($id));
            }
        } finally {
            $this->running = false;
        }
    }
}
