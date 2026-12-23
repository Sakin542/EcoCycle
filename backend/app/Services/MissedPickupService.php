<?php

namespace App\Services;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\MissedPickupReason;
use App\Enums\MissedPickupStatus;
use App\Models\CollectionRequest;
use App\Models\MissedPickupReport;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Missed pickup reports (STEP 10): residents report, staff review, reschedule or resolve.
 *
 * A pickup is never marked missed just because its time passed: a report can be made once
 * the booked slot has ended (or the run already says missed / partial / completed), and the
 * request only becomes Missed when staff confirm it. One active report per request (also a
 * unique index). Each step is audited and written to the request's status history.
 */
class MissedPickupService
{
    public const DIR = 'missed-pickups';

    public function __construct(
        private readonly CollectionRequestService $requests,
        private readonly CollectionSchedulingService $scheduling,
        private readonly CollectionAssignmentService $assignments,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, ?User $resident = null): LengthAwarePaginator
    {
        return MissedPickupReport::query()
            ->with(['collectionRequest' => fn ($q) => $q->with(['category', 'timeSlot', 'address', 'user']), 'reviewer', 'user'])
            ->when($resident, fn ($q) => $q->where('user_id', $resident->id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['reason'] ?? null, fn ($q, $r) => $q->where('reason', $r))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->whereHas('collectionRequest', fn ($r) => $r->where('request_code', 'like', '%'.addcslashes($s, '%_\\').'%')))
            ->orderByRaw("FIELD(status, 'reported', 'under_review', 'confirmed') = 0")
            ->latest('id')
            ->paginate((int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    /** Requests of the resident that can be reported as missed now. */
    public function reportableRequests(User $resident)
    {
        return CollectionRequest::query()
            ->where('user_id', $resident->id)
            ->whereIn('status', [CollectionRequestStatus::Scheduled->value, CollectionRequestStatus::Assigned->value, CollectionRequestStatus::InProgress->value,
                CollectionRequestStatus::Missed->value, CollectionRequestStatus::Completed->value, CollectionRequestStatus::PartiallyCompleted->value, CollectionRequestStatus::Cancelled->value])
            ->whereDate('requested_date', '>=', now()->subDays(30)->toDateString())
            ->whereDoesntHave('missedPickupReports', fn ($q) => $q->active())
            ->with(['timeSlot', 'category', 'latestCollection'])
            ->latest('requested_date')
            ->get()
            ->filter(fn (CollectionRequest $r) => $this->eligibilityError($r) === null)
            ->values();
    }

    /** @param array{collection_request_id: int, reason: string, description: string} $data */
    public function report(User $resident, array $data, ?UploadedFile $image = null): MissedPickupReport
    {
        $request = CollectionRequest::query()->where('user_id', $resident->id)->find($data['collection_request_id']);
        if (! $request) {
            throw ValidationException::withMessages(['collection_request_id' => 'Choose one of your own pickups.']);
        }
        if ($error = $this->eligibilityError($request)) {
            throw ValidationException::withMessages(['collection_request_id' => $error]);
        }

        $path = $image ? $this->storeImage($image) : null;
        try {
            return DB::transaction(function () use ($request, $resident, $data, $path) {
                if ($request->missedPickupReports()->active()->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['collection_request_id' => 'You already reported this pickup. We are looking into it.']);
                }

                $report = MissedPickupReport::create([
                    'collection_request_id' => $request->id,
                    'collection_id' => $request->latestCollection()->value('id'),
                    'user_id' => $resident->id,
                    'reason' => MissedPickupReason::from($data['reason']),
                    'description' => $data['description'],
                    'image_path' => $path,
                    'status' => MissedPickupStatus::Reported,
                ]);
                $this->requests->record($request, $resident, 'missed_report', $request->status, $request->status, "Missed pickup reported: {$report->reason->label()}.");

                return $report;
            });
        } catch (UniqueConstraintViolationException) {
            $path && Storage::disk('local')->delete($path);
            throw ValidationException::withMessages(['collection_request_id' => 'You already reported this pickup. We are looking into it.']);
        } catch (\Throwable $e) {
            $path && Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    /** Staff review: under_review, confirmed (the request becomes Missed) or rejected (notes required). */
    public function review(MissedPickupReport $report, User $actor, MissedPickupStatus $status, ?string $notes): MissedPickupReport
    {
        if (! in_array($status, [MissedPickupStatus::UnderReview, MissedPickupStatus::Confirmed, MissedPickupStatus::Rejected], true)) {
            throw ValidationException::withMessages(['status' => 'Choose under review, confirmed or rejected.']);
        }
        if ($status === MissedPickupStatus::Rejected && blank($notes)) {
            throw ValidationException::withMessages(['review_notes' => 'Explain to the resident why the report is not accepted.']);
        }

        $after = null;
        $report = DB::transaction(function () use ($report, $actor, $status, $notes, &$after) {
            $report = MissedPickupReport::query()->lockForUpdate()->findOrFail($report->id);
            if (! $report->status->isActive() || $report->status === $status) {
                throw ValidationException::withMessages(['status' => "This report is already {$report->status->label()}."]);
            }
            $request = CollectionRequest::query()->lockForUpdate()->findOrFail($report->collection_request_id);

            $report->forceFill(['status' => $status, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_notes' => $notes ?: $report->review_notes])->save();
            $this->requests->record($request, $actor, 'missed_report', $request->status, $request->status, "Missed pickup report {$status->label()}.".($notes ? " {$notes}" : ''));

            if ($status === MissedPickupStatus::Confirmed && ! in_array($request->status, [CollectionRequestStatus::Missed, CollectionRequestStatus::Cancelled, CollectionRequestStatus::Rejected], true)) {
                $after = $this->assignments->closeActiveRun($request, $actor, CollectionStatus::Missed, $notes ?: $report->reason->label());
                $this->requests->transition($request, $actor, CollectionRequestStatus::Missed, 'Missed pickup confirmed by staff.');
            }
            if ($status === MissedPickupStatus::Rejected) {
                $report->forceFill(['resolved_at' => now(), 'resolution_notes' => $notes])->save();
            }

            return $report;
        });
        $after?->__invoke();

        $request = $report->collectionRequest()->first();
        match ($status) {
            MissedPickupStatus::Confirmed => $this->requests->notifyResident($request, 'pickup_missed', 'Missed pickup confirmed.', 'we checked and confirmed your pickup was missed. We are arranging a new one.', $notes),
            MissedPickupStatus::Rejected => $this->requests->notifyResident($request, 'missed_pickup_rejected', 'Missed pickup report reviewed.', 'we reviewed your report about a missed pickup.', $notes),
            default => null,
        };

        return $report->refresh();
    }

    /**
     * Closes a report: `reschedule` books a new date and slot (and optionally a collector),
     * `resolve` records the outcome without a new pickup.
     *
     * @param  array{action: string, requested_date?: ?string, pickup_time_slot_id?: ?int, collector_id?: ?int, vehicle_id?: ?int, resolution_notes: string}  $data
     */
    public function resolve(MissedPickupReport $report, User $actor, array $data): MissedPickupReport
    {
        if (! $report->status->isActive()) {
            throw ValidationException::withMessages(['action' => "This report is already {$report->status->label()}."]);
        }
        $request = $report->collectionRequest()->firstOrFail();

        if ($data['action'] === 'reschedule') {
            if (empty($data['requested_date']) || empty($data['pickup_time_slot_id'])) {
                throw ValidationException::withMessages(['requested_date' => 'Choose the new date and time slot.']);
            }
            if ($request->status !== CollectionRequestStatus::Missed) {
                // A confirmed miss is needed before rebooking; confirm it now.
                $this->review($report, $actor, MissedPickupStatus::Confirmed, $data['resolution_notes']);
                $request->refresh();
            }
            $this->scheduling->reschedule($request, $actor, $data['requested_date'], (int) $data['pickup_time_slot_id'], 'Rebooked after a missed pickup.');
            if (! empty($data['collector_id'])) {
                $this->assignments->assign($request->refresh(), $actor, (int) $data['collector_id'], isset($data['vehicle_id']) ? (int) $data['vehicle_id'] : null, 'Reassigned after a missed pickup.');
            }
        }

        $status = $data['action'] === 'reschedule' ? MissedPickupStatus::Rescheduled : MissedPickupStatus::Resolved;
        DB::transaction(function () use ($report, $actor, $status, $data, $request) {
            $report->refresh()->forceFill([
                'status' => $status,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $report->reviewed_at ?? now(),
                'resolution_notes' => $data['resolution_notes'],
                'resolved_at' => now(),
            ])->save();
            $this->requests->record($request->refresh(), $actor, 'missed_report', $request->status, $request->status, "Missed pickup report {$status->label()}: {$data['resolution_notes']}");
        });

        $this->requests->notifyResident($request, 'missed_pickup_resolved', $status === MissedPickupStatus::Rescheduled ? 'New pickup booked.' : 'Missed pickup resolved.',
            $status === MissedPickupStatus::Rescheduled ? "we booked a new pickup for {$this->scheduling->when($request)}." : 'we have dealt with your report about a missed pickup.',
            $data['resolution_notes']);

        return $report->refresh();
    }

    public function imageUrl(MissedPickupReport $report): ?string
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $report->image_path && $disk->exists($report->image_path)
            ? $disk->temporaryUrl($report->image_path, now()->addMinutes(30))
            : null;
    }

    /** Why the request can't be reported missed yet, or null. */
    public function eligibilityError(CollectionRequest $request): ?string
    {
        if (in_array($request->status, [CollectionRequestStatus::Pending, CollectionRequestStatus::Approved, CollectionRequestStatus::Rejected], true)) {
            return 'Only scheduled pickups can be reported as missed.';
        }
        $already = in_array($request->status, [CollectionRequestStatus::Missed, CollectionRequestStatus::Completed, CollectionRequestStatus::PartiallyCompleted, CollectionRequestStatus::Cancelled], true);
        $slot = $request->timeSlot()->first();
        $date = Carbon::parse($request->requested_date->toDateString(), config('ecocycle.collection.timezone'));
        $ended = $slot ? $slot->endsAt($date)->isPast() : $date->endOfDay()->isPast();
        if (! $already && ! $ended) {
            return 'You can report a missed pickup once its time slot has ended.';
        }

        return null;
    }

    private function storeImage(UploadedFile $file): string
    {
        $bytes = (string) @file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
        if (! $ext || @imagecreatefromstring($bytes) === false) {
            throw ValidationException::withMessages(['image' => 'The photo must be a JPG, PNG or WebP image.']);
        }
        $path = self::DIR.'/'.Str::uuid()->toString().'.'.$ext;
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }
}
