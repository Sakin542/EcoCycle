<?php

namespace App\Services;

use App\Models\Collection as CollectionRun;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Automatic checks on a pickup proof photo, run the moment it is uploaded (STEP 11).
 *
 *  - image     the file decodes as a real JPG / PNG / WebP (checked before this runs);
 *  - duplicate the exact same photo already proves another pickup → refused (422);
 *  - location  the photo's position (sent by the app, or the photo's EXIF GPS) is within
 *              proof_max_distance_meters of the pickup address;
 *  - time      the photo's EXIF capture time is not before the pickup day and not older
 *              than proof_max_age_hours;
 *  - ai        the vision model recognises waste of the requested kind with confidence
 *              (services.vision.confident_threshold), when the service is configured.
 *
 * Apart from a reused photo, nothing is refused automatically: any warning makes the
 * result "needs_review", and staff always make the final decision.
 */
class ProofCheckService
{
    public function __construct(
        private readonly VisionClient $vision,
        private readonly DuplicateDetectionService $geo,
    ) {}

    /**
     * @return array{hash: string, latitude: ?float, longitude: ?float, checks: array<string, mixed>}
     *
     * @throws ValidationException when the photo was already used for another pickup
     */
    public function check(CollectionRun $run, string $bytes, string $mime, string $tmpPath, ?float $latitude, ?float $longitude): array
    {
        $hash = hash('sha256', $bytes);
        $reused = CollectionRun::query()->where('proof_hash', $hash)->whereKeyNot($run->id)->value('id');
        if ($reused) {
            throw ValidationException::withMessages(['photo' => 'This exact photo was already used as proof for another pickup. Take a new photo of this collection.']);
        }

        $exif = $this->exif($mime, $tmpPath);
        $latitude ??= $exif['latitude'];
        $longitude ??= $exif['longitude'];
        $request = $run->collectionRequest()->with(['address', 'category'])->first();

        $checks = [
            ['key' => 'image', 'result' => 'pass', 'message' => 'A real '.strtoupper(explode('/', $mime)[1]).' photo.'],
            ['key' => 'duplicate', 'result' => 'pass', 'message' => 'Not used as proof for any other pickup.'],
            $this->location($request?->address, $latitude, $longitude),
            $this->time($run, $exif['captured_at']),
            $this->ai($bytes, $request?->category?->slug, $request?->category?->name),
        ];
        $result = collect($checks)->contains('result', 'warn') ? 'needs_review' : 'passed';

        return [
            'hash' => $hash,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'checks' => ['result' => $result, 'checked_at' => now()->toIso8601String(), 'items' => $checks],
        ];
    }

    /** @return array<string, string> */
    private function location($address, ?float $lat, ?float $lng): array
    {
        if ($lat === null || $lng === null) {
            return ['key' => 'location', 'result' => 'warn', 'message' => 'No location with the photo: staff can’t confirm it was taken at the address.'];
        }
        if (! $address || $address->latitude === null) {
            return ['key' => 'location', 'result' => 'skipped', 'message' => 'The pickup address has no map pin to compare with.'];
        }

        $meters = (int) round($this->geo->distanceMeters($lat, $lng, (float) $address->latitude, (float) $address->longitude));
        $max = (int) config('ecocycle.collection.proof_max_distance_meters');

        return $meters <= $max
            ? ['key' => 'location', 'result' => 'pass', 'message' => "Taken {$meters} m from the pickup address."]
            : ['key' => 'location', 'result' => 'warn', 'message' => 'Taken '.($meters >= 1000 ? round($meters / 1000, 1).' km' : "{$meters} m")." from the pickup address (more than {$max} m)."];
    }

