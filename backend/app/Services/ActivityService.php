<?php

namespace App\Services;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\SubmissionStatus;
use App\Enums\WasteReportStatus;
use App\Models\CollectionStatusHistory;
use App\Models\RecyclingSubmissionHistory;
use App\Models\Reward;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankTransaction;
use App\Models\WasteReportStatusHistory;
use App\Services\WasteBank\WasteBankPresenter;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * One timeline of what happened to the user's own things: their pickups (status history
 * of their collection requests), their waste reports (status history, with the reason
 * shown to the reporter) and their points. Staff-only notes are never included.
 */
class ActivityService
{
    /** Newest entries looked at per source; the timeline covers at most this much history. */
    private const PER_SOURCE = 300;

    public const TYPES = ['pickup', 'report', 'reward', 'recycling', 'waste_bank'];

    public function paginate(User $user, ?string $type = null, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $items = collect()
            ->when(! $type || $type === 'pickup', fn (Collection $c) => $c->concat($this->pickups($user)))
            ->when(! $type || $type === 'report', fn (Collection $c) => $c->concat($this->reports($user)))
            ->when(! $type || $type === 'reward', fn (Collection $c) => $c->concat($this->rewards($user)))
            ->when(! $type || $type === 'recycling', fn (Collection $c) => $c->concat($this->recycling($user)))
            ->when(! $type || $type === 'waste_bank', fn (Collection $c) => $c->concat($this->wasteBank($user)))
            ->sortByDesc('at')->values();

        return new LengthAwarePaginator($items->forPage($page, $perPage)->values(), $items->count(), $perPage, $page);
    }

    /** Plain words for each pickup step the resident sees. */
    private const PICKUP_TITLES = [
        'pending' => 'Pickup requested',
        'approved' => 'Pickup approved',
        'rejected' => 'Pickup request declined',
        'scheduled' => 'Pickup scheduled',
        'assigned' => 'Collector assigned',
        'en_route' => 'Collector on the way',
        'arrived' => 'Collector arrived',
        'collecting' => 'Collecting your waste',
        'collected' => 'Waste collected',
        'partially_collected' => 'Part of the waste collected',
        'delivered' => 'Delivered to a recycling centre',
        'missed' => 'Pickup missed',
        'cancelled' => 'Pickup cancelled',
    ];

    /** @return Collection<int, array<string, mixed>> */
    private function pickups(User $user): Collection
    {
        return CollectionStatusHistory::query()
            ->join('collection_requests', 'collection_requests.id', '=', 'collection_status_histories.collection_request_id')
            ->where('collection_requests.user_id', $user->id)
            ->whereIn('collection_status_histories.event', ['status', 'rescheduled', 'missed_report'])
            ->orderByDesc('collection_status_histories.created_at')->limit(self::PER_SOURCE)
            ->get(['collection_status_histories.id', 'collection_status_histories.collection_request_id', 'collection_status_histories.collection_id', 'collection_status_histories.event', 'collection_status_histories.new_status', 'collection_status_histories.created_at', 'collection_requests.request_code'])
            // Once a collection run exists, its steps (on the way, collected, ...) tell the story;
            // the booking's own in-progress/completed rows would repeat them.
            ->reject(fn ($h) => $h->event === 'status' && $h->collection_id !== null
                && in_array($this->raw($h->new_status), ['in_progress', 'completed', 'partially_completed'], true))
            ->map(function ($h) {
                $raw = $this->raw($h->new_status);
                $title = match ($h->event) {
                    'rescheduled' => 'Pickup rescheduled',
                    'missed_report' => 'Missed pickup reported',
                    default => self::PICKUP_TITLES[$raw]
                        ?? 'Pickup: '.(CollectionRequestStatus::tryFrom($raw)?->label() ?? CollectionStatus::tryFrom($raw)?->label() ?? ucfirst(str_replace('_', ' ', $raw))),
                };

                return [
                    'id' => 'pickup-'.$h->id,
                    'type' => 'pickup',
                    'title' => $title,
                    'detail' => $h->request_code,
                    'status' => $raw,
                    'path' => '/dashboard/collections/'.$h->collection_request_id,
                    'at' => $h->created_at?->toIso8601String(),
                ];
            })->values();
    }

