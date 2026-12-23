<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CleanupEvidenceType;
use App\Models\CleanupAssignment;
use App\Models\CleanupEvidence;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Before and after photos of a cleanup (STEP 09).
 *
 * Evidence must stay exactly as it was taken, so the uploaded bytes are stored unchanged
 * (with a SHA-256 hash) instead of being re-encoded like report photos. Each file is still
 * checked: it must decode as a real JPG, PNG or WebP image of the declared type. Files go
 * to the private `local` disk under random names and are only reachable through
 * short-lived signed URLs given to staff and the assigned collector.
 *
 * Rows are never edited. A photo can be withdrawn only by its uploader (or staff) while
 * the work is still open; withdrawing soft deletes the row, keeps the file and writes an
 * audit record.
 */
class CleanupEvidenceService
{
    public const DISK = 'local';

    public const DIR = 'cleanup-evidence';

    public const URL_TTL_MINUTES = 30;

    /** @var array<string, string> mime => extension */
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * @param  list<UploadedFile>  $files
     * @param  array{description?: ?string, latitude?: ?float, longitude?: ?float, captured_at?: ?string}  $meta
     * @return Collection<int, CleanupEvidence>
     */
    public function store(CleanupAssignment $assignment, User $uploader, CleanupEvidenceType $type, array $files, array $meta = []): Collection
    {
        $this->ensureCanUpload($assignment, $type);

        $max = (int) config('ecocycle.cleanup.max_photos_per_type');
        $existing = $assignment->evidences()->where('image_type', $type->value)->count();
        if ($existing + count($files) > $max) {
            throw ValidationException::withMessages(['images' => "A cleanup can have at most {$max} {$type->value} photos. It has {$existing}."]);
        }

        $written = [];
        try {
            return DB::transaction(function () use ($assignment, $uploader, $type, $files, $meta, &$written) {
                // Re-check under a lock: the job may have moved on since the request started.
                $assignment = CleanupAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
                $this->ensureCanUpload($assignment, $type);

                $saved = collect();
                foreach ($files as $i => $file) {
                    $stored = $this->storeOriginal($assignment, $file, $i);
                    $written[] = $stored['path'];

                    $saved->push($assignment->evidences()->create([
                        'uploaded_by' => $uploader->id,
                        'image_path' => $stored['path'],
                        'image_type' => $type,
                        'description' => $meta['description'] ?? null,
                        'original_filename' => $this->safeName($file->getClientOriginalName()),
                        'mime_type' => $stored['mime'],
                        'file_size' => $stored['size'],
                        'file_hash' => $stored['hash'],
                        'width' => $stored['width'],
                        'height' => $stored['height'],
                        'latitude' => $meta['latitude'] ?? $stored['exif']['latitude'],
                        'longitude' => $meta['longitude'] ?? $stored['exif']['longitude'],
                        'captured_at' => isset($meta['captured_at']) ? Carbon::parse($meta['captured_at']) : $stored['exif']['captured_at'],
                        'uploaded_at' => now(),
                    ]));
                }

                return $saved;
            });
        } catch (\Throwable $e) {
            if ($written) {
                Storage::disk(self::DISK)->delete($written);
            }
            throw $e;
        }
    }

    /**
     * Withdraws a photo: hidden from the galleries, but the row (soft deleted, with who
     * withdrew it) and the file are kept, and audit_logs records it.
     */
    public function withdraw(CleanupEvidence $evidence, User $actor, bool $staff): void
    {
        $assignment = $evidence->assignment()->firstOrFail();

        if (! $assignment->status->isOpen()) {
            throw ValidationException::withMessages(['evidence' => "Photos can't be removed once the cleanup is {$assignment->status->label()}; they are kept as evidence."]);
        }
        if (! $staff && $evidence->uploaded_by !== $actor->id) {
            abort(403, 'Only the person who uploaded a photo can remove it.');
        }

        DB::transaction(function () use ($evidence, $actor) {
            $evidence->forceFill(['deleted_by' => $actor->id])->save();
            $evidence->delete();
        });
    }

