<?php

namespace App\Services;

use App\Contracts\ImageSimilarity;
use App\Enums\DuplicateDetectionMethod;
use App\Enums\DuplicateReviewStatus;
use App\Enums\ReportVerificationStatus;
use App\Models\User;
use App\Models\WasteReport;
use App\Models\WasteReportDuplicate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finds reports that may describe the same waste problem (STEP 09) and lets staff decide.
 *
 * Detection compares a report with others submitted within `window_days`:
 *  - location: great-circle distance; within `distance_meters` counts as nearby;
 *  - text: normalised word overlap (Jaccard) of title and description;
 *  - category and report type: a match raises the score a little;
 *  - photos: ImageSimilarity (none yet) may adjust the score, never decide on its own.
 * A pair is suggested only when it is nearby or the text is similar. Suggestions are
 * stored as pending rows in waste_report_duplicates; nothing is marked a duplicate, and
 * no report is rejected or removed, until a person confirms it.
 */
class DuplicateDetectionService
{
    private const EARTH_RADIUS_M = 6371000.0;

    /** Common words that say nothing about the place or the waste. */
    private const STOPWORDS = [
        'a', 'an', 'and', 'are', 'at', 'be', 'by', 'for', 'from', 'has', 'have', 'here', 'in', 'is', 'it', 'its',
        'near', 'next', 'of', 'on', 'or', 'our', 'the', 'there', 'this', 'to', 'very', 'was', 'with', 'we', 'been',
        'lot', 'lots', 'some', 'many', 'much', 'please', 'again', 'still', 'days', 'day', 'week', 'since',
    ];

    public function __construct(
        private readonly ImageSimilarity $images,
        private readonly WasteReportVerificationService $verification,
    ) {}

    /**
     * Runs detection for one report and stores (or refreshes) pending suggestions.
     * Pairs staff already reviewed are left as they are.
     *
     * @return Collection<int, WasteReportDuplicate>
     */
    public function detect(WasteReport $report): Collection
    {
        $config = config('ecocycle.duplicates');
        $found = collect();

        foreach ($this->candidates($report, $config) as $candidate) {
            $match = $this->compare($report, $candidate, $config);
            if ($match !== null) {
                $found->push([$candidate, $match]);
            }
        }

        return $found
            ->sortByDesc(fn ($pair) => $pair[1]['score'])
            ->take((int) $config['max_suggestions'])
            ->map(fn ($pair) => $this->store($report, $pair[0], $pair[1]))
            ->filter()
            ->values();
    }

    /** @return Collection<int, WasteReportDuplicate> every pair involving the report, newest first */
    public function pairsFor(WasteReport $report): Collection
    {
        return WasteReportDuplicate::query()
            ->involving($report->id)
            ->with([
                'original' => fn ($q) => $q->with(['category' => fn ($c) => $c->withTrashed(), 'images', 'user']),
                'duplicate' => fn ($q) => $q->with(['category' => fn ($c) => $c->withTrashed(), 'images', 'user']),
                'reviewer',
            ])
            ->orderByRaw("FIELD(review_status, 'pending') DESC")
            ->orderByDesc('similarity_score')
            ->orderByDesc('id')
            ->get();
    }

    public function find(int $id): WasteReportDuplicate
    {
        return WasteReportDuplicate::query()->with([
            'original' => fn ($q) => $q->with(['category' => fn ($c) => $c->withTrashed(), 'images', 'user']),
            'duplicate' => fn ($q) => $q->with(['category' => fn ($c) => $c->withTrashed(), 'images', 'user']),
            'reviewer',
        ])->findOrFail($id);
    }