    /** @return array<string, string> */
    private function time(CollectionRun $run, ?Carbon $captured): array
    {
        if (! $captured) {
            return ['key' => 'time', 'result' => 'skipped', 'message' => 'The photo has no capture time.'];
        }
        $tz = config('ecocycle.collection.timezone');
        $hours = (int) config('ecocycle.collection.proof_max_age_hours');
        $local = $captured->copy()->setTimezone($tz);

        if ($run->scheduled_date && $local->toDateString() < $run->scheduled_date->toDateString()) {
            return ['key' => 'time', 'result' => 'warn', 'message' => 'Taken '.$local->format('j M Y H:i').', before the pickup day.'];
        }
        if ($captured->lt(now()->subHours($hours))) {
            return ['key' => 'time', 'result' => 'warn', 'message' => 'Taken '.$local->format('j M Y H:i').", more than {$hours} hours before upload."];
        }

        return ['key' => 'time', 'result' => 'pass', 'message' => 'Taken '.$local->format('j M Y H:i').'.'];
    }

    /** @return array<string, mixed> */
    private function ai(string $bytes, ?string $expectedSlug, ?string $expectedName): array
    {
        if (! $this->vision->enabled()) {
            return ['key' => 'ai', 'result' => 'skipped', 'message' => 'AI photo check is not configured.'];
        }
        try {
            $classification = $this->vision->analyze($bytes, 'proof.jpg')['classification'] ?? [];
        } catch (\Throwable) {
            return ['key' => 'ai', 'result' => 'skipped', 'message' => 'The AI photo check was unavailable.'];
        }

        $category = $classification['category'] ?? null;
        $confidence = (float) ($classification['confidence'] ?? 0);
        $threshold = (float) config('services.vision.confident_threshold', 0.85);
        $pct = round($confidence * 100).'%';
        $name = $category ? ucwords(str_replace('-', ' ', $category)) : 'nothing';
        $base = ['key' => 'ai', 'category' => $category, 'confidence' => round($confidence, 4)];

        if ($confidence < $threshold) {
            return $base + ['result' => 'warn', 'message' => "The AI could not clearly recognise waste in the photo (best guess {$name}, {$pct})."];
        }
        if ($expectedSlug && $category !== $expectedSlug) {
            return $base + ['result' => 'warn', 'message' => "The AI sees {$name} ({$pct}), but the pickup is for {$expectedName}."];
        }

        return $base + ['result' => 'pass', 'message' => "The AI recognises {$name} ({$pct})".($expectedName ? ', matching the request.' : '.')];
    }

    /** @return array{latitude: ?float, longitude: ?float, captured_at: ?Carbon} */
    private function exif(string $mime, string $path): array
    {
        $empty = ['latitude' => null, 'longitude' => null, 'captured_at' => null];
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $empty;
        }
        $exif = @exif_read_data($path) ?: [];
        $captured = null;
        if (! empty($exif['DateTimeOriginal'])) {
            try {
                // EXIF times have no zone; phones record local time, so read it as service time.
                $captured = Carbon::createFromFormat('Y:m:d H:i:s', $exif['DateTimeOriginal'], config('ecocycle.collection.timezone')) ?: null;
            } catch (\Throwable) {
                $captured = null;
            }
        }
        $gps = function ($parts, $ref) {
            if (! is_array($parts) || count($parts) < 3) {
                return null;
            }
            $v = fn ($p) => str_contains((string) $p, '/') ? ((float) explode('/', $p)[1] == 0.0 ? 0.0 : (float) explode('/', $p)[0] / (float) explode('/', $p)[1]) : (float) $p;
            $d = $v($parts[0]) + $v($parts[1]) / 60 + $v($parts[2]) / 3600;

            return in_array(strtoupper((string) $ref), ['S', 'W'], true) ? -$d : $d;
        };

        return [
            'latitude' => $gps($exif['GPSLatitude'] ?? null, $exif['GPSLatitudeRef'] ?? 'N'),
            'longitude' => $gps($exif['GPSLongitude'] ?? null, $exif['GPSLongitudeRef'] ?? 'E'),
            'captured_at' => $captured,
        ];
    }
}
