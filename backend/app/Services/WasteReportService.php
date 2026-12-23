<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\WasteReportPriority;
use App\Enums\WasteReportStatus;
use App\Enums\WasteReportType;
use App\Jobs\DetectWasteReportDuplicates;
use App\Models\Address;
use App\Models\User;
use App\Models\WasteReport;
use App\Models\WasteReportImage;
use App\Notifications\WasteReportUpdatedNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Waste reports (STEP 08): residents create and track their own reports; staff with
 * waste-reports.manage review, prioritise, assign and move them through the workflow.
 *
 * Every status and priority change is written to its history table in the same
 * transaction as the change itself, together with who made it.
 */
class WasteReportService
{
    /** Statuses that send the reporter an in-app notification and an email. */
    private const NOTIFY = [
        WasteReportStatus::Submitted, WasteReportStatus::UnderReview, WasteReportStatus::Verified, WasteReportStatus::Rejected,
        WasteReportStatus::Assigned, WasteReportStatus::InProgress, WasteReportStatus::Resolved, WasteReportStatus::Closed,
    ];

    public function __construct(private readonly WasteReportImageService $images) {}

    // ---------------------------------------------------------------- queries

    /** @param array<string, mixed> $filters */
    public function paginateForReporter(User $user, array $filters): LengthAwarePaginator
    {
        $query = $user->wasteReports()->getQuery()->with(['category' => fn ($q) => $q->withTrashed(), 'firstImage']);
        $this->applyFilters($query, $filters, admin: false);

        return $query->paginate($this->perPage($filters));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int|string, mixed>  $with  extra relations to eager load
     */
    public function paginateForStaff(array $filters, array $with = []): LengthAwarePaginator
    {
        $query = WasteReport::query()->with(array_merge(['category' => fn ($q) => $q->withTrashed(), 'firstImage', 'user', 'assignee'], $with));
        $this->applyFilters($query, $filters, admin: true);

        return $query->paginate($this->perPage($filters));
    }

    /**
     * Counts per status, plus the total and open illegal dumping reports.
     *
     * @return array<string, int>
     */
    public function summary(?User $reporter = null): array
    {
        $base = WasteReport::query()->when($reporter, fn ($q) => $q->where('user_id', $reporter->id));

        $byStatus = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $counts = ['total' => (int) $byStatus->sum()];
        foreach (WasteReportStatus::cases() as $status) {
            $counts[$status->value] = (int) ($byStatus[$status->value] ?? 0);
        }
        $counts['illegal_dumping'] = (clone $base)->where('report_type', WasteReportType::IllegalDumping->value)->count();
        $counts['illegal_dumping_open'] = (clone $base)->where('report_type', WasteReportType::IllegalDumping->value)
            ->whereNotIn('status', [WasteReportStatus::Rejected->value, WasteReportStatus::Resolved->value, WasteReportStatus::Closed->value])->count();

        return $counts;
    }

    public function loadDetail(WasteReport $report, bool $staff): WasteReport
    {
        $relations = [
            'category' => fn ($q) => $q->withTrashed(),
            'address' => fn ($q) => $q->withTrashed(),
            'images',
            'statusHistory.changedBy',
            'duplicateOf',
        ];
        if (! $staff) {
            $relations[] = 'verificationHistory';
        }
        if ($staff) {
            $relations = array_merge($relations, ['user', 'assignee', 'priorityHistory.changedBy', 'images.analysis.corrector']);
        }

        return $report->load($relations);
    }

    /** Users who may be assigned reports: active staff with waste-reports.handle or .manage. */
    public function assignableStaff(): Collection
    {
        return User::query()
            ->where('status', 'active')
            ->where(fn ($q) => $q
                ->whereHas('roles.permissions', fn ($p) => $p->whereIn('slug', [PermissionSlug::WasteReportsHandle->value, PermissionSlug::WasteReportsManage->value]))
                ->orWhereHas('roles', fn ($r) => $r->where('slug', 'super_admin')))
            ->with('roles')
            ->orderBy('name')
            ->get()
            ->values();
    }

    // ------------------------------------------------------------- reporter

    /**
     * @param  array<string, mixed>  $data  validated StoreWasteReportRequest data
     * @param  list<UploadedFile>  $files
     */
    public function create(User $reporter, array $data, array $files = []): WasteReport
    {
        $written = [];

        try {
            $report = DB::transaction(function () use ($reporter, $data, $files, &$written) {
                $report = new WasteReport($this->reportAttributes($reporter, $data));
                $report->user()->associate($reporter);
                $report->forceFill([
                    'status' => WasteReportStatus::Submitted,
                    'priority' => $data['priority'] ?? WasteReportPriority::Medium->value,
                    'reported_at' => now(),
                ])->save();

                $report->forceFill(['reference_number' => sprintf('WR-%s-%06d', now()->format('Y'), $report->id)])->save();

                $written = $this->images->attach($report, $files);

                $this->recordStatus($report, $reporter, null, WasteReportStatus::Submitted);
                $this->recordPriority($report, $reporter, null, $report->priority, 'Suggested by the reporter.');

                // STEP 09: look for possible duplicates once the response is sent (no queue worker
                // needed, never slows or blocks the submission). Only suggests; never decides.
                DetectWasteReportDuplicates::dispatchAfterResponse($report->id);

                return $report;
            });
        } catch (\Throwable $e) {
            $this->images->deleteFiles($written);
            throw $e;
        }

        $this->notifyReporter($report);

        return $report->refresh();
    }

    /** @param array<string, mixed> $data validated UpdateWasteReportRequest data */
    public function updateByReporter(WasteReport $report, User $reporter, array $data): WasteReport
    {
        $this->ensureEditable($report);

        $type = isset($data['report_type']) ? WasteReportType::from($data['report_type']) : $report->report_type;
        if ($type->requiresImage() && $report->images()->doesntExist()) {
            throw ValidationException::withMessages(['report_type' => 'Illegal dumping reports need at least one photo. Add a photo first.']);
        }

        DB::transaction(function () use ($report, $reporter, $data) {
            $report->fill($this->reportAttributes($reporter, $data, $report));

            if (isset($data['priority']) && $data['priority'] !== $report->priority->value) {
                if ($this->staffChangedPriority($report)) {
                    throw ValidationException::withMessages(['priority' => 'Our team has already reviewed the priority of this report.']);
                }
                $old = $report->priority;
                $report->forceFill(['priority' => $data['priority']]);
                $this->recordPriority($report, $reporter, $old, $report->priority, 'Changed by the reporter.');
            }

            $report->save();
        });

        return $report->refresh();
    }

    /** Withdraws (soft deletes) a report that staff have not started on. History is kept. */
    public function withdraw(WasteReport $report): void
    {
        $this->ensureEditable($report);
        $report->delete();
    }

    /** @param list<UploadedFile> $files */
    public function addImages(WasteReport $report, array $files): WasteReport
    {
        $this->ensureEditable($report);

        $total = $report->images()->count() + count($files);
        if ($total > WasteReportImageService::MAX_IMAGES) {
            throw ValidationException::withMessages(['images' => 'A report can have at most '.WasteReportImageService::MAX_IMAGES.' photos.']);
        }

        $written = [];
        try {
            DB::transaction(function () use ($report, $files, &$written) {
                $written = $this->images->attach($report, $files);
            });
        } catch (\Throwable $e) {
            $this->images->deleteFiles($written);
            throw $e;
        }

        return $report->refresh();
    }

    public function removeImage(WasteReport $report, WasteReportImage $image): void
    {
        $this->ensureEditable($report);
        abort_unless($image->waste_report_id === $report->id, 404);

        if ($report->report_type->requiresImage() && $report->images()->count() <= 1) {
            throw ValidationException::withMessages(['image' => 'Illegal dumping reports need at least one photo. Add another photo before removing this one.']);
        }

        $this->images->delete($image);
    }

    // ---------------------------------------------------------------- staff

    /**
     * `$notify` false skips the reporter notification, for an intermediate step that a
     * caller (such as WasteReportVerificationService) follows with its own message.
     */
    public function changeStatus(WasteReport $report, User $actor, WasteReportStatus $next, ?string $reason = null, ?string $note = null, bool $notify = true): WasteReport
    {
        $current = $report->status;

        if ($current === $next) {
            throw ValidationException::withMessages(['status' => "This report is already {$next->label()}."]);
        }
        if (! $current->canMoveTo($next)) {
            $allowed = implode(', ', array_map(fn ($s) => $s->label(), $current->nextStatuses())) ?: 'none (final status)';
            throw ValidationException::withMessages(['status' => "A {$current->label()} report can't move to {$next->label()}. Allowed: {$allowed}."]);
        }
        if ($current->needsReasonFor($next) && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for this change; the reporter will see it.']);
        }
        if ($next === WasteReportStatus::Assigned && $report->assigned_to === null) {
            throw ValidationException::withMessages(['status' => 'Assign the report to a staff member instead (POST .../assign).']);
        }

        DB::transaction(function () use ($report, $actor, $current, $next, $reason, $note) {
            $report->forceFill(['status' => $next] + $this->timestampsFor($next))->save();
            $this->recordStatus($report, $actor, $current, $next, $reason, $note);
        });

        if ($notify) {
            DB::afterCommit(fn () => $this->notifyReporter($report, $reason));
        }

        return $report->refresh();
    }

    public function changePriority(WasteReport $report, User $actor, WasteReportPriority $priority, string $reason): WasteReport
    {
        if ($report->priority === $priority) {
            throw ValidationException::withMessages(['priority' => "The priority is already {$priority->label()}."]);
        }

        DB::transaction(function () use ($report, $actor, $priority, $reason) {
            $old = $report->priority;
            $report->forceFill(['priority' => $priority])->save();
            $this->recordPriority($report, $actor, $old, $priority, $reason);
        });

        return $report->refresh();
    }

    /** Assigns (or reassigns) a verified report. Moves it to Assigned unless it already is. */
    public function assign(WasteReport $report, User $actor, User $assignee, ?string $note = null): WasteReport
    {
        if (! in_array($report->status, [WasteReportStatus::Verified, WasteReportStatus::Assigned, WasteReportStatus::InProgress], true)) {
            throw ValidationException::withMessages(['assigned_to' => 'Only verified, assigned or in-progress reports can be assigned. Verify it first.']);
        }
        if (! $this->canHandle($assignee) || ! $assignee->isActive()) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member who can handle waste reports.']);
        }
        if ($report->assigned_to === $assignee->id && $report->status === WasteReportStatus::Assigned) {
            throw ValidationException::withMessages(['assigned_to' => "This report is already assigned to {$assignee->name}."]);
        }

        $current = $report->status;
        $statusChanges = $current !== WasteReportStatus::Assigned;
        $internal = trim("Assigned to {$assignee->name}.".($note ? " {$note}" : ''));

        DB::transaction(function () use ($report, $actor, $assignee, $current, $statusChanges, $internal) {
            $report->forceFill([
                'assigned_to' => $assignee->id,
                'assigned_at' => now(),
                'status' => WasteReportStatus::Assigned,
            ])->save();

            $statusChanges
                ? $this->recordStatus($report, $actor, $current, WasteReportStatus::Assigned, null, $internal)
                : $this->recordEvent($report, $actor, 'assignment', $internal);
        });

        if ($statusChanges) {
            $this->notifyReporter($report);
        }

        return $report->refresh();
    }

