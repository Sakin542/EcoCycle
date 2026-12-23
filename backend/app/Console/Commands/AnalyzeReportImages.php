<?php

namespace App\Console\Commands;

use App\Jobs\AnalyzeWasteReportImage;
use App\Models\WasteReportImage;
use App\Services\VisionClient;
use Illuminate\Console\Command;

/** Queues AI analysis for report photos that were uploaded before it existed, or that failed. */
class AnalyzeReportImages extends Command
{
    protected $signature = 'vision:analyze
        {--report= : Only photos of this report id}
        {--all : Re-analyse every photo, not just ones without a completed result}';

    protected $description = 'Queue AI analysis of waste report photos (runs on the "vision" queue)';

    public function handle(VisionClient $vision): int
    {
        if (! $vision->enabled()) {
            $this->error('VISION_URL and VISION_TOKEN are not set; the vision service is off.');

            return self::FAILURE;
        }

        $query = WasteReportImage::query()
            ->when($this->option('report'), fn ($q, $id) => $q->where('waste_report_id', $id))
            ->when(! $this->option('all'), fn ($q) => $q->whereDoesntHave('analysis', fn ($a) => $a->where('status', 'completed')));

        $count = 0;
        $query->select('id')->chunkById(200, function ($images) use (&$count) {
            foreach ($images as $image) {
                AnalyzeWasteReportImage::dispatch($image->id);
                $count++;
            }
        });

        $this->info("Queued {$count} photo(s) for analysis.");

        return self::SUCCESS;
    }
}
