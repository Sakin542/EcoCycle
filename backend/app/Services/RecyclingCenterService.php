<?php

namespace App\Services;

use App\Enums\CenterOperatingStatus;
use App\Enums\CenterVerificationStatus;
use App\Enums\MaterialApproval;
use App\Enums\PermissionSlug;
use App\Enums\ProcessingStatus;
use App\Enums\RecordStatus;
use App\Enums\ReviewStatus;
use App\Enums\RoleSlug;
use App\Exceptions\ApiException;
use App\Models\RecyclingCenter;
use App\Models\RecyclingTransaction;
use App\Models\User;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterNotifier;
use App\Support\CleanImage;
use App\Support\GeoDistance;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Recycling centers (STEP 17): the public list, registration, verification, changes that need
 * an admin, the manager, operating status, files, archive and restore.
 *
 * - Admins create a center directly (verified). A Recycling Center Manager applies: hidden until
 *   an admin verifies or rejects it (with a reason).
 * - registration_number is unique, archived centers included. Archive instead of delete; not
 *   while waste is still being processed.
 * - Only a user with the Recycling Center Manager role can manage a center. On a verified
 *   center, a manager's change to name, license, location or registration number waits for an
 *   admin (pending_changes); phone, hours, materials and description do not.
 * - The license file and the photo are on the private disk (short-lived links).
 */
class RecyclingCenterService
{
    public function __construct(
        private readonly CenterHoursService $hours,
        private readonly CenterNotifier $notify,
    ) {}

    // ---------------------------------------------------------------- public list