    /**
     * A staff decision on a pair. Confirming marks the newer report a duplicate of the
     * original (through WasteReportVerificationService, which records and notifies);
     * both reports and all their evidence are kept.
     */
    public function review(WasteReportDuplicate $pair, User $actor, DuplicateReviewStatus $decision, ?string $notes): WasteReportDuplicate
    {
        if ($decision === DuplicateReviewStatus::Pending) {
            throw ValidationException::withMessages(['decision' => 'Choose a decision: confirm duplicate, separate incidents or related reports.']);
        }
        if ($pair->review_status === DuplicateReviewStatus::Confirmed) {
            throw ValidationException::withMessages(['decision' => 'This pair is already confirmed as a duplicate. Confirmed decisions are final.']);
        }
        if ($pair->review_status === $decision) {
            throw ValidationException::withMessages(['decision' => "This pair is already marked: {$decision->label()}."]);
        }

        DB::transaction(function () use ($pair, $actor, $decision, $notes) {
            $pair = WasteReportDuplicate::query()->lockForUpdate()->findOrFail($pair->id);

            if ($decision === DuplicateReviewStatus::Confirmed) {
                $duplicate = WasteReport::query()->lockForUpdate()->findOrFail($pair->duplicate_report_id);
                $original = WasteReport::query()->findOrFail($pair->original_report_id);
                $this->verification->markDuplicate($duplicate, $original, $actor, $notes);
            }

            $pair->forceFill([
                'review_status' => $decision,
                'reviewed_by' => $actor->id,
                'review_notes' => $notes ?: null,
                'reviewed_at' => now(),
            ])->save();
        });

        return $this->find($pair->id);
    }

    /**
     * Word overlap of two texts after normalising (lower case, punctuation and common
     * words removed, simple plural folding): 0 … 1.
     */
    public function textSimilarity(?string $a, ?string $b): float
    {
        $left = $this->tokens($a);
        $right = $this->tokens($b);
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $shared = count(array_intersect($left, $right));
        $all = count(array_unique(array_merge($left, $right)));

        return $all === 0 ? 0.0 : $shared / $all;
    }

