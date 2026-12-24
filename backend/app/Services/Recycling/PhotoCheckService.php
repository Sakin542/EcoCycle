<?php

namespace App\Services\Recycling;

use App\Enums\PhotoCheckResult;

/**
 * The photo check (STEP 18, Part B) with the EXISTING models, which know the material only
 * (9 categories, 16 items), not quality, dirt or water. It is a hint: it never blocks, rejects,
 * changes a material or chooses a grade.
 *
 * - different_material: confident (≥ services.vision.confident_threshold) and not the chosen one;
 * - mixed: a detected item of another category at ≥ ecocycle.recycling.mixed_min_confidence;
 * - unclear: not confident;
 * - ok: the rest.
 * The models are weaker for plastic, metal and general waste, so those answers use "may be".
 */
class PhotoCheckService
{
    /** Categories the models confuse more often: answers about them are worded carefully. */
    private const WEAK = ['plastic', 'metal', 'general-waste'];

    /**
     * @param  array{category: ?string, confidence: ?float}  $classification
     * @param  list<array{item: string, category: string, confidence: float}>  $detections
     * @return array{result: PhotoCheckResult, message: string}
     */
    public function check(string $chosen, array $classification, array $detections): array
    {
        $threshold = (float) config('services.vision.confident_threshold');
        $mixedMin = (float) config('ecocycle.recycling.mixed_min_confidence');
        $predicted = $classification['category'] ?? null;
        $confident = $predicted !== null && (float) ($classification['confidence'] ?? 0) >= $threshold;

        if ($confident && $predicted !== $chosen) {
            return ['result' => PhotoCheckResult::DifferentMaterial, 'message' => in_array($predicted, self::WEAK, true) || in_array($chosen, self::WEAK, true)
                ? 'This may be '.$this->name($predicted).'. Please check.'
                : 'This looks like '.$this->name($predicted).', not '.$this->name($chosen).'. Please check.'];
        }
        $others = collect($detections)->filter(fn ($d) => $d['category'] !== $chosen && (float) $d['confidence'] >= $mixedMin)
            ->pluck('category')->unique()->map(fn ($c) => $this->name($c))->values();
        if ($others->isNotEmpty()) {
            return ['result' => PhotoCheckResult::Mixed, 'message' => 'This may be mixed with other materials ('.$others->take(3)->implode(', ').'). Please check.'];
        }
        if (! $confident) {
            return ['result' => PhotoCheckResult::Unclear, 'message' => 'Not sure what this photo shows. Please check it by eye.'];
        }

        return ['result' => PhotoCheckResult::Ok, 'message' => in_array($chosen, self::WEAK, true)
            ? 'This may be '.$this->name($chosen).', as chosen.'
            : 'The photo matches '.$this->name($chosen).'.'];
    }

    /** What a resident may see: a friendly tip, never a grade or a confidence. */
    public function residentTip(?PhotoCheckResult $result): ?string
    {
        return match ($result) {
            PhotoCheckResult::Mixed => 'This may be mixed with other materials. Sorting them helps the center.',
            PhotoCheckResult::DifferentMaterial => 'This may be a different material than the one chosen. Please check before you go.',
            PhotoCheckResult::Unclear => 'Tip: a clear, close photo in good light helps the center.',
            default => null,
        };
    }

    private function name(string $slug): string
    {
        return match ($slug) {
            'e-waste' => 'e-waste',
            'general-waste' => 'general waste',
            default => str_replace('-', ' ', $slug),
        };
    }
}
