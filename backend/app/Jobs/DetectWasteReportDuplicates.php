<?php

namespace App\Jobs;

use App\Models\WasteReport;
use App\Services\DuplicateDetectionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Looks for possible duplicates of a newly submitted report (STEP 09). Suggestions only.
 * WasteReportService runs it after the HTTP response; it can also be queued.
 */
class DetectWasteReportDuplicates implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $reportId) {}

    public function handle(DuplicateDetectionService $detector): void
    {
        $report = WasteReport::find($this->reportId);
        if ($report) {
            $detector->detect($report);
        }
    }
}
