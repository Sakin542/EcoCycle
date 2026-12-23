<?php

namespace App\Services;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\CompletionReviewStatus;
use App\Enums\EvidenceAssessment;
use App\Enums\ReportVerificationStatus;
use App\Enums\WasteReportStatus;
use App\Models\CleanupAssignment;
use App\Models\CleanupCompletionReview;
use App\Models\User;
use App\Models\WasteReport;
use App\Models\WasteReportDuplicate;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verification of waste reports by staff (STEP 09).
 *
 * The verification status (pending → under_review → approved | rejected | duplicate,
 * with needs_more_evidence in between) is separate from the operational status. Each
 * decision moves the operational status through WasteReportService, so the existing
 * status history and reporter notifications keep working, and writes a row to
 * waste_report_verification_histories with the staff member, time, reason and notes.
 *
 * Every decision runs in a transaction on a locked report row, so two reviewers can't
 * decide the same report at once. Staff can't verify a report they submitted themselves.
 */
class WasteReportVerificationService
{
    /** A reporter may add this many photos in total once more evidence is requested. */
    public const MAX_IMAGES_WITH_EVIDENCE = 10;

    public function __construct(
        private readonly WasteReportService $reports,
        private readonly WasteReportImageService $images,
        private readonly WorkflowNotifier $notifier,
    ) {}

    // ---------------------------------------------------------------- queries

    /**
     * The verification queue: open reports by default (`scope=all` for every report).
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateQueue(array $filters): LengthAwarePaginator
    {
        if (empty($filters['verification_status']) && ($filters['scope'] ?? 'open') === 'open') {
            $filters['verification_status'] = array_map(fn ($s) => $s->value, array_filter(ReportVerificationStatus::cases(), fn ($s) => $s->isOpen()));
        }
        $filters['sort'] ??= 'reported_at';

        return $this->reports->paginateForStaff($filters, ['verifier', 'address' => fn ($q) => $q->withTrashed()]);
    }

    /** @return array<string, int> counts for the dashboard cards */
    public function stats(): array
    {
        $byStatus = WasteReport::query()->selectRaw('verification_status, COUNT(*) AS total')->groupBy('verification_status')->pluck('total', 'verification_status');
        $counts = ['total' => (int) $byStatus->sum()];
        foreach (ReportVerificationStatus::cases() as $status) {
            $counts[$status->value] = (int) ($byStatus[$status->value] ?? 0);
        }

        $counts['awaiting_cleanup'] = WasteReport::query()
            ->where('verification_status', ReportVerificationStatus::Approved->value)
            ->where('status', WasteReportStatus::Verified->value)
            ->whereDoesntHave('cleanupAssignments', fn ($q) => $q->active())
            ->count();
        $counts['cleanup_active'] = CleanupAssignment::query()->whereIn('status', [
            CleanupAssignmentStatus::PendingAssignment->value, CleanupAssignmentStatus::Assigned->value,
            CleanupAssignmentStatus::Scheduled->value, CleanupAssignmentStatus::InProgress->value,
        ])->count();
        $counts['awaiting_completion_review'] = CleanupCompletionReview::query()->where('status', CompletionReviewStatus::AwaitingReview->value)->count();
        $counts['cleanup_completed'] = CleanupCompletionReview::query()->where('status', CompletionReviewStatus::CompletionApproved->value)->distinct()->count('cleanup_assignment_id');
        $counts['duplicate_suggestions'] = WasteReportDuplicate::query()->pending()->count();

        return $counts;
    }

    public function loadDetail(WasteReport $report): WasteReport
    {
        return $this->reports->loadDetail($report, staff: true)->load([
            'verifier', 'evidenceReviewer', 'duplicateOf',
            'verificationHistory.admin',
            'cleanupAssignments' => fn ($q) => $q->with(['collector', 'vehicle', 'latestCompletionReview']),
        ]);
    }

    // ------------------------------------------------------------- decisions

    /** Pending → Under review. Moves a submitted report to under review (the reporter is told). */
    public function startReview(WasteReport $report, User $actor, ?string $notes = null): WasteReport
    {
        return $this->decide($report, $actor, function (WasteReport $report) use ($actor, $notes) {
            if ($report->verification_status !== ReportVerificationStatus::Pending) {
                throw ValidationException::withMessages(['verification_status' => "This report is already {$report->verification_status->label()}."]);
            }

            if ($report->status === WasteReportStatus::Submitted) {
                $this->reports->changeStatus($report, $actor, WasteReportStatus::UnderReview, null, $notes);
            }
            $this->transition($report, $actor, ReportVerificationStatus::UnderReview, 'decision', null, $notes);
        });
    }

