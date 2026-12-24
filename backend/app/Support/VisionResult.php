<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Cleans the vision service's answer before it is stored (shared by the waste report and the
 * recycling photo jobs). The answer is still external input: only the expected fields, in
 * range, with limited lengths and counts.
 */
final class VisionResult
{
    /** @return array{category: ?string, confidence: ?float, top: ?list<array{category: string, confidence: float}>} */
    public static function classification(mixed $c): array
    {
        if (! is_array($c)) {
            return ['category' => null, 'confidence' => null, 'top' => null];
        }
        $top = [];
        foreach (array_slice(is_array($c['top'] ?? null) ? $c['top'] : [], 0, 5) as $t) {
            if (is_array($t) && isset($t['category'], $t['confidence'])) {
                $top[] = ['category' => Str::limit((string) $t['category'], 40, ''), 'confidence' => self::unit($t['confidence'])];
            }
        }

        return [
            'category' => isset($c['category']) ? Str::limit((string) $c['category'], 40, '') : null,
            'confidence' => isset($c['confidence']) ? self::unit($c['confidence']) : null,
            'top' => $top ?: null,
        ];
    }

    /**
     * @return list<array{item: string, category: string, confidence: float, box: list<float>}>
     */
    public static function detections(mixed $detections): array
    {
        $clean = [];
        foreach (array_slice(is_array($detections) ? $detections : [], 0, 50) as $d) {
            if (! is_array($d) || ! isset($d['item'], $d['category'], $d['confidence'], $d['box']) || ! is_array($d['box']) || count($d['box']) !== 4) {
                continue;
            }
            $clean[] = [
                'item' => Str::limit((string) $d['item'], 40, ''),
                'category' => Str::limit((string) $d['category'], 40, ''),
                'confidence' => self::unit($d['confidence']),
                'box' => array_map(fn ($v) => self::unit($v), array_values($d['box'])),
            ];
        }

        return $clean;
    }

    /**
     * A grade answer from POST /grade: only A, B or C, probabilities summing to about 1.
     *
     * @return array{grade: ?string, confidence: ?float, probabilities: ?array<string, float>, model: ?string, reason: ?string}
     */
    public static function grade(mixed $g): array
    {
        $none = fn (?string $reason) => ['grade' => null, 'confidence' => null, 'probabilities' => null, 'model' => null, 'reason' => $reason];
        if (! is_array($g)) {
            return $none('The vision service sent no grade.');
        }
        $reason = isset($g['reason']) ? Str::limit((string) $g['reason'], 200, '') : null;
        $grade = isset($g['grade']) && in_array($g['grade'], ['A', 'B', 'C'], true) ? $g['grade'] : null;
        if (! $grade) {
            return $none($reason ?? 'No grade.');
        }
        $probs = [];
        foreach (['A', 'B', 'C'] as $k) {
            $probs[$k] = self::unit($g['probabilities'][$k] ?? 0);
        }
        $sum = array_sum($probs);
        if ($sum < 0.98 || $sum > 1.02) {
            return $none('The grade answer was not valid.');
        }

        return [
            'grade' => $grade,
            'confidence' => isset($g['confidence']) ? self::unit($g['confidence']) : $probs[$grade],
            'probabilities' => $probs,
            'model' => isset($g['model']) ? Str::limit((string) $g['model'], 60, '') : null,
            'reason' => null,
        ];
    }

    public static function model(mixed $name): ?string
    {
        return $name === null ? null : Str::limit((string) $name, 60, '');
    }

    private static function unit(mixed $v): float
    {
        return round(min(1, max(0, (float) $v)), 4);
    }
}
