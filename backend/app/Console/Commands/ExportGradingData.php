<?php

namespace App\Console\Commands;

use App\Enums\SubmissionStatus;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmissionItem;
use App\Services\Recycling\RecyclingSubmissionService;
use App\Support\SafeCsv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * STEP 18, Part C: exports center photos with the final staff grade as a grading dataset:
 * <dir>/<material>/<A|B|C>/<group>_<photo>.<ext> plus <dir>/labels.csv.
 *
 * - Only photos taken AT THE CENTER, of materials graded A, B or C by staff, in COMPLETED submissions.
 * - Rows where staff saw the AI suggestion before choosing are marked and left out by default
 *   (--include-influenced to keep them), so a model never learns from its own suggestions.
 * - All photos of one submission share one random group id, so the same waste never lands in
 *   both training and test data (train_grader.py splits by group).
 * - No personal data: no names, codes, centers, dates or locations; only material, grade, group and an
 *   anonymous place code per center (a short hash, so lots can be counted per place: target 3 places).
 * Copy the folder to ml/data/grading and run ml/scripts/train_grader.py.
 */
class ExportGradingData extends Command
{
    protected $signature = 'vision:export-grading-data {--dir=grading-export : Folder on the private disk} {--include-influenced : Also export materials graded after the AI suggestion was shown}';

    protected $description = 'Export staff-graded center photos (A/B/C) for training the grading model';

    public function handle(): int
    {
        $disk = Storage::disk(RecyclingSubmissionService::DISK);
        $dir = trim((string) $this->option('dir'), '/');
        $keepInfluenced = (bool) $this->option('include-influenced');
        $groups = [];
        $rows = [];
        $skipped = 0;

        RecyclingSubmissionItem::query()
            ->whereIn('grade', ['A', 'B', 'C'])
            ->whereHas('submission', fn ($q) => $q->where('status', SubmissionStatus::Completed->value))
            ->whereHas('photos', fn ($q) => $q->where('taken_by', RecyclingItemPhoto::CENTER))
            ->with(['category:id,slug', 'submission:id,recycling_center_id', 'photos' => fn ($q) => $q->where('taken_by', RecyclingItemPhoto::CENTER)])
            ->chunkById(200, function ($items) use ($disk, $dir, $keepInfluenced, &$groups, &$rows, &$skipped) {
                foreach ($items as $item) {
                    if ($item->ai_shown_before_choice && ! $keepInfluenced) {
                        $skipped += $item->photos->count();

                        continue;
                    }
                    $group = $groups[$item->recycling_submission_id] ??= Str::lower(Str::random(12));
                    $material = (string) $item->category?->slug;
                    foreach ($item->photos as $photo) {
                        if (! $disk->exists($photo->path)) {
                            continue;
                        }
                        $ext = pathinfo($photo->path, PATHINFO_EXTENSION) ?: 'jpg';
                        $name = "{$group}_".Str::lower(Str::random(8)).".{$ext}";
                        $disk->put("{$dir}/{$material}/{$item->grade->value}/{$name}", $disk->get($photo->path));
                        $place = 'p'.strtr(substr(hash('sha256', config('app.key').'|center|'.$item->submission->recycling_center_id), 0, 8), '0123456789', 'ghijklmnop'); // letters only
                        $rows[] = ["{$material}/{$item->grade->value}/{$name}", $material, $item->grade->value, $group, $item->ai_shown_before_choice ? 'yes' : 'no', $place];
                    }
                }
            });

        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['file', 'material', 'grade', 'group', 'suggestion_seen_before_choice', 'place']);
        foreach ($rows as $row) {
            fputcsv($out, SafeCsv::row($row));
        }
        rewind($out);
        $disk->put("{$dir}/labels.csv", (string) stream_get_contents($out));

        $this->info(sprintf('Exported %d photo(s) in %d group(s) to storage/app/private/%s. Left out %d photo(s) graded after the AI suggestion was shown.',
            count($rows), count($groups), $dir, $skipped));
        $counts = collect($rows)->groupBy(fn ($r) => $r[1])->map(fn ($g) => $g->countBy(fn ($r) => $r[2]));
        foreach ($counts as $material => $byGrade) {
            $this->line("  {$material}: ".collect(['A', 'B', 'C'])->map(fn ($g) => "{$g}={$byGrade->get($g, 0)}")->implode(', '));
        }

        return self::SUCCESS;
    }
}