    /** Approves the report: it becomes eligible for cleanup assignment. */
    public function approve(WasteReport $report, User $actor, ?string $notes = null, ?string $message = null): WasteReport
    {
        return $this->decide($report, $actor, function (WasteReport $report) use ($actor, $notes, $message) {
            $this->ensureOpen($report);
            $this->ensureUnderReview($report, $actor);

            $report->forceFill([
                'verified_by' => $actor->id,
                'verification_notes' => $notes ?: null,
                'rejection_reason' => null,
                'evidence_request_reason' => null,
            ]);
            $this->transition($report, $actor, ReportVerificationStatus::Approved, 'decision', $message, $notes);
            // Sets verified_at and tells the reporter ("Your report is verified").
            $this->reports->changeStatus($report, $actor, WasteReportStatus::Verified, $message, $notes);
        });
    }

    /** Rejects the report. The reason is required and shown to the reporter; evidence and history are kept. */
    public function reject(WasteReport $report, User $actor, string $reason, ?string $notes = null): WasteReport
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for rejecting this report; the reporter will see it.']);
        }

        return $this->decide($report, $actor, function (WasteReport $report) use ($actor, $reason, $notes) {
            $approvedNotStarted = $report->verification_status === ReportVerificationStatus::Approved
                && $report->status === WasteReportStatus::Verified
                && $report->cleanupAssignments()->active()->doesntExist();
            if (! $report->verification_status->isOpen() && ! $approvedNotStarted) {
                throw ValidationException::withMessages(['verification_status' => "A report that is {$report->verification_status->label()} can't be rejected."]);
            }
            $this->ensureUnderReview($report, $actor);

            $report->forceFill([
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_notes' => $notes ?: null,
                'rejection_reason' => $reason,
            ]);
            $this->transition($report, $actor, ReportVerificationStatus::Rejected, 'decision', $reason, $notes);
            $this->reports->changeStatus($report, $actor, WasteReportStatus::Rejected, $reason, $notes);
        });
    }

    /** Asks the reporter for more photos or information. Earlier evidence is kept. */
    public function requestEvidence(WasteReport $report, User $actor, string $reason, ?string $notes = null): WasteReport
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Explain what extra evidence is needed; the reporter will see it.']);
        }

        $report = $this->decide($report, $actor, function (WasteReport $report) use ($actor, $reason, $notes) {
            $this->ensureOpen($report);
            if ($report->verification_status === ReportVerificationStatus::NeedsMoreEvidence) {
                throw ValidationException::withMessages(['verification_status' => 'More evidence has already been requested for this report.']);
            }
            $this->ensureUnderReview($report, $actor);

            $report->forceFill(['evidence_request_reason' => $reason]);
            $this->transition($report, $actor, ReportVerificationStatus::NeedsMoreEvidence, 'decision', $reason, $notes);
        });

        $this->notifier->send($report->user()->first(), $report, 'evidence_requested', 'More evidence needed for your report.',
            'our team needs a little more information before we can act on your report. Please add photos or details.',
            "/dashboard/waste-reports/{$report->id}", $reason, actionText: 'Add evidence');

        return $report;
    }

    /** Records whether the supplied evidence is good enough. Internal notes stay with staff. */
    public function reviewEvidence(WasteReport $report, User $actor, EvidenceAssessment $assessment, ?string $notes = null): WasteReport
    {
        return $this->decide($report, $actor, function (WasteReport $report) use ($actor, $assessment, $notes) {
            if (! $report->verification_status->isOpen()) {
                throw ValidationException::withMessages(['evidence_status' => "The evidence of a report that is {$report->verification_status->label()} can no longer be reviewed."]);
            }

            $report->forceFill([
                'evidence_status' => $assessment,
                'evidence_reviewed_by' => $actor->id,
                'evidence_reviewed_at' => now(),
            ])->save();
            $this->record($report, $actor, 'evidence_review', $report->verification_status, $report->verification_status, $assessment->label(), $notes);
        }, allowOwn: false);
    }

    /**
     * Marks $report a confirmed duplicate of $original. Called by DuplicateDetectionService
     * inside its transaction; the report is closed for verification (operationally
     * rejected) but nothing is deleted.
     */
    public function markDuplicate(WasteReport $report, WasteReport $original, User $actor, ?string $notes = null): void
    {
        if ($report->id === $original->id) {
            throw ValidationException::withMessages(['decision' => 'A report cannot be a duplicate of itself.']);
        }
        if ($original->verification_status === ReportVerificationStatus::Duplicate) {
            throw ValidationException::withMessages(['decision' => "{$original->reference_number} is itself a duplicate. Link to its original report instead."]);
        }
        $this->ensureNotOwn($report, $actor);
        $this->ensureOpen($report, 'decision');

        $reason = "This report describes the same problem as {$original->reference_number}, which our team is already handling.";

        DB::transaction(function () use ($report, $original, $actor, $notes, $reason) {
            $this->ensureUnderReview($report, $actor);
            $report->forceFill([
                'duplicate_of_id' => $original->id,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_notes' => $notes ?: null,
            ]);
            $this->transition($report, $actor, ReportVerificationStatus::Duplicate, 'duplicate', $reason, $notes);
            $this->reports->changeStatus($report, $actor, WasteReportStatus::Rejected, $reason, $notes, notify: false);
        });

        DB::afterCommit(fn () => $this->notifier->send($report->user()->first(), $report, 'duplicate_confirmed',
            'Your report matches an existing one.',
            'another resident already reported this waste problem, so we are handling both reports together. Thank you for reporting it.',
            "/dashboard/waste-reports/{$report->id}", $reason, ['Original report' => (string) $original->reference_number]));
    }

    // -------------------------------------------------------------- reporter

    /**
     * The reporter answers a request for more evidence: extra photos and/or information.
     * Nothing already submitted is changed or removed; the report goes back to review.
     *
     * @param  list<UploadedFile>  $files
     */
    public function submitAdditionalEvidence(WasteReport $report, User $reporter, ?string $information, array $files): WasteReport
    {
        abort_unless($report->acceptsMoreEvidence(), 409, 'Our team has not asked for more evidence on this report.');
        if (blank($information) && $files === []) {
            throw ValidationException::withMessages(['information' => 'Add at least one photo or some more information.']);
        }
        if ($report->images()->count() + count($files) > self::MAX_IMAGES_WITH_EVIDENCE) {
            throw ValidationException::withMessages(['images' => 'A report can have at most '.self::MAX_IMAGES_WITH_EVIDENCE.' photos in total.']);
        }

        $requester = $report->verificationHistory()->with('admin')
            ->where('new_verification_status', ReportVerificationStatus::NeedsMoreEvidence->value)
            ->latest('id')->first()?->admin;

        $written = [];
        try {
            DB::transaction(function () use ($report, $information, $files, &$written) {
                $report = WasteReport::query()->lockForUpdate()->findOrFail($report->id);
                abort_unless($report->acceptsMoreEvidence(), 409, 'Our team has not asked for more evidence on this report.');

                $written = $this->images->attach($report, $files);
                $count = count($files);
                $summary = trim(($count ? "{$count} photo".($count > 1 ? 's' : '').' added. ' : '').(string) $information);

                $old = $report->verification_status;
                $report->forceFill(['verification_status' => ReportVerificationStatus::UnderReview])->save();
                // admin_id NULL: the reporter's own submission.
                $report->verificationHistory()->create([
                    'admin_id' => null,
                    'event' => 'evidence_submitted',
                    'old_verification_status' => $old,
                    'new_verification_status' => ReportVerificationStatus::UnderReview,
                    'decision_reason' => $summary,
                ]);
            });
        } catch (\Throwable $e) {
            $this->images->deleteFiles($written);
            throw $e;
        }

        $report->refresh();
        $this->notifier->send($requester, $report, 'evidence_submitted', 'New evidence was added.',
            "the reporter of {$report->reference_number} added the evidence you asked for. It is back in the verification queue.",
            "/admin/waste-report-verification/{$report->id}", actionText: 'Review the report');

        return $report;
    }

    // -------------------------------------------------------------- helpers

    /**
     * Runs a decision on a freshly locked copy of the report, inside a transaction.
     *
     * @param  callable(WasteReport): void  $work
     */
    private function decide(WasteReport $report, User $actor, callable $work, bool $allowOwn = false): WasteReport
    {
        if (! $allowOwn) {
            $this->ensureNotOwn($report, $actor);
        }

        $locked = DB::transaction(function () use ($report, $work) {
            $locked = WasteReport::query()->lockForUpdate()->findOrFail($report->id);
            $work($locked);

            return $locked;
        });

        return $locked->refresh();
    }

    private function ensureNotOwn(WasteReport $report, User $actor): void
    {
        abort_if($report->user_id === $actor->id, 403, 'You cannot verify a report you submitted yourself. Ask another administrator.');
    }

    private function ensureOpen(WasteReport $report, string $field = 'verification_status'): void
    {
        if (! $report->verification_status->isOpen()) {
            throw ValidationException::withMessages([$field => "This report is already {$report->verification_status->label()}."]);
        }
    }

    /** A submitted report passes through Under review first; the reporter gets one message for the decision. */
    private function ensureUnderReview(WasteReport $report, User $actor): void
    {
        if ($report->status === WasteReportStatus::Submitted) {
            $this->reports->changeStatus($report, $actor, WasteReportStatus::UnderReview, notify: false);
        }
    }

    /** Saves the new verification status (with any attributes already filled) and records it. */
    private function transition(WasteReport $report, User $actor, ReportVerificationStatus $next, string $event, ?string $reason, ?string $notes): void
    {
        $old = $report->verification_status;
        $report->forceFill(['verification_status' => $next])->save();
        $this->record($report, $actor, $event, $old, $next, $reason, $notes);
    }

    private function record(WasteReport $report, User $actor, string $event, ?ReportVerificationStatus $old, ReportVerificationStatus $new, ?string $reason, ?string $notes): void
    {
        $report->verificationHistory()->create([
            'admin_id' => $actor->id,
            'event' => $event,
            'old_verification_status' => $old,
            'new_verification_status' => $new,
            'decision_reason' => $reason ?: null,
            'internal_notes' => $notes ?: null,
        ]);
    }
}
