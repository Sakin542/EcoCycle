<?php

namespace App\Services\Recycling;

use App\Enums\MaterialGrade;
use App\Enums\PhotoCheckResult;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingItemPhotoAnalysis;
use App\Models\RecyclingSubmissionItem;
use App\Services\VisionClient;

/**
 * The AI grade suggestion for one material (STEP 18, Part B), for center staff only.
 *
 * A suggestion exists only when ALL hold: grading is switched on (VISION_GRADING_ENABLED), a
 * trained grading model answered for the photos (grade_probabilities saved by the job), the
 * photo check is "ok", and the averaged confidence reaches VISION_GRADE_THRESHOLD. Center photos
 * are preferred; with several photos the probabilities are averaged. Only A, B or C, never
 * "rejected", and never saved as the grade: staff always press the grade themselves.
 * There is no rule-based or invented fallback: without a model the answer is "no AI grade".
 */
class GradeSuggestionService
{
    public const SUGGESTION = 'suggestion';

    public const NOT_SURE = 'not_sure';

    public const NONE = 'none';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(private readonly VisionClient $vision) {}

    /** @return array{grade: string, confidence: float, model: ?string}|null */
    public function forItem(RecyclingSubmissionItem $item): ?array
    {
        $s = $this->state($item);

        return $s['state'] === self::SUGGESTION ? ['grade' => $s['grade'], 'confidence' => $s['confidence'], 'model' => $s['model']] : null;
    }

    /**
     * What the counter screen says.
     *
     * @return array{state: string, message: string, grade: ?string, confidence: ?float, model: ?string, photos: int}
     */
    public function state(RecyclingSubmissionItem $item): array
    {
        $out = fn (string $state, string $message, ?string $grade = null, ?float $conf = null, ?string $model = null, int $n = 0) => [
            'state' => $state, 'message' => $message, 'grade' => $grade, 'confidence' => $conf, 'model' => $model, 'photos' => $n,
        ];
        if (! $this->vision->enabled()) {
            return $out(self::UNAVAILABLE, 'AI check is not available.');
        }
        $photos = $item->relationLoaded('photos') ? $item->photos : $item->photos()->with('analysis')->get();
        $photos->loadMissing('analysis');
        $done = $photos->filter(fn (RecyclingItemPhoto $p) => $p->analysis?->status === RecyclingItemPhotoAnalysis::COMPLETED);
        if ($photos->isNotEmpty() && $done->isEmpty() && $photos->every(fn ($p) => $p->analysis?->status === RecyclingItemPhotoAnalysis::FAILED)) {
            return $out(self::UNAVAILABLE, 'AI check is not available.');
        }
        if (! config('services.vision.grading_enabled')) {
            return $out(self::NONE, 'No AI grade yet. Please grade by hand.');
        }
        // Center photos first; resident photos only when the center took none.
        $center = $done->where('taken_by', RecyclingItemPhoto::CENTER);
        $use = ($center->isNotEmpty() ? $center : $done->where('taken_by', RecyclingItemPhoto::RESIDENT))
            ->filter(fn ($p) => is_array($p->analysis->grade_probabilities) && $p->analysis->grade_probabilities);
        if ($use->isEmpty()) {
            return $out(self::NONE, 'No AI grade yet. Please grade by hand.');
        }
        if ($use->contains(fn ($p) => $p->analysis->check_result !== PhotoCheckResult::Ok)) {
            return $out(self::NOT_SURE, 'Not sure. Please grade by hand.', n: $use->count());
        }
        $sum = array_fill_keys(MaterialGrade::suggestable(), 0.0);
        foreach ($use as $p) {
            foreach (MaterialGrade::suggestable() as $g) {
                $sum[$g] += (float) ($p->analysis->grade_probabilities[$g] ?? 0);
            }
        }
        $avg = array_map(fn ($v) => $v / $use->count(), $sum);
        arsort($avg);
        $grade = (string) array_key_first($avg);
        $conf = round((float) reset($avg), 4);
        $model = $use->first()->analysis->grader_model;
        if ($conf < (float) config('services.vision.grade_threshold')) {
            return $out(self::NOT_SURE, 'Not sure. Please grade by hand.', null, $conf, $model, $use->count());
        }

        return $out(self::SUGGESTION, sprintf('AI suggests grade %s (%d%%). Please check it.', $grade, (int) round($conf * 100)), $grade, $conf, $model, $use->count());
    }
}
