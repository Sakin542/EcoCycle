<?php

namespace App\Services\SmartBins;

use App\Enums\BinProblemSource;
use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Enums\BinReportReview;
use App\Enums\PermissionSlug;
use App\Events\BinProblemReported;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinProblemReporter;
use App\Models\User;
use App\Support\GeoDistance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Residents' "bin is full" reports (STEP 15), built on the STEP 14 problem reports.
 *
 * - A resident picks a public bin, a problem (full, overflowing, damaged, blocked, lid broken),
 *   a note and a photo (required for full and overflowing; re-encoded without location data).
 * - Residents reporting the same open problem are grouped under one problem report
 *   (reporter_count); the same resident cannot report it twice (UNIQUE key). At most
 *   resident_daily_report_limit reports per resident per day (Dhaka time).
 * - The phone location is optional. More than resident_far_warning_meters from the bin is a
 *   warning for staff, never a rejection.
 * - A resident report NEVER sets the level, status or an overflow event. It shows as
 *   "Reported full, not confirmed" until staff, or a collector at the bin, confirm or reject it.
 *   Confirming full / overflowing records the real level as a normal reading (and, for
 *   overflowing, opens a reported overflow event if the level did not) through
 *   SmartBinReadingService.
 */
class BinReportService
{
    public function __construct(
        private readonly BinFileStorage $files,
        private readonly SmartBinReadingService $readings,
    ) {}

    // ---------------------------------------------------------------- residents