    public function url(CleanupEvidence $evidence): ?string
    {
        if (! Storage::disk(self::DISK)->exists($evidence->image_path)) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return $disk->temporaryUrl($evidence->image_path, now()->addMinutes(self::URL_TTL_MINUTES));
    }

    private function ensureCanUpload(CleanupAssignment $assignment, CleanupEvidenceType $type): void
    {
        $allowed = $type === CleanupEvidenceType::Before
            ? [CleanupAssignmentStatus::Assigned, CleanupAssignmentStatus::Scheduled, CleanupAssignmentStatus::InProgress]
            : [CleanupAssignmentStatus::InProgress];

        if (! in_array($assignment->status, $allowed, true)) {
            $when = $type === CleanupEvidenceType::Before ? 'before the cleanup is handed in' : 'while the cleanup is in progress (start it first)';
            throw ValidationException::withMessages(['image_type' => ucfirst($type->value)." photos can only be added {$when}. This cleanup is {$assignment->status->label()}."]);
        }
    }

    /**
     * Stores the file byte for byte after proving it is the image it claims to be.
     *
     * @return array{path: string, mime: string, size: int, hash: string, width: int, height: int, exif: array{latitude: ?float, longitude: ?float, captured_at: ?Carbon}}
     */
    private function storeOriginal(CleanupAssignment $assignment, UploadedFile $file, int $index): array
    {
        $mime = (string) $file->getMimeType();
        $bytes = @file_get_contents($file->getRealPath());
        $info = $bytes !== false ? @getimagesizefromstring($bytes) : false;
        $decodes = $bytes !== false && isset(self::TYPES[$mime]) && $info !== false && ($info['mime'] ?? null) === $mime
            && @imagecreatefromstring($bytes) !== false;

        if (! $decodes) {
            throw ValidationException::withMessages(["images.{$index}" => 'This file is not a readable JPG, PNG or WebP image.']);
        }

        $path = self::DIR.'/'.$assignment->id.'/'.Str::uuid()->toString().'.'.self::TYPES[$mime];
        Storage::disk(self::DISK)->put($path, $bytes);

        return [
            'path' => $path,
            'mime' => $mime,
            'size' => strlen($bytes),
            'hash' => hash('sha256', $bytes),
            'width' => (int) $info[0],
            'height' => (int) $info[1],
            'exif' => $this->exif($mime, $file->getRealPath()),
        ];
    }

    /**
     * Capture time and GPS position from a JPEG's EXIF data, when the client sent none.
     *
     * @return array{latitude: ?float, longitude: ?float, captured_at: ?Carbon}
     */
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
                $captured = Carbon::createFromFormat('Y:m:d H:i:s', $exif['DateTimeOriginal']) ?: null;
            } catch (\Throwable) {
                $captured = null;
            }
        }

        $lat = $this->gps($exif['GPSLatitude'] ?? null, $exif['GPSLatitudeRef'] ?? 'N');
        $lng = $this->gps($exif['GPSLongitude'] ?? null, $exif['GPSLongitudeRef'] ?? 'E');
        $valid = $lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180;

        return ['latitude' => $valid ? $lat : null, 'longitude' => $valid ? $lng : null, 'captured_at' => $captured];
    }

    /** @param list<string>|null $parts degrees, minutes, seconds as EXIF rationals ("23/1") */
    private function gps(?array $parts, string $ref): ?float
    {
        if (! is_array($parts) || count($parts) < 3) {
            return null;
        }
        $value = fn ($p) => str_contains((string) $p, '/') ? (($d = (float) explode('/', $p)[1]) == 0.0 ? 0.0 : (float) explode('/', $p)[0] / $d) : (float) $p;
        $decimal = $value($parts[0]) + $value($parts[1]) / 60 + $value($parts[2]) / 3600;

        return round(in_array(strtoupper($ref), ['S', 'W'], true) ? -$decimal : $decimal, 7);
    }

    private function safeName(?string $name): ?string
    {
        $clean = Str::of((string) $name)->basename()->replaceMatches('/[^\pL\pN._ -]+/u', '')->trim()->limit(200, '')->toString();

        return $clean === '' ? null : $clean;
    }
}