    public function addNote(WasteReport $report, User $actor, string $note): WasteReport
    {
        $this->recordEvent($report, $actor, 'note', $note);

        return $report;
    }

    /**
     * Puts an assigned or in-progress report back to Verified, with no assignee, when its
     * cleanup job is cancelled (STEP 09). Not one of the moves staff can pick directly.
     */
    public function returnToVerified(WasteReport $report, User $actor, string $reason): WasteReport
    {
        if (! in_array($report->status, [WasteReportStatus::Assigned, WasteReportStatus::InProgress], true)) {
            return $report;
        }

        DB::transaction(function () use ($report, $actor, $reason) {
            $current = $report->status;
            $report->forceFill(['status' => WasteReportStatus::Verified, 'assigned_to' => null, 'assigned_at' => null])->save();
            $this->recordStatus($report, $actor, $current, WasteReportStatus::Verified, null, $reason);
        });

        return $report->refresh();
    }

    /** Records an assignment change that does not move the status (used by cleanup reassignment). */
    public function recordAssignmentEvent(WasteReport $report, User $actor, string $note): void
    {
        $this->recordEvent($report, $actor, 'assignment', $note);
    }

    public function canHandle(User $user): bool
    {
        return $user->hasPermission(PermissionSlug::WasteReportsHandle) || $user->hasPermission(PermissionSlug::WasteReportsManage);
    }

