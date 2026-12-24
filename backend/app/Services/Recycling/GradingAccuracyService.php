<?php

namespace App\Services\Recycling;

use App\Enums\SubmissionStatus;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmissionItem;
use App\Models\WasteCategory;
use App\Services\VisionClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The AI grading accuracy page for admins (STEP 18, Part B). Counts only materials graded by
 * staff in completed submissions. Without a grading model it shows how many center photos are
 * collected per material and grade, and how many are still needed before training makes sense.
 *
 * Step 18 follow-up: progress counts photos, lots and places per material and grade against the target
 * (config ecocycle.recycling.grading_target), from two sources: center photos graded in EcoCycle
 * (a lot is one submission, a place one center) and the owner's own graded photos, imported with
 * ml/scripts/import_grading_photos.py, which leaves a counts-only summary at OWN_SUMMARY.
 */
class GradingAccuracyService
{
    public const OWN_SUMMARY = 'grading/own-progress.json';

    private const GRADES = ['A', 'B', 'C'];

    public function __construct(private readonly VisionClient $vision) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $graded = RecyclingSubmissionItem::query()
            ->join('recycling_submissions as s', 's.id', '=', 'recycling_submission_items.recycling_submission_id')
            ->join('waste_categories as c', 'c.id', '=', 'recycling_submission_items.waste_category_id')
            ->where('s.status', SubmissionStatus::Completed->value)
            ->whereIn('recycling_submission_items.grade', ['A', 'B', 'C']);

        $center = (clone $graded)->join('recycling_item_photos as p', 'p.recycling_submission_item_id', '=', 'recycling_submission_items.id')
            ->where('p.taken_by', RecyclingItemPhoto::CENTER)
            ->groupBy('c.slug', 'recycling_submission_items.grade')
            ->get([DB::raw('c.slug as material'), DB::raw('recycling_submission_items.grade as grade'), DB::raw('COUNT(p.id) as photos'),
                DB::raw('COUNT(DISTINCT s.id) as lots'), DB::raw('COUNT(DISTINCT s.recycling_center_id) as places')])
            ->groupBy('material')
            ->map(fn ($rows) => collect(self::GRADES)->mapWithKeys(fn ($g) => [$g => $this->counts($rows->firstWhere('grade', $g))])->all())
            ->all();
        $own = $this->ownPhotos();
        $target = $this->target();
        $names = WasteCategory::query()->whereIn('slug', array_keys($center + $own['materials']))->pluck('name', 'slug');
        $collected = collect(array_keys($center + $own['materials']))->sort()->map(function ($slug) use ($center, $own, $target, $names) {
            $grades = collect(self::GRADES)->mapWithKeys(function ($g) use ($slug, $center, $own, $target) {
                $c = $center[$slug][$g] ?? $this->counts(null);
                $o = $own['materials'][$slug][$g] ?? $this->counts(null);
                // Places from the two sources are added: own photos come from your own places.
                $t = ['photos' => $c['photos'] + $o['photos'], 'lots' => $c['lots'] + $o['lots'], 'places' => $c['places'] + $o['places']];
                $missing = array_filter(['photos' => max(0, $target['photos'] - $t['photos']), 'lots' => max(0, $target['lots'] - $t['lots']), 'places' => max(0, $target['places'] - $t['places'])]);

                return [$g => ['center' => $c, 'own' => $o, 'total' => $t, 'missing' => $missing, 'ready' => $missing === []]];
            });

            return ['material' => $slug, 'name' => $names[$slug] ?? $slug, 'grades' => $grades,
                'photos' => $grades->map(fn ($x) => $x['total']['photos']), 'still_needed' => $grades->map(fn ($x) => $x['missing']['photos'] ?? 0),
                'ready_for_training' => $grades->every(fn ($x) => $x['ready'])];
        })->values();

