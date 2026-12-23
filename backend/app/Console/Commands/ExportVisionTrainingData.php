<?php

namespace App\Console\Commands;

use App\Enums\WasteReportStatus;
use App\Models\WasteReport;
use App\Services\WasteReportImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Exports photos of reports whose category staff have confirmed (verified or later)
 * as a classifier dataset: <dir>/<category slug>/<report>_<image>.jpg.
 * Only the image and its category are written: no names, emails or locations.
 * Copy the folder to ml/data/raw/ecocycle and re-run the ml/ preparation and training.
 */
class ExportVisionTrainingData extends Command
{
    protected $signature = 'vision:export-training-data {--dir=training-export : Folder on the private disk}';

    protected $description = 'Export staff-confirmed report photos for retraining the waste classifier';

    public function handle(): int
    {
        $confirmed = [WasteReportStatus::Verified, WasteReportStatus::Assigned, WasteReportStatus::InProgress, WasteReportStatus::Resolved, WasteReportStatus::Closed];
        $disk = Storage::disk(WasteReportImageService::DISK);
        $dir = trim((string) $this->option('dir'), '/');
        $count = 0;

        WasteReport::query()
            ->whereIn('status', array_map(fn ($s) => $s->value, $confirmed))
            ->whereNotNull('waste_category_id')
            ->with(['category' => fn ($q) => $q->withTrashed(), 'images'])
            ->chunkById(100, function ($reports) use ($disk, $dir, &$count) {
                foreach ($reports as $report) {
                    foreach ($report->images as $image) {
                        if (! $disk->exists($image->file_path)) {
                            continue;
                        }
                        $ext = pathinfo($image->file_path, PATHINFO_EXTENSION);
                        $disk->put("{$dir}/{$report->category->slug}/r{$report->id}_i{$image->id}.{$ext}", $disk->get($image->file_path));
                        $count++;
                    }
                }
            });

        $this->info("Exported {$count} photo(s) to storage/app/private/{$dir}.");

        return self::SUCCESS;
    }
}