    // -------------------------------------------------------------- helpers

    /**
     * Attributes a reporter may set. Coordinates fall back to the chosen saved address.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function reportAttributes(User $reporter, array $data, ?WasteReport $existing = null): array
    {
        $attributes = array_intersect_key($data, array_flip([
            'address_id', 'waste_category_id', 'title', 'description', 'report_type',
            'latitude', 'longitude', 'location_description', 'observed_at', 'is_anonymous_public',
        ]));

        if (! empty($attributes['address_id']) && (! isset($attributes['latitude']) || ! isset($attributes['longitude']))) {
            $address = Address::where('user_id', $reporter->id)->find($attributes['address_id']);
            if ($address?->latitude !== null) {
                $attributes['latitude'] = $address->latitude;
                $attributes['longitude'] = $address->longitude;
            }
            $attributes['location_description'] ??= $address?->formatted;
        }

        $latitude = $attributes['latitude'] ?? $existing?->latitude;
        $longitude = $attributes['longitude'] ?? $existing?->longitude;
        if ($latitude === null || $longitude === null) {
            throw ValidationException::withMessages(['latitude' => 'Choose the location on the map, use your current location, or pick a saved address that has a map pin.']);
        }

        return $attributes;
    }

    private function ensureEditable(WasteReport $report): void
    {
        abort_unless($report->isEditableByReporter(), 409, 'Our team has started on this report, so it can no longer be changed or withdrawn.');
    }

    private function staffChangedPriority(WasteReport $report): bool
    {
        return $report->priorityHistory()->where(fn ($q) => $q->whereNull('changed_by')->orWhere('changed_by', '!=', $report->user_id))->exists();
    }

    /** @return array<string, mixed> */
    private function timestampsFor(WasteReportStatus $status): array
    {
        return match ($status) {
            WasteReportStatus::Verified => ['verified_at' => now()],
            WasteReportStatus::Resolved => ['resolved_at' => now()],
            WasteReportStatus::Closed => ['closed_at' => now()],
            default => [],
        };
    }

