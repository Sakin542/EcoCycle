<?php

namespace App\Services\SmartBins;

use App\Enums\BinCondition;
use App\Enums\BinProblemStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\SmartBinStatus;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinMaintenanceRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Smart bin registration, location, details, status, archive and lists (STEP 14).
 *
 * - Codes (BIN-0001) are generated when empty. Codes and serial numbers are unique across
 *   archived bins too, compared after trimming and ignoring case. Archive = soft delete.
 * - Registering or moving a bin within `nearby_warning_meters` of another returns a warning;
 *   it never blocks.
 * - Status: staff set active or inactive here; maintenance comes from maintenance jobs and
 *   full from the level. Changes made here are audited.
 */
class SmartBinService
{
    public function __construct(private readonly BinFileStorage $files) {}

    // ---------------------------------------------------------------- lists

    /** @param array<string, mixed> $f */
    public function paginate(array $f): LengthAwarePaginator
    {
        $sort = in_array($f['sort'] ?? '', ['bin_code', 'current_fill_percentage', 'last_reading_at', 'created_at'], true) ? $f['sort'] : 'bin_code';
        $dir = ($f['direction'] ?? ($sort === 'bin_code' ? 'asc' : 'desc')) === 'desc' ? 'desc' : 'asc';

        return $this->filtered($f)
            ->with(['category', 'openOverflow'])
            ->withCount(['problemReports as open_problems_count' => fn ($q) => $q->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value])])
            ->orderBy($sort, $dir)->orderBy('id')
            ->paginate((int) ($f['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    /** Every matching bin, with only what the map needs. @param array<string, mixed> $f */
    public function forMap(array $f): Collection
    {
        return $this->filtered($f)->with(['category', 'openOverflow'])->orderBy('bin_code')->limit(2000)->get();
    }

    /** @param array<string, mixed> $f @return Builder<SmartBin> */
    public function filtered(array $f, bool $staff = true): Builder
    {
        $query = SmartBin::query()
            ->when($staff && ($f['archived'] ?? null) === 'only', fn ($q) => $q->onlyTrashed())
            ->when($staff && ($f['archived'] ?? null) === 'with', fn ($q) => $q->withTrashed())
            // Collectors never see inactive bins: they cannot take readings.
            ->when(! $staff, fn ($q) => $q->where('status', '!=', SmartBinStatus::Inactive->value));

        if ($search = trim((string) ($f['search'] ?? ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('bin_code', 'like', $like)->orWhere('name', 'like', $like)->orWhere('location_note', 'like', $like)
                ->orWhere('area', 'like', $like)->when($staff, fn ($s) => $s->orWhere('serial_number', 'like', $like)));
        }
        if ($area = trim((string) ($f['area'] ?? ''))) {
            $like = '%'.addcslashes($area, '%_\\').'%';
            $query->where(fn ($q) => $q->where('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('area', 'like', $like)->orWhere('division', 'like', $like));
        }
        if (! empty($f['status'])) {
            $query->whereIn('status', (array) $f['status']);
        }
        if (! empty($f['bin_type'])) {
            $query->whereIn('bin_type', (array) $f['bin_type']);
        }
        if (! empty($f['waste_category_id'])) {
            $query->where('waste_category_id', $f['waste_category_id']);
        }
        if (! empty($f['condition'])) {
            $query->condition(BinCondition::from($f['condition']));
        }
        if (filter_var($f['needs_emptying'] ?? false, FILTER_VALIDATE_BOOL)) {
            $query->needsEmptying();
        }
        if (filter_var($f['open_problems'] ?? false, FILTER_VALIDATE_BOOL)) {
            $query->whereHas('problemReports', fn ($q) => $q->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value]));
        }

        return $query;
    }

    /** Counts for the summary cards (archived bins only in `archived`). @return array<string, int> */
    public function summary(): array
    {
        $byStatus = SmartBin::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $count = fn (BinCondition $c) => SmartBin::query()->condition($c)->where('status', '!=', SmartBinStatus::Inactive->value)->count();

        return [
            'total' => (int) $byStatus->sum(),
            'active' => (int) ($byStatus[SmartBinStatus::Active->value] ?? 0),
            'full' => (int) ($byStatus[SmartBinStatus::Full->value] ?? 0),
            'maintenance' => (int) ($byStatus[SmartBinStatus::Maintenance->value] ?? 0),
            'inactive' => (int) ($byStatus[SmartBinStatus::Inactive->value] ?? 0),
            'needs_emptying' => SmartBin::query()->needsEmptying()->count(),
            'almost_full' => $count(BinCondition::AlmostFull),
            'condition_full' => $count(BinCondition::Full),
            'overflowing' => $count(BinCondition::Overflowing),
            'open_problems' => SmartBin::query()->whereHas('problemReports', fn ($q) => $q->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value]))->count(),
            'no_reading' => SmartBin::query()->whereNull('last_reading_at')->count(),
            'archived' => SmartBin::onlyTrashed()->count(),
        ];
    }

    /**
     * Bins a collector can reach, nearest first, within `radius` km (default nearby_radius_km).
     *
     * @return Collection<int, array{bin: SmartBin, distance_m: int}>
     */
    public function nearby(float $lat, float $lng, ?float $radiusKm = null, array $f = []): Collection
    {
        $radiusKm ??= (float) config('ecocycle.smart_bins.nearby_radius_km');
        [$dLat, $dLng] = $this->box($lat, $radiusKm * 1000);

        return $this->filtered($f, staff: false)->with(['category', 'openOverflow'])
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->get()
            ->map(fn (SmartBin $b) => ['bin' => $b, 'distance_m' => (int) round($this->meters($lat, $lng, (float) $b->latitude, (float) $b->longitude))])
            ->filter(fn ($r) => $r['distance_m'] <= $radiusKm * 1000)
            ->sortBy('distance_m')->values();
    }

    /**
     * Bins (archived ones included) closer than nearby_warning_meters: a warning, never a block.
     *
     * @return list<string>
     */
    public function nearbyWarnings(float $lat, float $lng, ?int $ignoreId = null): array
    {
        $limit = (int) config('ecocycle.smart_bins.nearby_warning_meters');
        [$dLat, $dLng] = $this->box($lat, $limit);

        return SmartBin::withTrashed()
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get()
            ->map(fn (SmartBin $b) => [$b, $this->meters($lat, $lng, (float) $b->latitude, (float) $b->longitude)])
            ->filter(fn ($p) => $p[1] <= $limit)
            ->sortBy(fn ($p) => $p[1])
            ->map(fn ($p) => "{$p[0]->bin_code}".($p[0]->trashed() ? ' (archived)' : '').' is '.(int) round($p[1]).' m away. Check this is not the same bin.')
            ->values()->all();
    }

    // ---------------------------------------------------------------- changes

    /**
     * @param  array<string, mixed>  $data  validated StoreSmartBinRequest data
     * @return array{bin: SmartBin, warnings: list<string>}
     */
    public function create(User $by, array $data, ?UploadedFile $photo = null): array
    {
        $data = $this->normalise($data);
        $this->checkUnique($data);
        $warnings = $this->nearbyWarnings((float) $data['latitude'], (float) $data['longitude']);

        $bin = DB::transaction(function () use ($by, $data, $photo) {
            $bin = new SmartBin($data);
            $bin->forceFill(['bin_code' => $data['bin_code'] ?? $this->nextCode(), 'status' => SmartBinStatus::Active, 'current_fill_percentage' => 0, 'created_by' => $by->id]);
            try {
                $bin->save();
            } catch (UniqueConstraintViolationException $e) {
                // Two people registering at once: the unique index decides; try the next code.
                if (! empty($data['bin_code'])) {
                    throw ValidationException::withMessages(['bin_code' => 'This bin code is already used (an archived bin counts too).']);
                }
                $bin->bin_code = $this->nextCode();
                $bin->save();
            }
            if ($photo) {
                $bin->forceFill(['photo_path' => $this->files->store($photo, "smart-bins/{$bin->id}")])->save();
            }

            return $bin;
        });

        return ['bin' => $bin->refresh(), 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $data  validated UpdateSmartBinRequest data
     * @return array{bin: SmartBin, warnings: list<string>}
     */
    public function update(SmartBin $bin, array $data, ?UploadedFile $photo = null, bool $removePhoto = false): array
    {
        $data = $this->normalise($data);
        $this->checkUnique($data, $bin->id);
        $moved = (isset($data['latitude']) && (float) $data['latitude'] !== (float) $bin->latitude) || (isset($data['longitude']) && (float) $data['longitude'] !== (float) $bin->longitude);
        $warnings = $moved ? $this->nearbyWarnings((float) ($data['latitude'] ?? $bin->latitude), (float) ($data['longitude'] ?? $bin->longitude), $bin->id) : [];

        $old = $bin->photo_path;
        DB::transaction(function () use ($bin, $data, $photo, $removePhoto) {
            $bin->fill(array_diff_key($data, ['bin_code' => true]));
            if (! empty($data['bin_code'])) {
                $bin->bin_code = $data['bin_code'];
            }
            if ($photo) {
                $bin->photo_path = $this->files->store($photo, "smart-bins/{$bin->id}");
            } elseif ($removePhoto) {
                $bin->photo_path = null;
            }
            $bin->save();
        });
        if ($old && $old !== $bin->photo_path) {
            $this->files->delete($old);
        }

        return ['bin' => $bin->refresh(), 'warnings' => $warnings];
    }

    /** Staff take a bin out of use (inactive) or back in (active, or full at 100 %). */
    public function setStatus(SmartBin $bin, SmartBinStatus $status): SmartBin
    {
        if (! in_array($status, [SmartBinStatus::Active, SmartBinStatus::Inactive], true)) {
            throw ValidationException::withMessages(['status' => 'Choose active or inactive. Maintenance comes from maintenance jobs, and full from the fill level.']);
        }

        return DB::transaction(function () use ($bin, $status) {
            $bin = SmartBin::query()->lockForUpdate()->findOrFail($bin->id);
            if ($bin->status === SmartBinStatus::Maintenance) {
                throw new ApiException('A maintenance job is in progress. Finish or cancel it first.', 409);
            }
            $bin->status = $status === SmartBinStatus::Inactive ? SmartBinStatus::Inactive
                : ($bin->last_reading_at && $bin->current_fill_percentage >= 100 ? SmartBinStatus::Full : SmartBinStatus::Active);
            $bin->save();

            return $bin;
        });
    }

    public function archive(SmartBin $bin): SmartBin
    {
        return DB::transaction(function () use ($bin) {
            $bin = SmartBin::query()->lockForUpdate()->findOrFail($bin->id);
            if (SmartBinMaintenanceRecord::query()->where('active_bin_id', $bin->id)->exists()) {
                throw new ApiException('A maintenance job is in progress. Finish or cancel it before archiving.', 409);
            }
            SmartBinMaintenanceRecord::query()->where('smart_bin_id', $bin->id)->where('status', MaintenanceStatus::Scheduled->value)
                ->get()->each(fn ($m) => $m->forceFill(['status' => MaintenanceStatus::Cancelled, 'cancelled_at' => now()])->save());
            $bin->delete();

            return $bin;
        });
    }

    public function restore(SmartBin $bin): SmartBin
    {
        if (! $bin->trashed()) {
            throw new ApiException("{$bin->bin_code} is not archived.", 409);
        }
        $bin->restore();

        return $bin->refresh();
    }

    public function photoUrl(SmartBin $bin): ?string
    {
        return $this->files->link($bin->photo_path);
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function normalise(array $data): array
    {
        foreach (['bin_code', 'serial_number', 'name', 'manufacturer', 'model', 'division', 'district', 'upazila', 'area', 'location_note'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = is_string($data[$k]) ? (trim($data[$k]) === '' ? null : trim($data[$k])) : $data[$k];
            }
        }
        foreach (['bin_code', 'serial_number'] as $k) {
            if (! empty($data[$k])) {
                $data[$k] = mb_strtoupper($data[$k]);
            }
        }
        if (array_key_exists('bin_code', $data) && $data['bin_code'] === null) {
            unset($data['bin_code']);
        }

        return $data;
    }

    /** Codes and serial numbers are unique across archived bins too, ignoring case. @param array<string, mixed> $data */
    private function checkUnique(array $data, ?int $ignoreId = null): void
    {
        $errors = [];
        foreach (['bin_code' => 'This bin code is already used (an archived bin counts too).', 'serial_number' => 'This serial number is already registered on another bin (an archived bin counts too).'] as $column => $message) {
            if (! empty($data[$column]) && SmartBin::withTrashed()->whereRaw("UPPER({$column}) = ?", [$data[$column]])->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
                $errors[$column] = $message;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** The next free BIN-0001 style code, counting archived bins. */
    private function nextCode(): string
    {
        $max = SmartBin::withTrashed()->where('bin_code', 'like', 'BIN-%')->pluck('bin_code')
            ->map(fn ($c) => (int) preg_replace('/\D/', '', $c))->max() ?? 0;

        return sprintf('BIN-%04d', $max + 1);
    }

    /** Degrees of latitude / longitude that cover $meters around $lat. @return array{0: float, 1: float} */
    private function box(float $lat, float $meters): array
    {
        $dLat = $meters / 111320;

        return [$dLat, $meters / (111320 * max(0.1, cos(deg2rad($lat))))];
    }

    private function meters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }
}
