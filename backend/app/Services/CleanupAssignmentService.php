<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CompletionReviewStatus;
use App\Enums\PermissionSlug;
use App\Enums\ReportVerificationStatus;
use App\Enums\VehicleStatus;
use App\Enums\WasteReportStatus;
use App\Models\CleanupAssignment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteReport;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cleanup jobs for approved waste reports (STEP 09): assignment, scheduling,
 * reassignment, start, completion and the staff check of the finished work.
 *
 * The waste report's operational status follows the job through WasteReportService
 * (assigned → in_progress → resolved), so its status history and reporter
 * notifications stay the single record of progress. A report is resolved only when
 * staff approve the completion. Every job change is audited (RecordsAudit), every step
 * runs in a transaction on locked rows, and a report has at most one active job.
 */
class CleanupAssignmentService
{
    public function __construct(
        private readonly WasteReportService $reports,
        private readonly WorkflowNotifier $notifier,
        private readonly VehicleAvailabilityService $availability,
    ) {}

    // ---------------------------------------------------------------- queries

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, ?User $collector = null): LengthAwarePaginator
    {
        $query = CleanupAssignment::query()->with($this->listRelations())
            ->withCount(['beforeEvidences', 'afterEvidences'])
            ->when($collector, fn ($q) => $q->where('collector_id', $collector->id));

        if (! empty($filters['status'])) {
            $query->whereIn('status', (array) $filters['status']);
        } elseif ($collector && empty($filters['include_closed'])) {
            $query->whereIn('status', [CleanupAssignmentStatus::Assigned->value, CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value, CleanupAssignmentStatus::Completed->value]);
        }
        foreach (['collector_id', 'priority', 'vehicle_id'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->whereHas('report', fn ($r) => $r->where(fn ($w) => $w->where('reference_number', 'like', $like)->orWhere('title', 'like', $like)));
        }
        if (! empty($filters['from'])) {
            $query->where('scheduled_at', '>=', $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $query->where('scheduled_at', '<=', $filters['to'].' 23:59:59');
        }
        if (! empty($filters['awaiting_review'])) {
            $query->whereHas('latestCompletionReview', fn ($r) => $r->where('status', CompletionReviewStatus::AwaitingReview->value));
        }

        $query->orderByRaw("FIELD(status, 'in_progress', 'scheduled', 'assigned', 'pending_assignment', 'completed') = 0")
            ->orderByRaw("FIELD(priority, 'low', 'medium', 'high') DESC")
            ->orderByRaw('scheduled_at IS NULL')
            ->orderBy('scheduled_at')
            ->orderByDesc('id');

        return $query->paginate((int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page')));
    }

    public function loadDetail(CleanupAssignment $assignment): CleanupAssignment
    {
        return $assignment->load([
            ...$this->listRelations(),
            'report.images', 'report.address' => fn ($q) => $q->withTrashed(),
            'assigner', 'reassignedFrom.collector',
            'evidences.uploader',
            'completionReviews' => fn ($q) => $q->with(['submitter', 'reviewer'])->orderBy('id'),
        ])->loadCount(['beforeEvidences', 'afterEvidences']);
    }

    /**
     * Collectors who can be given cleanup work: active users holding waste-reports.handle
     * (Collection Agents), with how many open jobs each has now.
     */
    public function assignableCollectors(): Collection
    {
        return User::query()
            ->where('status', 'active')
            ->whereHas('roles.permissions', fn ($p) => $p->where('slug', PermissionSlug::WasteReportsHandle->value))
            ->withCount(['cleanupAssignments as open_cleanups_count' => fn ($q) => $q->whereIn('status', [
                CleanupAssignmentStatus::Assigned->value, CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value,
            ])])
            ->orderBy('name')
            ->get();
    }

    /**
     * Every vehicle that is not retired or archived, with whether it can go out at `$at`
     * (or today) and why not (STEP 12: VehicleAvailabilityService).
     *
     * @return Collection<int, array{vehicle: Vehicle, available: bool, reason: ?string, warnings: list<string>}>
     */
    public function availableVehicles(?Carbon $at = null): Collection
    {
        return Vehicle::query()->where('current_status', '!=', VehicleStatus::Retired->value)->orderBy('vehicle_code')->get()
            ->map(function (Vehicle $v) use ($at) {
                $check = $at ? $this->availability->check($v, null, null, ['at' => $at]) : $this->availability->check($v, now(config('ecocycle.collection.timezone')));

                return ['vehicle' => $v, 'available' => $check['available'], 'reason' => $check['reasons'][0] ?? null, 'warnings' => $check['warnings']];
            });
    }

    /** Approved reports with no active cleanup job yet, highest priority first. */
    public function reportsAwaitingCleanup(int $limit = 50): Collection
    {
        return WasteReport::query()
            ->where('verification_status', ReportVerificationStatus::Approved->value)
            ->whereIn('status', [WasteReportStatus::Verified->value, WasteReportStatus::Assigned->value, WasteReportStatus::InProgress->value])
            ->whereDoesntHave('cleanupAssignments', fn ($q) => $q->active())
            ->with(['category' => fn ($q) => $q->withTrashed(), 'firstImage'])
            ->orderByRaw("FIELD(priority, 'low', 'medium', 'high') DESC")
            ->orderBy('verified_at')
            ->limit($limit)
            ->get();
    }

    public function isCollector(User $user): bool
    {
        return $user->isActive() && $user->hasPermission(PermissionSlug::WasteReportsHandle);
    }

    // --------------------------------------------------------------- staff

    /**
     * Creates the cleanup job for an approved report. Without a collector it waits as
     * Pending assignment; with one it is Assigned, or Scheduled when a time is given.
     *
     * @param  array{collector_id?: ?int, vehicle_id?: ?int, scheduled_at?: ?string, priority?: ?string, instructions?: ?string}  $data
     */
    public function create(WasteReport $report, User $actor, array $data): CleanupAssignment
    {
        $collector = isset($data['collector_id']) ? $this->collector((int) $data['collector_id']) : null;
        $scheduledAt = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone')) : null;
        $vehicle = isset($data['vehicle_id']) ? $this->vehicle((int) $data['vehicle_id'], $scheduledAt, null, $collector) : null;
        if ($scheduledAt && ! $collector) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a collector before scheduling the cleanup.']);
        }

        try {
            $assignment = DB::transaction(function () use ($report, $actor, $data, $collector, $vehicle, $scheduledAt) {
                $report = WasteReport::query()->lockForUpdate()->findOrFail($report->id);
                $this->ensureEligible($report);

                $assignment = CleanupAssignment::create([
                    'waste_report_id' => $report->id,
                    'collector_id' => $collector?->id,
                    'vehicle_id' => $vehicle?->id,
                    'assigned_by' => $actor->id,
                    'assigned_at' => $collector ? now() : null,
                    'scheduled_at' => $scheduledAt,
                    'priority' => $data['priority'] ?? $report->priority->value,
                    'instructions' => $data['instructions'] ?? null,
                    'status' => $collector ? ($scheduledAt ? CleanupAssignmentStatus::Scheduled : CleanupAssignmentStatus::Assigned) : CleanupAssignmentStatus::PendingAssignment,
                ]);

                if ($collector) {
                    $this->pointReportAt($report, $actor, $collector, $assignment);
                }

                return $assignment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['waste_report_id' => 'This report already has an active cleanup assignment.']);
        }

        if ($collector) {
            $this->notifyAssigned($assignment, $collector);
        }

        return $this->loadDetail($assignment->refresh());
    }

    /**
     * Gives a pending job its collector, or reassigns an active one. A reassignment ends
     * the current job as Reassigned and opens a new one for the new collector, so who did
     * what (and whose photos are whose) stays clear.
     *
     * @param  array{collector_id: int, vehicle_id?: ?int, scheduled_at?: ?string, note?: ?string}  $data
     */
    public function assign(CleanupAssignment $assignment, User $actor, array $data): CleanupAssignment
    {
        $collector = $this->collector((int) $data['collector_id']);
        $scheduledAt = isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone')) : null;
        $vehicle = isset($data['vehicle_id']) && (int) $data['vehicle_id'] !== $assignment->vehicle_id
            ? $this->vehicle((int) $data['vehicle_id'], $scheduledAt ?? $assignment->scheduled_at, $assignment->id, $collector)
            : null;
        $previous = null;

        $result = DB::transaction(function () use ($assignment, $actor, $data, $collector, $vehicle, $scheduledAt, &$previous) {
            $assignment = CleanupAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $report = WasteReport::query()->lockForUpdate()->findOrFail($assignment->waste_report_id);

            if ($assignment->status === CleanupAssignmentStatus::PendingAssignment) {
                $assignment->forceFill([
                    'collector_id' => $collector->id,
                    'vehicle_id' => $vehicle?->id ?? $assignment->vehicle_id,
                    'assigned_at' => now(),
                    'scheduled_at' => $scheduledAt ?? $assignment->scheduled_at,
                    'status' => ($scheduledAt ?? $assignment->scheduled_at) ? CleanupAssignmentStatus::Scheduled : CleanupAssignmentStatus::Assigned,
                ])->save();
                $this->pointReportAt($report, $actor, $collector, $assignment, $data['note'] ?? null);

                return $assignment;
            }

            if (! $assignment->status->canMoveTo(CleanupAssignmentStatus::Reassigned)) {
                throw ValidationException::withMessages(['collector_id' => "A cleanup that is {$assignment->status->label()} can't be reassigned."]);
            }
            if ($assignment->collector_id === $collector->id) {
                throw ValidationException::withMessages(['collector_id' => "This cleanup is already assigned to {$collector->name}."]);
            }

            $previous = $assignment->collector()->first();
            $assignment->forceFill(['status' => CleanupAssignmentStatus::Reassigned])->save();

            $next = CleanupAssignment::create([
                'waste_report_id' => $report->id,
                'collector_id' => $collector->id,
                'vehicle_id' => $vehicle?->id ?? $assignment->vehicle_id,
                'assigned_by' => $actor->id,
                'reassigned_from_id' => $assignment->id,
                'assigned_at' => now(),
                'scheduled_at' => $scheduledAt ?? $assignment->scheduled_at,
                'priority' => $assignment->priority,
                'instructions' => $assignment->instructions,
                'status' => ($scheduledAt ?? $assignment->scheduled_at) ? CleanupAssignmentStatus::Scheduled : CleanupAssignmentStatus::Assigned,
            ]);
            $this->pointReportAt($report, $actor, $collector, $next, $data['note'] ?? null);

            return $next;
        });

        $this->notifyAssigned($result, $collector);
        if ($previous && $previous->id !== $collector->id) {
            $this->notifier->send($previous, $result->report()->first(), 'cleanup_unassigned', 'Cleanup reassigned.',
                'this cleanup has been given to another collector. You no longer need to attend.',
                '/collector/cleanup-assignments', data: ['cleanup_assignment_id' => $assignment->id], email: false);
        }

        return $this->loadDetail($result->refresh());
    }

    /**
     * Schedules (or reschedules), starts or cancels a job. Collectors may only start their
     * own job; scheduling and cancelling are for staff.
     *
     * @param  array{status: string, scheduled_at?: ?string, reason?: ?string}  $data
     */
    public function changeStatus(CleanupAssignment $assignment, User $actor, array $data, bool $staff): CleanupAssignment
    {
        $next = CleanupAssignmentStatus::from($data['status']);
        if (! in_array($next, [CleanupAssignmentStatus::Scheduled, CleanupAssignmentStatus::InProgress, CleanupAssignmentStatus::Cancelled], true)) {
            $hint = $next === CleanupAssignmentStatus::Completed ? ' Use submit-completion with after photos.' : ($next === CleanupAssignmentStatus::Reassigned ? ' Use assign with the new collector.' : '');
            throw ValidationException::withMessages(['status' => "Set the status to scheduled, in_progress or cancelled here.{$hint}"]);
        }
        if (! $staff && $next !== CleanupAssignmentStatus::InProgress) {
            abort(403, 'Only staff can schedule or cancel a cleanup.');
        }

        $event = null;
        $assignment = DB::transaction(function () use ($assignment, $actor, $next, $data, &$event) {
            $assignment = CleanupAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $report = WasteReport::query()->lockForUpdate()->findOrFail($assignment->waste_report_id);
            $current = $assignment->status;

            if (! $current->canMoveTo($next)) {
                $allowed = implode(', ', array_map(fn ($s) => $s->label(), $current->nextStatuses())) ?: 'none (final status)';
                throw ValidationException::withMessages(['status' => "A {$current->label()} cleanup can't move to {$next->label()}. Allowed: {$allowed}."]);
            }

            switch ($next) {
                case CleanupAssignmentStatus::Scheduled:
                    if (empty($data['scheduled_at'])) {
                        throw ValidationException::withMessages(['scheduled_at' => 'Choose the date and time of the cleanup.']);
                    }
                    $at = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));
                    if ($assignment->scheduled_at?->equalTo($at)) {
                        throw ValidationException::withMessages(['scheduled_at' => 'The cleanup is already scheduled for that time.']);
                    }
                    $event = $assignment->scheduled_at ? 'cleanup_rescheduled' : 'cleanup_scheduled';
                    $assignment->forceFill(['status' => $next, 'scheduled_at' => $at])->save();
                    break;

                case CleanupAssignmentStatus::InProgress:
                    $assignment->forceFill(['status' => $next, 'started_at' => $assignment->started_at ?? now()])->save();
                    if ($report->status === WasteReportStatus::Assigned) {
                        // Tells the reporter "Work has started".
                        $this->reports->changeStatus($report, $actor, WasteReportStatus::InProgress, null, "Cleanup #{$assignment->id} started.");
                    }
                    $event = 'cleanup_started';
                    break;

                case CleanupAssignmentStatus::Cancelled:
                    if (blank($data['reason'] ?? null)) {
                        throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling the cleanup.']);
                    }
                    $assignment->forceFill(['status' => $next, 'cancelled_at' => now(), 'cancellation_reason' => $data['reason']])->save();
                    $this->reports->returnToVerified($report, $actor, "Cleanup #{$assignment->id} cancelled: {$data['reason']}");
                    $event = 'cleanup_cancelled';
                    break;
            }

            return $assignment;
        });

        $this->notifyStatus($assignment->refresh(), $event, $data['reason'] ?? null);

        return $this->loadDetail($assignment);
    }

    // ------------------------------------------------------------ collector

    /** The collector hands the work in. Needs at least one after photo; staff then check it. */
    public function submitCompletion(CleanupAssignment $assignment, User $collector, ?string $notes): CleanupAssignment
    {
        $assignment = DB::transaction(function () use ($assignment, $collector, $notes) {
            $assignment = CleanupAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if ($assignment->status !== CleanupAssignmentStatus::InProgress) {
                throw ValidationException::withMessages(['status' => "Only a cleanup in progress can be submitted as done. This one is {$assignment->status->label()}."]);
            }
            if ($assignment->afterEvidences()->doesntExist()) {
                throw ValidationException::withMessages(['after_photos' => 'Add at least one photo of the site after the cleanup before submitting it.']);
            }

            $assignment->forceFill([
                'status' => CleanupAssignmentStatus::Completed,
                'completed_at' => now(),
                'completion_notes' => $notes ?: null,
            ])->save();
            $assignment->completionReviews()->create([
                'submitted_by' => $collector->id,
                'submission_notes' => $notes ?: null,
                'submitted_at' => now(),
                'status' => CompletionReviewStatus::AwaitingReview,
            ]);

            return $assignment;
        });

        $report = $assignment->report()->first();
        $this->notifier->send($assignment->assigner()->first(), $report, 'cleanup_completion_submitted', 'Cleanup submitted for review.',
            "{$collector->name} reports that the cleanup of {$report->reference_number} is done. Please check the before and after photos.",
            '/admin/cleanup-assignments?review='.$assignment->id, $notes, data: ['cleanup_assignment_id' => $assignment->id]);

        return $this->loadDetail($assignment->refresh());
    }

    // ---------------------------------------------------------------- review

    /**
     * Staff check of a submitted cleanup. Approving resolves the report (and tells the
     * reporter); rejecting or asking for more evidence sends the job back to the
     * collector. Photos alone never resolve a report: a person approves it.
     */
    public function reviewCompletion(CleanupAssignment $assignment, User $actor, CompletionReviewStatus $decision, ?string $notes): CleanupAssignment
    {
        if ($decision === CompletionReviewStatus::AwaitingReview) {
            throw ValidationException::withMessages(['decision' => 'Choose approve, reject or request more evidence.']);
        }
        if ($decision !== CompletionReviewStatus::CompletionApproved && blank($notes)) {
            throw ValidationException::withMessages(['review_notes' => 'Tell the collector what is missing or needs redoing.']);
        }

        $assignment = DB::transaction(function () use ($assignment, $actor, $decision, $notes) {
            $assignment = CleanupAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $review = $assignment->latestCompletionReview()->lockForUpdate()->first();

            if ($assignment->status !== CleanupAssignmentStatus::Completed || $review?->status !== CompletionReviewStatus::AwaitingReview) {
                throw ValidationException::withMessages(['decision' => 'This cleanup is not waiting for a completion review.']);
            }
            abort_if($assignment->collector_id === $actor->id, 403, 'You cannot review a cleanup you carried out yourself.');

            $review->forceFill(['status' => $decision, 'reviewed_by' => $actor->id, 'review_notes' => $notes ?: null, 'reviewed_at' => now()])->save();

            if ($decision === CompletionReviewStatus::CompletionApproved) {
                $report = WasteReport::query()->lockForUpdate()->findOrFail($assignment->waste_report_id);
                if ($report->status === WasteReportStatus::Assigned) {
                    $this->reports->changeStatus($report, $actor, WasteReportStatus::InProgress, notify: false);
                }
                if ($report->status === WasteReportStatus::InProgress) {
                    // Tells the reporter "Your report is resolved".
                    $this->reports->changeStatus($report, $actor, WasteReportStatus::Resolved,
                        'The cleanup was completed and checked by our team.', $notes ? "Completion review: {$notes}" : null);
                }
            } else {
                $assignment->forceFill(['status' => CleanupAssignmentStatus::InProgress, 'completed_at' => null])->save();
            }

            return $assignment;
        });

        $copy = match ($decision) {
            CompletionReviewStatus::CompletionApproved => ['cleanup_completion_approved', 'Cleanup approved.', 'your cleanup was checked and approved. Thank you for your work.'],
            CompletionReviewStatus::CompletionRejected => ['cleanup_completion_rejected', 'Cleanup needs more work.', 'the cleanup was checked and is not finished yet. Please see the note, return to the site and submit it again.'],
            default => ['cleanup_evidence_requested', 'More cleanup photos needed.', 'please add more photos of the cleaned site and submit the cleanup again.'],
        };
        $this->notifier->send($assignment->collector()->first(), $assignment->report()->first(), $copy[0], $copy[1], $copy[2],
            '/collector/cleanup-assignments?open='.$assignment->id, $notes, data: ['cleanup_assignment_id' => $assignment->id]);

        return $this->loadDetail($assignment->refresh());
    }

    // -------------------------------------------------------------- helpers

    /** @return array<int|string, mixed> */
    private function listRelations(): array
    {
        return [
            'report' => fn ($q) => $q->with(['category' => fn ($c) => $c->withTrashed(), 'firstImage']),
            'collector', 'vehicle', 'latestCompletionReview',
        ];
    }

    private function ensureEligible(WasteReport $report): void
    {
        if ($report->verification_status !== ReportVerificationStatus::Approved) {
            throw ValidationException::withMessages(['waste_report_id' => "Only approved reports can be assigned for cleanup. This one is {$report->verification_status->label()}."]);
        }
        if (! in_array($report->status, [WasteReportStatus::Verified, WasteReportStatus::Assigned, WasteReportStatus::InProgress], true)) {
            throw ValidationException::withMessages(['waste_report_id' => "A {$report->status->label()} report can't be assigned for cleanup."]);
        }
        if ($report->cleanupAssignments()->active()->exists()) {
            throw ValidationException::withMessages(['waste_report_id' => 'This report already has an active cleanup assignment. Reassign it instead.']);
        }
    }

    private function collector(int $id): User
    {
        $user = User::query()->find($id);
        if (! $user || ! $this->isCollector($user)) {
            throw ValidationException::withMessages(['collector_id' => 'Choose an active collector who can carry out cleanups.']);
        }

        return $user;
    }

    /** STEP 12: the same availability check as pickups (status, maintenance, documents, other work at that time). */
    private function vehicle(int $id, ?Carbon $at = null, ?int $ignoreCleanupId = null, ?User $collector = null): Vehicle
    {
        $vehicle = Vehicle::withTrashed()->find($id);
        if (! $vehicle) {
            throw ValidationException::withMessages(['vehicle_id' => 'This vehicle does not exist.']);
        }
        $reason = $at
            ? $this->availability->reason($vehicle, null, null, ['at' => $at, 'ignore_cleanup_id' => $ignoreCleanupId, 'collector_user_id' => $collector?->id])
            : $this->availability->reason($vehicle);
        if ($reason) {
            throw ValidationException::withMessages(['vehicle_id' => $reason]);
        }

        return $vehicle;
    }

    /** Keeps the report's assignee and operational status in step with its cleanup job. */
    private function pointReportAt(WasteReport $report, User $actor, User $collector, CleanupAssignment $assignment, ?string $note = null): void
    {
        $internal = trim("Cleanup #{$assignment->id} assigned to {$collector->name}.".($note ? " {$note}" : ''));
        $report->forceFill(['assigned_to' => $collector->id, 'assigned_at' => now()])->save();

        match ($report->status) {
            // Tells the reporter "Your report is assigned".
            WasteReportStatus::Verified => $this->reports->changeStatus($report, $actor, WasteReportStatus::Assigned, null, $internal),
            WasteReportStatus::InProgress => $this->reports->changeStatus($report, $actor, WasteReportStatus::Assigned, 'The cleanup was handed to another team member.', $internal),
            default => $this->reports->recordAssignmentEvent($report, $actor, $internal),
        };
    }

    private function notifyAssigned(CleanupAssignment $assignment, User $collector): void
    {
        $assignment->loadMissing(['report', 'vehicle']);
        $rows = array_filter([
            'Priority' => $assignment->priority->label(),
            'Scheduled' => $assignment->scheduled_at?->format('j M Y, H:i'),
            'Vehicle' => $assignment->vehicle?->vehicle_code,
        ]);

        $this->notifier->send($collector, $assignment->report, 'cleanup_assigned', 'New cleanup assigned to you.',
            "you have been assigned the cleanup for {$assignment->report->reference_number}. Open it for the location and instructions.",
            '/collector/cleanup-assignments?open='.$assignment->id, $assignment->instructions, $rows,
            ['cleanup_assignment_id' => $assignment->id]);
    }

    private function notifyStatus(CleanupAssignment $assignment, ?string $event, ?string $reason): void
    {
        $report = $assignment->report()->first();
        $collector = $assignment->collector()->first();
        $data = ['cleanup_assignment_id' => $assignment->id];
        $when = $assignment->scheduled_at?->format('j M Y, H:i');

        match ($event) {
            'cleanup_scheduled', 'cleanup_rescheduled' => (function () use ($event, $collector, $report, $assignment, $data, $when) {
                $verb = $event === 'cleanup_rescheduled' ? 'rescheduled' : 'scheduled';
                $key = "{$event}:{$assignment->id}:{$assignment->scheduled_at?->toIso8601String()}";
                $this->notifier->send($collector, $report, $event, "Cleanup {$verb}.", "the cleanup for {$report->reference_number} is {$verb} for {$when}.",
                    '/collector/cleanup-assignments?open='.$assignment->id, rows: ['Scheduled' => (string) $when], data: $data, dedupeKey: $key);
                if ($event === 'cleanup_rescheduled') {
                    $this->notifier->send($report->user()->first(), $report, $event, 'Cleanup rescheduled.', "the cleanup of the waste you reported is now planned for {$when}.",
                        "/dashboard/waste-reports/{$report->id}", data: $data, email: false, dedupeKey: $key);
                }
            })(),
            // The reporter already hears "Work has started" from the report status change; tell the assigning admin.
            'cleanup_started' => $this->notifier->send($assignment->assigner()->first(), $report, $event, 'Cleanup started.',
                "{$collector?->name} has started the cleanup of {$report->reference_number}.", '/admin/cleanup-assignments?review='.$assignment->id,
                data: $data, email: false),
            'cleanup_cancelled' => $this->notifier->send($collector, $report, $event, 'Cleanup cancelled.',
                "the cleanup for {$report->reference_number} has been cancelled. You no longer need to attend.",
                '/collector/cleanup-assignments', $reason, data: $data),
            default => null,
        };
    }
}