    /** STEP 18: the resident's recycling submissions, step by step. @return Collection<int, array<string, mixed>> */
    private function recycling(User $user): Collection
    {
        return RecyclingSubmissionHistory::query()
            ->join('recycling_submissions', 'recycling_submissions.id', '=', 'recycling_submission_histories.recycling_submission_id')
            ->where('recycling_submissions.user_id', $user->id)
            // Status changes only (notes such as "pickup moved" keep the same status).
            ->whereRaw("recycling_submission_histories.new_status <> COALESCE(recycling_submission_histories.old_status, '')")
            ->orderByDesc('recycling_submission_histories.created_at')->limit(self::PER_SOURCE)
            ->get(['recycling_submission_histories.id', 'recycling_submission_histories.recycling_submission_id', 'recycling_submission_histories.new_status', 'recycling_submission_histories.created_at', 'recycling_submissions.submission_code'])
            ->map(fn ($h) => [
                'id' => 'recycling-'.$h->id,
                'type' => 'recycling',
                'title' => 'Recycling: '.($h->new_status instanceof SubmissionStatus ? $h->new_status->label() : (SubmissionStatus::tryFrom((string) $h->new_status)?->label() ?? (string) $h->new_status)),
                'detail' => $h->submission_code,
                'status' => $h->new_status instanceof SubmissionStatus ? $h->new_status->value : (string) $h->new_status,
                'path' => '/dashboard/recycling/'.$h->recycling_submission_id,
                'at' => $h->created_at?->toIso8601String(),
            ])->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function reports(User $user): Collection
    {
        return WasteReportStatusHistory::query()
            ->join('waste_reports', 'waste_reports.id', '=', 'waste_report_status_histories.waste_report_id')
            ->where('waste_reports.user_id', $user->id)
            ->orderByDesc('waste_report_status_histories.created_at')->limit(self::PER_SOURCE)
            ->get(['waste_report_status_histories.id', 'waste_report_status_histories.waste_report_id', 'waste_report_status_histories.new_status', 'waste_report_status_histories.change_reason', 'waste_report_status_histories.created_at', 'waste_reports.reference_number', 'waste_reports.title'])
            ->map(function ($h) {
                $raw = $this->raw($h->new_status);
                $status = WasteReportStatus::tryFrom($raw);

                return [
                    'id' => 'report-'.$h->id,
                    'type' => 'report',
                    'title' => $status === WasteReportStatus::Submitted ? 'Waste report sent' : 'Report: '.($status?->label() ?? $raw),
                    'detail' => trim($h->reference_number.' · '.$h->title.($h->change_reason ? ' — '.$h->change_reason : ''), ' ·'),
                    'status' => $raw,
                    'path' => '/dashboard/waste-reports/'.$h->waste_report_id,
                    'at' => $h->created_at?->toIso8601String(),
                ];
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rewards(User $user): Collection
    {
        return Reward::query()->where('user_id', $user->id)
            ->latest('awarded_at')->limit(self::PER_SOURCE)->get()
            ->map(fn (Reward $r) => [
                'id' => 'reward-'.$r->id,
                'type' => 'reward',
                'title' => ($r->transaction_type?->value === 'debit' ? '−' : '+').$r->points.' points',
                'detail' => $r->description ?: $r->reward_type?->label(),
                'status' => $r->status?->value,
                'path' => '/dashboard/rewards',
                'at' => $r->awarded_at?->toIso8601String(),
            ]);
    }

    /** STEP 19: money in and out of the resident's waste bank (BDT, as strings). @return Collection<int, array<string, mixed>> */
    private function wasteBank(User $user): Collection
    {
        $bank = WasteBank::query()->where('user_id', $user->id)->first();
        if (! $bank || ! Schema::hasColumn('waste_bank_transactions', 'reference_type')) {
            return collect();
        }
        $rows = WasteBankTransaction::query()->where('waste_bank_id', $bank->id)->latest('transacted_at')->limit(self::PER_SOURCE)->get();

        return app(WasteBankPresenter::class)->rows($rows)->map(fn (array $r) => [
            'id' => 'waste-bank-'.$r['id'],
            'type' => 'waste_bank',
            'title' => $r['type_label'].': '.($r['amount_in'] ? '+'.$r['amount_in'] : '−'.$r['amount_out']).' BDT',
            'detail' => trim($r['code'].($r['materials'] ? ' · '.$r['materials'] : ''), ' ·'),
            'status' => $r['status'],
            'path' => $r['path'] ?? '/dashboard/waste-bank',
            'at' => $r['date'],
        ]);
    }

    /** Status columns may come back as an enum (model cast) or a plain string. */
    private function raw(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    }
}