    /**
     * Public bins in use near a point (nearest first), or by area, without levels or history.
     *
     * @return Collection<int, array{bin: SmartBin, distance_m: ?int}>
     */
    public function publicBins(?float $lat, ?float $lng, ?float $radiusKm = null, ?string $area = null): Collection
    {
        $query = SmartBin::query()->publicBins()->with(['category', 'openOverflow']);
        if ($area = trim((string) $area)) {
            $like = '%'.addcslashes($area, '%_\\').'%';
            $query->where(fn ($q) => $q->where('area', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('district', 'like', $like)
                ->orWhere('location_note', 'like', $like)->orWhere('name', 'like', $like)->orWhere('bin_code', 'like', $like));
        }
        if ($lat === null || $lng === null) {
            return $query->orderBy('bin_code')->limit(200)->get()->map(fn (SmartBin $b) => ['bin' => $b, 'distance_m' => null]);
        }

        $radiusKm ??= (float) config('ecocycle.bin_monitoring.resident_nearby_radius_km');
        [$dLat, $dLng] = GeoDistance::box($lat, $radiusKm * 1000);

        return $query->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->get()
            ->map(fn (SmartBin $b) => ['bin' => $b, 'distance_m' => (int) round(GeoDistance::meters($lat, $lng, (float) $b->latitude, (float) $b->longitude))])
            ->filter(fn ($r) => $r['distance_m'] <= $radiusKm * 1000)
            ->sortBy('distance_m')->take(200)->values();
    }

    /** @return array{entry: SmartBinProblemReporter, report: SmartBinProblemReport, new_group: bool} */
    public function report(SmartBin $bin, User $resident, BinProblemType $type, ?string $note, ?UploadedFile $photo, ?float $lat = null, ?float $lng = null): array
    {
        if (! in_array($type->value, BinProblemType::residentTypes(), true)) {
            throw ValidationException::withMessages(['type' => 'Choose full, overflowing, damaged, blocked or lid broken.']);
        }
        if ($type->needsResidentPhoto() && ! $photo) {
            throw ValidationException::withMessages(['photo' => 'Add a photo of the bin, so the collector can see it is '.mb_strtolower($type->label()).'.']);
        }
        $limit = (int) config('ecocycle.bin_monitoring.resident_daily_report_limit');
        $dayStart = now(config('ecocycle.collection.timezone'))->startOfDay()->setTimezone(config('app.timezone'));
        if (SmartBinProblemReporter::query()->where('user_id', $resident->id)->where('created_at', '>=', $dayStart)->count() >= $limit) {
            throw new ApiException("You can send up to {$limit} bin reports a day. Please try again tomorrow.", 429);
        }

        $distance = $lat !== null && $lng !== null ? (int) round(GeoDistance::meters($lat, $lng, (float) $bin->latitude, (float) $bin->longitude)) : null;
        $far = $distance !== null && $distance > (int) config('ecocycle.bin_monitoring.resident_far_warning_meters');
        $path = $photo ? $this->files->store($photo, "smart-bins/{$bin->id}/resident-reports") : null;

        try {
            $result = DB::transaction(function () use ($bin, $resident, $type, $note, $path, $lat, $lng, $distance, $far) {
                // One writer per bin at a time, so two residents reporting together join one group.
                $bin = SmartBin::query()->publicBins()->lockForUpdate()->find($bin->id)
                    ?? throw new ApiException('This bin is not in use any more.', 409);
                $key = SmartBinProblemReport::openKey($bin->id, $type);
                $report = SmartBinProblemReport::query()->where('open_key', $key)->lockForUpdate()->first();
                $newGroup = $report === null;
                if ($newGroup) {
                    $report = new SmartBinProblemReport(['type' => $type, 'description' => $note ?: null]);
                    $report->forceFill([
                        'smart_bin_id' => $bin->id, 'reported_by' => $resident->id, 'source' => BinProblemSource::Resident,
                        'photo_path' => $path, 'status' => BinProblemStatus::Open, 'open_key' => $key,
                        'reporter_count' => 0, 'far_reporter_count' => 0,
                    ])->save();
                } elseif (SmartBinProblemReporter::query()->where('problem_report_id', $report->id)->where('user_id', $resident->id)->exists()) {
                    throw new ApiException('You already reported this. You will see the result under My bin reports.', 409);
                }

                $entry = new SmartBinProblemReporter(['note' => $note ?: null]);
                $entry->forceFill([
                    'problem_report_id' => $report->id, 'smart_bin_id' => $bin->id, 'user_id' => $resident->id, 'type' => $type,
                    'photo_path' => $path, 'latitude' => $lat, 'longitude' => $lng, 'distance_m' => $distance, 'far_from_bin' => $far,
                ])->save();
                $report->forceFill([
                    'reporter_count' => $report->reporter_count + 1,
                    'far_reporter_count' => $report->far_reporter_count + ($far ? 1 : 0),
                    'photo_path' => $report->photo_path ?? $path,
                ])->save();

                return ['entry' => $entry, 'report' => $report, 'new_group' => $newGroup];
            });
        } catch (\Throwable $e) {
            $this->files->delete($path);
            throw $e;
        }

        if ($result['new_group']) {
            DB::afterCommit(fn () => BinProblemReported::dispatch($result['report']));
        }

        return $result;
    }

    /** A resident's own reports, newest first. @return Builder<SmartBinProblemReporter> */
    public function mine(User $resident): Builder
    {
        return SmartBinProblemReporter::query()->where('user_id', $resident->id)
            ->with(['smartBin', 'problem'])->orderByDesc('created_at')->orderByDesc('id');
    }

    // ---------------------------------------------------------------- review

    /**
     * Confirms a resident report. Full / overflowing need the real level: it is saved as a
     * normal reading. A collector must be at the bin; staff need not.
     */
    public function confirm(SmartBinProblemReport $report, User $by, ?int $level, ?string $note, ?float $lat = null, ?float $lng = null): SmartBinProblemReport
    {
        return DB::transaction(function () use ($report, $by, $level, $note, $lat, $lng) {
            [$bin, $report] = $this->lockForReview($report, $by, $lat, $lng);
            $limits = config('ecocycle.smart_bins');
            if ($report->type->isFillProblem()) {
                if ($level === null) {
                    throw ValidationException::withMessages(['fill_percentage' => 'Enter the real fill level you see at the bin.']);
                }
                $minimum = $report->type === BinProblemType::Overflowing ? $limits['full'] : $limits['almost_full'];
                if ($level < $minimum) {
                    throw ValidationException::withMessages(['fill_percentage' => "At {$level}% the bin is not {$report->type->label()}. Choose \"Not confirmed\" and keep the level instead."]);
                }
            }

            $reading = $level !== null
                ? $this->readings->record($bin, $by, $level, now(), "Checked resident report #{$report->id}")['reading']
                : null;
            if ($report->type === BinProblemType::Overflowing && ! $bin->openOverflow()->exists()) {
                $this->readings->reportOverflow($bin, $by, "Confirmed resident report #{$report->id}");
            }

            $report->forceFill([
                'status' => BinProblemStatus::InProgress,
                'review_result' => BinReportReview::Confirmed,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
                'review_note' => $note ?: null,
                'confirmed_level' => $level,
                'confirmed_reading_id' => $reading?->id,
            ])->save();

            return $report;
        });
    }

    /** Not confirmed: closes the group. The level seen at the bin (optional) is still saved. */
    public function reject(SmartBinProblemReport $report, User $by, string $note, ?int $level = null, ?float $lat = null, ?float $lng = null): SmartBinProblemReport
    {
        return DB::transaction(function () use ($report, $by, $note, $level, $lat, $lng) {
            [$bin, $report] = $this->lockForReview($report, $by, $lat, $lng);
            $reading = $level !== null
                ? $this->readings->record($bin, $by, $level, now(), "Checked resident report #{$report->id}")['reading']
                : null;
            $report->forceFill([
                'status' => BinProblemStatus::Rejected,
                'open_key' => null,
                'review_result' => BinReportReview::Rejected,
                'reviewed_by' => $by->id,
                'reviewed_at' => now(),
                'review_note' => $note,
                'confirmed_level' => $level,
                'confirmed_reading_id' => $reading?->id,
                'resolved_by' => $by->id,
                'resolved_at' => now(),
                'resolution_note' => $note,
            ])->save();

            return $report;
        });
    }

    /** Reports waiting for a check, for collectors (oldest first, nearest first when located). */
    public function waitingForCollector(?float $lat, ?float $lng): Collection
    {
        $reports = SmartBinProblemReport::query()
            ->where('source', BinProblemSource::Resident->value)->where('status', BinProblemStatus::Open->value)->whereNull('review_result')
            ->whereHas('smartBin', fn ($q) => $q->whereIn('status', ['active', 'full']))
            ->with(['smartBin.category', 'smartBin.openOverflow', 'reporters'])
            ->orderBy('created_at')->limit(100)->get();
        if ($lat === null || $lng === null) {
            return $reports->map(fn ($r) => ['report' => $r, 'distance_m' => null]);
        }

        return $reports->map(fn ($r) => ['report' => $r, 'distance_m' => (int) round(GeoDistance::meters($lat, $lng, (float) $r->smartBin->latitude, (float) $r->smartBin->longitude))])
            ->sortBy('distance_m')->values();
    }

    public function photoUrl(?string $path): ?string
    {
        return $this->files->link($path);
    }

    /** @return array{0: SmartBin, 1: SmartBinProblemReport} */
    private function lockForReview(SmartBinProblemReport $report, User $by, ?float $lat, ?float $lng): array
    {
        // Bin first, then the report: the same order as report(), so the two never deadlock.
        $bin = SmartBin::withTrashed()->lockForUpdate()->findOrFail($report->smart_bin_id);
        $report = SmartBinProblemReport::query()->lockForUpdate()->findOrFail($report->id);
        if ($report->review_result !== null || $report->status !== BinProblemStatus::Open) {
            throw new ApiException('This report was already checked.', 409);
        }
        if ($bin->trashed()) {
            throw new ApiException('This bin is archived.', 409);
        }
        if (! $by->hasPermission(PermissionSlug::SmartBinsManage)) {
            $radius = (int) config('ecocycle.bin_monitoring.collector_confirm_radius_meters');
            if ($lat === null || $lng === null) {
                throw ValidationException::withMessages(['latitude' => "Turn on location: you need to be at the bin (within {$radius} m) to check a report."]);
            }
            $away = (int) round(GeoDistance::meters($lat, $lng, (float) $bin->latitude, (float) $bin->longitude));
            if ($away > $radius) {
                throw ValidationException::withMessages(['latitude' => "You are {$away} m from the bin. Check the report when you are at the bin (within {$radius} m)."]);
            }
        }

        return [$bin, $report];
    }
}