    /** Great-circle distance in metres (haversine). */
    public function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($h)));
    }

    // -------------------------------------------------------------- helpers

    /**
     * Reports in the time window and inside a bounding box around the report (cheap SQL
     * pre-filter on the latitude/longitude index; exact distance is computed in PHP).
     * Confirmed duplicates and rejected reports are skipped: a new report is compared
     * with the original instead.
     *
     * @param  array<string, mixed>  $config
     * @return Collection<int, WasteReport>
     */
    private function candidates(WasteReport $report, array $config): Collection
    {
        if ($report->latitude === null || $report->longitude === null) {
            return collect();
        }

        $at = $report->reported_at ?? now();
        $days = (int) $config['window_days'];
        $radius = max((float) $config['text_radius_meters'], (float) $config['distance_meters']);
        $lat = (float) $report->latitude;
        $lng = (float) $report->longitude;
        $dLat = rad2deg($radius / self::EARTH_RADIUS_M);
        $dLng = rad2deg($radius / (self::EARTH_RADIUS_M * max(0.01, cos(deg2rad($lat)))));

        return WasteReport::query()
            ->whereKeyNot($report->id)
            ->whereNotIn('verification_status', [ReportVerificationStatus::Duplicate->value, ReportVerificationStatus::Rejected->value])
            ->whereBetween('reported_at', [$at->copy()->subDays($days), $at->copy()->addDays($days)])
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->orderByDesc('reported_at')
            ->limit(200)
            ->get();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{score: float, distance: float, method: DuplicateDetectionMethod, signals: array<string, mixed>}|null
     */
    private function compare(WasteReport $report, WasteReport $other, array $config): ?array
    {
        $threshold = (float) $config['distance_meters'];
        $radius = max((float) $config['text_radius_meters'], $threshold + 1);

        $distance = $this->distanceMeters((float) $report->latitude, (float) $report->longitude, (float) $other->latitude, (float) $other->longitude);
        $titleText = $this->textSimilarity($report->title, $other->title);
        $fullText = $this->textSimilarity($report->title.' '.$report->description, $other->title.' '.$other->description);
        $text = round(0.5 * $titleText + 0.5 * $fullText, 4);

        $near = $distance <= $threshold;
        $similarText = $text >= (float) $config['text_threshold'];
        if (! $near && ! $similarText) {
            return null;
        }
        if ($distance > $radius) {
            return null;
        }

        // 1 … 0.5 inside the nearby threshold, falling to 0 at the text radius.
        $proximity = $near
            ? 1 - 0.5 * ($distance / max($threshold, 1))
            : max(0.0, 0.5 * (1 - ($distance - $threshold) / ($radius - $threshold)));
        $sameCategory = $report->waste_category_id !== null && $report->waste_category_id === $other->waste_category_id;
        $sameType = $report->report_type === $other->report_type;
        $hoursApart = abs(($report->reported_at ?? now())->diffInHours($other->reported_at ?? now()));
        $recency = max(0.0, 1 - 0.3 * $hoursApart / max(1, (int) $config['window_days'] * 24));

        $score = (0.40 * $proximity + 0.35 * $text + 0.15 * ($sameCategory ? 1 : 0) + 0.10 * ($sameType ? 1 : 0)) * $recency;

        // Photo similarity, when an implementation is bound, nudges the score but cannot create a match.
        $image = $this->images->compare($report, $other);
        if ($image !== null) {
            $score = 0.8 * $score + 0.2 * $image;
        }
        $score = round(min(1.0, max(0.0, $score)), 4);

        if ($score < (float) $config['min_score']) {
            return null;
        }

        return [
            'score' => $score,
            'distance' => round($distance, 2),
            'method' => $near && $similarText ? DuplicateDetectionMethod::LocationText : ($near ? DuplicateDetectionMethod::Location : DuplicateDetectionMethod::Text),
            'signals' => [
                'text_similarity' => $text,
                'title_similarity' => round($titleText, 4),
                'proximity' => round($proximity, 4),
                'same_category' => $sameCategory,
                'same_report_type' => $sameType,
                'hours_apart' => (int) $hoursApart,
                'image_similarity' => $image,
            ],
        ];
    }

    /**
     * The earlier report is the original. An existing pending row is refreshed; a pair
     * staff already reviewed is returned untouched.
     *
     * @param  array{score: float, distance: float, method: DuplicateDetectionMethod, signals: array<string, mixed>}  $match
     */
    private function store(WasteReport $report, WasteReport $other, array $match): ?WasteReportDuplicate
    {
        [$original, $duplicate] = $this->order($report, $other);

        $existing = WasteReportDuplicate::query()
            ->where('pair_low', min($original->id, $duplicate->id))
            ->where('pair_high', max($original->id, $duplicate->id))
            ->first();

        $values = [
            'similarity_score' => $match['score'],
            'distance_meters' => $match['distance'],
            'detection_method' => $match['method'],
            'signals' => $match['signals'],
        ];

        if ($existing) {
            if ($existing->review_status === DuplicateReviewStatus::Pending) {
                $existing->forceFill($values)->save();
            }

            return $existing;
        }

        try {
            return WasteReportDuplicate::create($values + [
                'original_report_id' => $original->id,
                'duplicate_report_id' => $duplicate->id,
                'review_status' => DuplicateReviewStatus::Pending,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Detection for the other report of the pair ran at the same moment.
            return null;
        }
    }

    /** @return array{0: WasteReport, 1: WasteReport} original, duplicate */
    private function order(WasteReport $a, WasteReport $b): array
    {
        $aFirst = $a->reported_at && $b->reported_at && ! $a->reported_at->equalTo($b->reported_at)
            ? $a->reported_at->lessThan($b->reported_at)
            : $a->id < $b->id;

        return $aFirst ? [$a, $b] : [$b, $a];
    }

    /** @return list<string> */
    private function tokens(?string $text): array
    {
        $words = preg_split('/[^\pL\pN]+/u', Str::lower((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];
        foreach ($words as $word) {
            if (mb_strlen($word) < 2 || in_array($word, self::STOPWORDS, true)) {
                continue;
            }
            // Fold simple English plurals so "bins" matches "bin".
            if (mb_strlen($word) > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss')) {
                $word = mb_substr($word, 0, -1);
            }
            $tokens[$word] = true;
        }

        return array_keys($tokens);
    }
}
