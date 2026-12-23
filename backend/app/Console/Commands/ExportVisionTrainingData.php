<?php

namespace App\Console\Commands;

use App\Enums\WasteReportStatus;
use App\Models\WasteReport;
use App\Services\WasteReportImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Exports report photos with a trusted category as a classifier dataset:
 * <dir>/<category slug>/<report>_<image>.jpg. A photo's label is, in order:
 *  1. the category staff gave when correcting the AI (any report status), or
 *  2. the report's category once staff confirmed the report (verified or later).
 * Only the image and its category are written: no names, emails or locations.
 * Copy the folder to ml/data/raw/ecocycle and re-run the ml/ preparation and training.
 */
class ExportVisionTrainingData extends Command
{
    protected $signature = 'vision:export-training-data {--dir=training-export : Folder on the private disk} {--corrections-only : Only photos staff corrected}';

    protected $description = 'Export staff-confirmed and staff-corrected report photos for retraining the waste classifier';

    public function handle(): int
    {
        $confirmed = array_map(fn ($s) => $s->value, [WasteReportStatus::Verified, WasteReportStatus::Assigned, WasteReportStatus::InProgress, WasteReportStatus::Resolved, WasteReportStatus::Closed]);
        $disk = Storage::disk(WasteReportImageService::DISK);
        $dir = trim((string) $this->option('dir'), '/');
        $onlyCorrections = (bool) $this->option('corrections-only');
        $counts = ['corrected' => 0, 'confirmed' => 0];

        WasteReport::query()
            ->where(fn ($q) => $q
                ->whereHas('images.analysis', fn ($a) => $a->whereNotNull('corrected_category'))
                ->when(! $onlyCorrections, fn ($w) => $w->orWhere(fn ($c) => $c->whereIn('status', $confirmed)->whereNotNull('waste_category_id'))))
            ->with(['category' => fn ($q) => $q->withTrashed(), 'images.analysis'])
            ->chunkById(100, function ($reports) use ($disk, $dir, $confirmed, $onlyCorrections, &$counts) {
                foreach ($reports as $report) {
                    foreach ($report->images as $image) {
                        $corrected = $image->analysis?->corrected_category;
                        $label = $corrected ?? (! $onlyCorrections && in_array($report->status->value, $confirmed, true) ? $report->category?->slug : null);
                        if (! $label || ! $disk->exists($image->file_path)) {
                            continue;
                        }
                        $ext = pathinfo($image->file_path, PATHINFO_EXTENSION);
                        $disk->put("{$dir}/{$label}/r{$report->id}_i{$image->id}.{$ext}", $disk->get($image->file_path));
                        $counts[$corrected ? 'corrected' : 'confirmed']++;
                    }
                }
            });

        $this->info(sprintf('Exported %d photo(s) to storage/app/private/%s (%d staff-corrected, %d from confirmed reports).',
            array_sum($counts), $dir, $counts['corrected'], $counts['confirmed']));

        return self::SUCCESS;
    }
}