    /**
     * Verified, active centers for residents: search, area, material, rating, open now and
     * distance (the search area is limited with a box before distances are worked out).
     *
     * @param  array<string, mixed>  $f
     * @return Collection<int, array{center: RecyclingCenter, distance_m: ?int, open: array<string, mixed>, rating: array<string, mixed>}>
     */
    public function publicList(array $f): Collection
    {
        $query = RecyclingCenter::query()->publicVisible()
            ->with(['hours', 'specialHours' => fn ($q) => $q->whereDate('date', '>=', now(config('ecocycle.recycling_centers.timezone'))->subDay()->toDateString()), 'materials.category', 'materials.item'])
            ->withCount(['publishedReviews as reviews_count'])->withAvg('publishedReviews as rating_avg', 'rating');
        if ($s = trim((string) ($f['search'] ?? ''))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('area', 'like', $like)->orWhere('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('center_code', 'like', $like));
        }
        if ($a = trim((string) ($f['area'] ?? ''))) {
            $like = '%'.addcslashes($a, '%_\\').'%';
            $query->where(fn ($q) => $q->where('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('area', 'like', $like)->orWhere('division', 'like', $like));
        }
        if (! empty($f['waste_category_id'])) {
            $query->whereHas('materials', fn ($m) => $m->where('waste_category_id', $f['waste_category_id'])->where('active', true)->where('is_excluded', false)->where('approval_status', MaterialApproval::Approved->value));
        }
        if (! empty($f['min_rating'])) {
            $query->whereRaw('(SELECT AVG(rating) FROM recycling_center_reviews r WHERE r.recycling_center_id = recycling_centers.id AND r.status = ?) >= ?', [ReviewStatus::Published->value, (float) $f['min_rating']]);
        }
        $lat = isset($f['latitude']) ? (float) $f['latitude'] : null;
        $lng = isset($f['longitude']) ? (float) $f['longitude'] : null;
        $radius = min((float) ($f['radius_km'] ?? config('ecocycle.recycling_centers.search_radius_km')), (float) config('ecocycle.recycling_centers.max_search_radius_km'));
        if ($lat !== null && $lng !== null) {
            [$dLat, $dLng] = GeoDistance::box($lat, $radius * 1000);
            $query->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng]);
        }

        $rows = $query->orderBy('name')->limit(300)->get()->map(fn (RecyclingCenter $c) => [
            'center' => $c,
            'distance_m' => $lat !== null && $c->latitude !== null ? (int) round(GeoDistance::meters($lat, $lng, (float) $c->latitude, (float) $c->longitude)) : null,
            'open' => $this->hours->openNow($c),
            'rating' => app(RecyclingCenters\CenterReviewService::class)->present((int) $c->reviews_count, $c->rating_avg),
        ]);
        if ($lat !== null) {
            $rows = $rows->filter(fn ($r) => $r['distance_m'] !== null && $r['distance_m'] <= $radius * 1000)->sortBy('distance_m');
        }
        if (filter_var($f['open_now'] ?? false, FILTER_VALIDATE_BOOL)) {
            $rows = $rows->filter(fn ($r) => $r['open']['is_open'] === true);
        }

        return $rows->values();
    }

    // ---------------------------------------------------------------- registration

    /** @param array<string, mixed> $data */
    public function create(User $admin, array $data, ?UploadedFile $photo = null, ?UploadedFile $license = null): RecyclingCenter
    {
        return $this->store($admin, $data, CenterVerificationStatus::Verified, $photo, $license);
    }

    /** A manager applies: hidden until an admin verifies it. @param array<string, mixed> $data */
    public function apply(User $manager, array $data, ?UploadedFile $photo = null, ?UploadedFile $license = null): RecyclingCenter
    {
        if (! $manager->hasRole(RoleSlug::RecyclingCenterManager)) {
            throw new ApiException('Only a Recycling Center Manager can apply for a center.', 403);
        }
        $center = $this->store($manager, $data + ['manager_id' => $manager->id], CenterVerificationStatus::Pending, $photo, $license);
        $this->notify->applied($center);

        return $center;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{center: RecyclingCenter, pending: list<string>}
     */
    public function update(RecyclingCenter $center, User $by, array $data, ?UploadedFile $photo = null, ?UploadedFile $license = null): array
    {
        $this->checkUnique($data, $center->id);
        $admin = $by->hasPermission(PermissionSlug::RecyclingCentersManage);
        $data = $this->normalise($data);
        $pending = [];
        $fields = array_intersect_key($data, array_flip((new RecyclingCenter)->getFillable()));
        if (! $admin && $center->verification_status === CenterVerificationStatus::Verified) {
            foreach (config('ecocycle.recycling_centers.approval_fields') as $key) {
                if (array_key_exists($key, $fields) && (string) $fields[$key] !== (string) ($key === 'license_expires_on' ? $center->license_expires_on?->toDateString() : $center->getRawOriginal($key))) {
                    $pending[$key] = $fields[$key];
                }
                unset($fields[$key]);
            }
        }
        $stored = [];
        DB::transaction(function () use ($center, $fields, $pending, $photo, $license, $admin, &$stored) {
            $center->fill($fields);
            if ($pending) {
                $center->forceFill(['pending_changes' => array_merge($center->pending_changes ?? [], $pending), 'pending_changes_at' => now()]);
            }
            if ($photo) {
                $old = $center->photo_path;
                $center->photo_path = $stored[] = $this->storeImage($photo, "recycling-centers/{$center->id}");
                $stored['old'][] = $old;
            }
            if ($license) {
                $old = $center->license_file_path;
                $center->license_file_path = $stored[] = $this->storeLicense($license, "recycling-centers/{$center->id}/license");
                $stored['old'][] = $old;
            }
            // A rejected application sent again goes back to the queue.
            if (! $admin && $center->verification_status === CenterVerificationStatus::Rejected) {
                $center->forceFill(['verification_status' => CenterVerificationStatus::Pending, 'rejection_reason' => null]);
            }
            $center->save();
        });
        foreach ($stored['old'] ?? [] as $old) {
            $old && Storage::disk('local')->delete($old);
        }
        if ($pending) {
            $this->notify->changesRequested($center->refresh());
        }

        return ['center' => $center->refresh(), 'pending' => array_keys($pending)];
    }

    public function decideChanges(RecyclingCenter $center, User $admin, bool $approve, ?string $note = null): RecyclingCenter
    {
        if (! $center->pending_changes) {
            throw new ApiException('There are no changes waiting.', 409);
        }
        if ($approve) {
            $this->checkUnique($center->pending_changes, $center->id);
            $center->fill($center->pending_changes);
        }
        $center->forceFill(['pending_changes' => null, 'pending_changes_at' => null])->save();
        $this->notify->changesDecided($center, $approve, $note);

        return $center;
    }

    public function verify(RecyclingCenter $center, User $admin): RecyclingCenter
    {
        if ($center->latitude === null || $center->longitude === null) {
            throw ValidationException::withMessages(['latitude' => 'Set the center\'s location on the map before verifying it.']);
        }
        $center->forceFill(['verification_status' => CenterVerificationStatus::Verified, 'verified_at' => now(), 'verified_by' => $admin->id, 'rejection_reason' => null])->save();
        $this->notify->decided($center, true);

        return $center;
    }

    public function reject(RecyclingCenter $center, User $admin, string $reason): RecyclingCenter
    {
        $center->forceFill(['verification_status' => CenterVerificationStatus::Rejected, 'verified_at' => null, 'verified_by' => $admin->id, 'rejection_reason' => $reason])->save();
        $this->notify->decided($center, false);

        return $center;
    }

    /** Only a user with the Recycling Center Manager role (or none). */
    public function assignManager(RecyclingCenter $center, ?int $userId): RecyclingCenter
    {
        if ($userId) {
            $user = User::query()->find($userId);
            if (! $user || ! $user->hasRole(RoleSlug::RecyclingCenterManager)) {
                throw ValidationException::withMessages(['manager_id' => 'Choose a user with the Recycling Center Manager role.']);
            }
        }
        $center->forceFill(['manager_id' => $userId ?: null])->save();

        return $center;
    }

    /** @param array{operating_status: string, status_note?: ?string, reopens_on?: ?string} $data */
    public function setOperatingStatus(RecyclingCenter $center, array $data): RecyclingCenter
    {
        $status = CenterOperatingStatus::from($data['operating_status']);
        $reopens = $status === CenterOperatingStatus::TemporarilyClosed && ! empty($data['reopens_on']) ? Carbon::parse($data['reopens_on'])->toDateString() : null;
        if ($reopens && $reopens <= now(config('ecocycle.recycling_centers.timezone'))->toDateString()) {
            throw ValidationException::withMessages(['reopens_on' => 'The reopening date must be after today.']);
        }
        $center->forceFill(['operating_status' => $status, 'status_note' => $data['status_note'] ?? null, 'reopens_on' => $reopens])->save();

        return $center;
    }

    /** Daily: temporarily closed centers with reopens_on today (or before) open again. */
    public function reopenDue(?Carbon $today = null): int
    {
        $today = ($today ?? now(config('ecocycle.recycling_centers.timezone')))->toDateString();
        $n = 0;
        RecyclingCenter::query()->where('operating_status', CenterOperatingStatus::TemporarilyClosed->value)->whereNotNull('reopens_on')->whereDate('reopens_on', '<=', $today)
            ->each(function (RecyclingCenter $c) use (&$n) {
                $c->forceFill(['operating_status' => CenterOperatingStatus::Open, 'reopens_on' => null, 'status_note' => null])->save();
                $n++;
            });

        return $n;
    }

    /** Not while waste is still being processed there. */
    public function archive(RecyclingCenter $center): RecyclingCenter
    {
        if (RecyclingTransaction::query()->where('recycling_center_id', $center->id)->whereIn('processing_status', ProcessingStatus::inStorageValues())->exists()) {
            throw new ApiException('Waste is still being processed at this center. Finish or reject those records first.', 409);
        }
        $center->delete();

        return $center;
    }

    public function restore(RecyclingCenter $center): RecyclingCenter
    {
        $center->restore();

        return $center;
    }

    public function link(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $disk->temporaryUrl($path, now()->addMinutes(10));
    }

    /** "Expired" / "Expires in 12 days" for admins (null when fine or unknown). */
    public function licenseWarning(RecyclingCenter $center): ?string
    {
        if (! $center->license_expires_on) {
            return null;
        }
        $today = now(config('ecocycle.recycling_centers.timezone'))->startOfDay();
        if ($center->license_expires_on->lt($today)) {
            return 'License expired on '.$center->license_expires_on->format('j M Y');
        }
        $days = (int) $today->diffInDays($center->license_expires_on);

        return $days <= (int) config('ecocycle.recycling_centers.license_warning_days') ? "License expires in {$days} days" : null;
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $data */
    private function store(User $by, array $data, CenterVerificationStatus $verification, ?UploadedFile $photo, ?UploadedFile $license): RecyclingCenter
    {
        $this->checkUnique($data);
        $data = $this->normalise($data);
        $written = [];
        try {
            return DB::transaction(function () use ($by, $data, $verification, $photo, $license, &$written) {
                $center = new RecyclingCenter(array_intersect_key($data, array_flip((new RecyclingCenter)->getFillable())));
                $center->forceFill([
                    'status' => RecordStatus::Active, 'operating_status' => CenterOperatingStatus::Open, 'verification_status' => $verification,
                    'verified_at' => $verification === CenterVerificationStatus::Verified ? now() : null,
                    'verified_by' => $verification === CenterVerificationStatus::Verified ? $by->id : null,
                    'manager_id' => $data['manager_id'] ?? null, 'created_by' => $by->id,
                    'contact_person' => $data['contact_person'] ?? $by->name, 'processing_capacity' => $data['processing_capacity'] ?? 0,
                ])->save();
                $center->center_code = sprintf('RC-%04d', $center->id);
                if ($photo) {
                    $center->photo_path = $written[] = $this->storeImage($photo, "recycling-centers/{$center->id}");
                }
                if ($license) {
                    $center->license_file_path = $written[] = $this->storeLicense($license, "recycling-centers/{$center->id}/license");
                }
                $center->save();

                return $center;
            });
        } catch (\Throwable $e) {
            foreach ($written as $p) {
                Storage::disk('local')->delete($p);
            }
            throw $e;
        }
    }

    /** registration_number is unique, archived centers included, ignoring case. @param array<string, mixed> $data */
    private function checkUnique(array $data, ?int $ignore = null): void
    {
        if (empty($data['registration_number'])) {
            return;
        }
        $taken = RecyclingCenter::withTrashed()->whereRaw('LOWER(registration_number) = ?', [mb_strtolower(trim($data['registration_number']))])
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->first();
        if ($taken) {
            throw ValidationException::withMessages(['registration_number' => 'This registration number is already used'.($taken->trashed() ? ' by an archived center.' : '.')]);
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function normalise(array $data): array
    {
        foreach (['name', 'registration_number', 'license_number', 'division', 'district', 'upazila', 'area', 'street_address', 'contact_person', 'phone', 'email', 'website', 'description'] as $k) {
            if (array_key_exists($k, $data) && is_string($data[$k])) {
                $data[$k] = trim($data[$k]) === '' ? null : trim($data[$k]);
            }
        }

        return $data;
    }

    private function storeImage(UploadedFile $file, string $folder): string
    {
        [$bytes, $ext] = CleanImage::from($file, 'photo', (int) config('ecocycle.recycling_centers.max_photo_kb'));
        $path = "{$folder}/".Str::uuid().".{$ext}";
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    /** A license: PDF or an image (checked by its bytes), private. */
    private function storeLicense(UploadedFile $file, string $folder): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if ($mime === 'application/pdf') {
            $path = $file->storeAs($folder, Str::uuid().'.pdf', 'local');

            return $path;
        }
        [$bytes, $ext] = CleanImage::from($file, 'license_file', (int) config('ecocycle.recycling_centers.max_license_kb'));
        $path = "{$folder}/".Str::uuid().".{$ext}";
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }
}