        $suggested = (clone $graded)->where('recycling_submission_items.ai_suggestion_shown', true)->whereNotNull('recycling_submission_items.ai_suggested_grade');
        $confusion = (clone $suggested)->groupBy('recycling_submission_items.ai_suggested_grade', 'recycling_submission_items.grade')
            ->get([DB::raw('recycling_submission_items.ai_suggested_grade as suggested'), DB::raw('recycling_submission_items.grade as final'), DB::raw('COUNT(*) as n')]);
        $byModel = (clone $suggested)->groupBy('recycling_submission_items.ai_model')
            ->get([DB::raw('recycling_submission_items.ai_model as model'), DB::raw('COUNT(*) as n'), DB::raw('SUM(recycling_submission_items.ai_agreed = 1) as agreed')])
            ->map(fn ($r) => ['model' => $r->model ?? 'unknown', 'suggestions' => (int) $r->n, 'agreed' => (int) $r->agreed, 'agreement_percent' => $r->n ? round($r->agreed / $r->n * 100, 1) : null]);
        $byMaterial = (clone $suggested)->groupBy('c.slug', 'c.name')
            ->get([DB::raw('c.slug as material'), DB::raw('c.name as name'), DB::raw('COUNT(*) as n'), DB::raw('SUM(recycling_submission_items.ai_agreed = 1) as agreed')])
            ->map(fn ($r) => ['material' => $r->material, 'name' => $r->name, 'suggestions' => (int) $r->n, 'agreed' => (int) $r->agreed, 'agreement_percent' => $r->n ? round($r->agreed / $r->n * 100, 1) : null]);
        $total = (int) $suggested->count();
        $agreed = (int) (clone $suggested)->where('recycling_submission_items.ai_agreed', true)->count();

        return [
            'grading_enabled' => (bool) config('services.vision.grading_enabled'),
            'grader' => $this->grader(),
            'graded_materials' => (int) (clone $graded)->count(),
            'photos' => ['collected' => $collected, 'needed_per_grade' => $target['photos'], 'target' => $target, 'own_summary_updated_at' => $own['updated_at']],
            'suggestions' => $total,
            'agreement_percent' => $total ? round($agreed / $total * 100, 1) : null,
            'confusion' => collect(['A', 'B', 'C'])->mapWithKeys(fn ($s) => [$s => collect(['A', 'B', 'C', 'rejected'])
                ->mapWithKeys(fn ($f) => [$f => (int) ($confusion->first(fn ($r) => $r->suggested === $s && $r->final === $f)->n ?? 0)])]),
            'by_model' => $byModel->values(),
            'by_material' => $byMaterial->values(),
        ];
    }

    /** @return array{photos: int, lots: int, places: int} */
    private function counts(mixed $row): array
    {
        return ['photos' => (int) ($row->photos ?? $row['photos'] ?? 0), 'lots' => (int) ($row->lots ?? $row['lots'] ?? 0), 'places' => (int) ($row->places ?? $row['places'] ?? 0)];
    }

    /** @return array{photos: int, lots: int, places: int} */
    private function target(): array
    {
        $t = (array) config('ecocycle.recycling.grading_target');

        return ['photos' => (int) ($t['photos'] ?? 200), 'lots' => (int) ($t['lots'] ?? 50), 'places' => (int) ($t['places'] ?? 3)];
    }

    /**
     * The owner's imported photos: counts only (no files, names or place codes), read defensively.
     *
     * @return array{materials: array<string, array<string, array{photos: int, lots: int, places: int}>>, updated_at: ?string}
     */
    private function ownPhotos(): array
    {
        $disk = Storage::disk('local');
        $data = $disk->exists(self::OWN_SUMMARY) ? json_decode((string) $disk->get(self::OWN_SUMMARY), true) : null;
        $out = ['materials' => [], 'updated_at' => null];
        if (! is_array($data) || ! is_array($data['materials'] ?? null)) {
            return $out;
        }
        foreach ($data['materials'] as $slug => $grades) {
            if (! is_string($slug) || ! preg_match('/^[a-z][a-z-]{1,40}$/', $slug) || ! is_array($grades)) {
                continue;
            }
            foreach (self::GRADES as $g) {
                if (is_array($grades[$g] ?? null)) {
                    $out['materials'][$slug][$g] = array_map(fn ($n) => max(0, (int) $n), $this->counts($grades[$g]));
                }
            }
        }
        $out['updated_at'] = is_string($data['updated_at'] ?? null) ? substr($data['updated_at'], 0, 32) : null;

        return $out;
    }

    /** @return array{loaded: bool, model: ?string, materials: list<string>}|null null = vision service unreachable */
    private function grader(): ?array
    {
        if (! $this->vision->enabled()) {
            return null;
        }
        try {
            $h = $this->vision->health();
        } catch (Throwable) {
            return null;
        }

        return ['loaded' => (bool) ($h['grader'] ?? false), 'model' => isset($h['grader_version']) ? (string) $h['grader_version'] : null,
            'materials' => array_values(array_map('strval', (array) ($h['grader_materials'] ?? [])))];
    }
}