    private function recordStatus(WasteReport $report, User $actor, ?WasteReportStatus $old, WasteReportStatus $new, ?string $reason = null, ?string $note = null): void
    {
        $report->statusHistory()->create([
            'changed_by' => $actor->id,
            'event' => 'status',
            'old_status' => $old,
            'new_status' => $new,
            'change_reason' => $reason ?: null,
            'internal_note' => $note ?: null,
        ]);
    }

    private function recordEvent(WasteReport $report, User $actor, string $event, string $note): void
    {
        $report->statusHistory()->create([
            'changed_by' => $actor->id,
            'event' => $event,
            'old_status' => $report->status,
            'new_status' => $report->status,
            'internal_note' => $note,
        ]);
    }

    private function recordPriority(WasteReport $report, User $actor, ?WasteReportPriority $old, WasteReportPriority $new, ?string $reason): void
    {
        $report->priorityHistory()->create([
            'changed_by' => $actor->id,
            'old_priority' => $old,
            'new_priority' => $new,
            'reason' => $reason,
        ]);
    }

    /** In-app notification now; email through the queue. Only called after a real status change. */
    private function notifyReporter(WasteReport $report, ?string $reason = null): void
    {
        if (! in_array($report->status, self::NOTIFY, true)) {
            return;
        }

        $reporter = $report->user()->first();
        if (! $reporter) {
            return;
        }

        [$headline, $intro] = WasteReportUpdatedNotification::copy($report->status);
        $reporter->appNotifications()->create([
            'title' => "{$headline} {$report->reference_number}",
            'message' => ucfirst($intro).($reason ? " Note from the team: {$reason}" : ''),
            'type' => NotificationType::Report,
            'data' => ['waste_report_id' => $report->id, 'reference_number' => $report->reference_number, 'status' => $report->status->value, 'path' => '/dashboard/waste-reports/'.$report->id],
        ]);

        $reporter->notify(WasteReportUpdatedNotification::for($report, $reason));
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, array $filters, bool $admin): void
    {
        if ($search = $filters['search'] ?? null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($like, $admin) {
                $q->where('reference_number', 'like', $like)->orWhere('title', 'like', $like)->orWhere('location_description', 'like', $like);
                if ($admin) {
                    $q->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like));
                }
            });
        }

        foreach (['status', 'report_type', 'priority', 'waste_category_id'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if ($admin && ! empty($filters['verification_status'])) {
            $query->whereIn('verification_status', (array) $filters['verification_status']);
        }
        if ($admin && ($area = $filters['district'] ?? null)) {
            // District or area: the saved address's district / upazila / area, or the free-text location.
            $like = '%'.addcslashes($area, '%_\\').'%';
            $query->where(fn ($q) => $q
                ->whereHas('address', fn ($a) => $a->withTrashed()->where(fn ($w) => $w->where('district', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('area', 'like', $like)))
                ->orWhere('location_description', 'like', $like));
        }
        if ($admin && ! empty($filters['assigned_to'])) {
            $query->where('assigned_to', $filters['assigned_to']);
        }
        if (! empty($filters['open'])) {
            $query->whereNotIn('status', [WasteReportStatus::Rejected->value, WasteReportStatus::Resolved->value, WasteReportStatus::Closed->value]);
        }
        if (! empty($filters['from'])) {
            $query->where('reported_at', '>=', $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $query->where('reported_at', '<=', $filters['to'].' 23:59:59');
        }

        $sort = $filters['sort'] ?? '-reported_at';
        $column = ltrim($sort, '-');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        if ($column === 'priority') {
            // high > medium > low, not alphabetical
            $query->orderByRaw("FIELD(priority, 'low', 'medium', 'high') {$direction}");
        } else {
            $query->orderBy($column, $direction);
        }
        $query->orderBy('id', 'desc');
    }

    /** @param array<string, mixed> $filters */
    private function perPage(array $filters): int
    {
        return (int) ($filters['per_page'] ?? config('ecocycle.pagination.default_per_page'));
    }
}
