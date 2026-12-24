<?php

namespace App\Services\Recycling;

use App\Enums\ProcessingStatus;
use App\Enums\SubmissionStatus;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Support\SafeCsv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Recycling history and statistics (STEP 18) for residents (their own), centers (their own
 * centers) and admins (all, filtered). Recycled kg comes only from completed processing
 * records; the rest of what was accepted is "in process". CSV cells go through SafeCsv.
 */
class SubmissionStatsService
{
    /** @param array<string, mixed> $f  from, to, waste_category_id, recycling_center_id, status, user_id */
    public function query(array $f, ?array $centerIds = null, ?int $userId = null): Builder
    {
        $tz = config('ecocycle.recycling.timezone');

        return RecyclingSubmission::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($centerIds !== null, fn ($q) => $q->whereIn('recycling_center_id', $centerIds ?: [0]))
            ->when(! empty($f['recycling_center_id']), fn ($q) => $q->where('recycling_center_id', $f['recycling_center_id']))
            ->when(! empty($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->when(! empty($f['method']), fn ($q) => $q->where('method', $f['method']))
            ->when(! empty($f['from']), fn ($q) => $q->whereDate('planned_date', '>=', Carbon::parse($f['from'], $tz)->toDateString()))
            ->when(! empty($f['to']), fn ($q) => $q->whereDate('planned_date', '<=', Carbon::parse($f['to'], $tz)->toDateString()))
            ->when(! empty($f['waste_category_id']), fn ($q) => $q->whereHas('items', fn ($i) => $i->where('waste_category_id', $f['waste_category_id'])))
            ->when(trim((string) ($f['search'] ?? '')) !== '', fn ($q) => $q->where('submission_code', 'like', '%'.addcslashes(strtoupper(trim($f['search'])), '%_\\').'%'));
    }

    /** @return array<string, mixed> */
    public function summary(Builder $submissions): array
    {
        $ids = (clone $submissions)->pluck('id');
        $items = RecyclingSubmissionItem::query()->whereIn('recycling_submission_id', $ids)
            ->whereHas('submission', fn ($q) => $q->where('status', SubmissionStatus::Completed->value))
            ->with(['category:id,name,slug', 'recyclingTransaction:id,recycling_submission_item_id,processing_status,recycled_weight,rejected_weight'])->get();
        $kg = fn ($v) => round((float) $v, 2);
        $recycled = $items->sum(fn ($i) => $i->recyclingTransaction?->processing_status === ProcessingStatus::Completed ? (float) $i->recyclingTransaction->recycled_weight : 0);
        $accepted = $items->sum(fn ($i) => (float) $i->accepted_weight_kg);
        $received = $items->sum(fn ($i) => (float) $i->received_weight_kg);
        $rejected = $items->sum(fn ($i) => (float) $i->rejected_weight_kg);
        $inProcess = $items->sum(fn ($i) => $i->recyclingTransaction && ! $i->recyclingTransaction->processing_status->isFinal() ? (float) $i->accepted_weight_kg : 0);

        return [
            'submissions' => (clone $submissions)->count(),
            'by_status' => (clone $submissions)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n),
            'received_kg' => $kg($received),
            'accepted_kg' => $kg($accepted),
            'rejected_kg' => $kg($rejected),
            'recycled_kg' => $kg($recycled),
            'in_process_kg' => $kg($inProcess),
            'rejected_rate_percent' => $received > 0 ? round($rejected / $received * 100, 1) : null,
            'by_material' => $items->groupBy('waste_category_id')->map(fn ($g) => [
                'material' => $g->first()->category?->name ?? 'Unknown',
                'received_kg' => $kg($g->sum(fn ($i) => (float) $i->received_weight_kg)),
                'accepted_kg' => $kg($g->sum(fn ($i) => (float) $i->accepted_weight_kg)),
                'rejected_kg' => $kg($g->sum(fn ($i) => (float) $i->rejected_weight_kg)),
                'grades' => $g->filter(fn ($i) => $i->grade)->countBy(fn ($i) => $i->grade->value),
            ])->sortByDesc('accepted_kg')->values(),
            'grades' => $items->filter(fn ($i) => $i->grade)->countBy(fn ($i) => $i->grade->value),
            'reasons' => $items->filter(fn ($i) => $i->grade_reason)->countBy(fn ($i) => $i->grade_reason->label()),
        ];
    }

    /** The center's day: expected deliveries, received but not completed, completed today. @return array<string, int> */
    public function today(array $centerIds): array
    {
        $today = now(config('ecocycle.recycling.timezone'))->toDateString();
        $base = fn () => RecyclingSubmission::query()->whereIn('recycling_center_id', $centerIds ?: [0]);

        return [
            'expected_today' => $base()->whereIn('status', [SubmissionStatus::Submitted->value, SubmissionStatus::Accepted->value])->whereDate('planned_date', $today)->count(),
            'waiting_decision' => $base()->where('status', SubmissionStatus::Submitted->value)->count(),
            'at_counter' => $base()->where('status', SubmissionStatus::Received->value)->count(),
            'completed_today' => $base()->where('status', SubmissionStatus::Completed->value)->whereDate('completed_at', $today)->count(),
        ];
    }

    /** One row per material, no other person's data. */
    public function csv(Builder $submissions, bool $withResident = false): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_merge(['Submission', 'Planned date', 'Method', 'Status', 'Center'], $withResident ? ['Resident'] : [],
            ['Material', 'Estimated', 'Unit', 'Received kg', 'Accepted kg', 'Rejected kg', 'Grade', 'Reason', 'Recycled kg', 'Processing']));
        (clone $submissions)->with(['center:id,name', 'user:id,name', 'items.category:id,name', 'items.item:id,name', 'items.recyclingTransaction'])
            ->orderBy('planned_date')->orderBy('id')
            ->chunk(200, function ($rows) use ($out, $withResident) {
                foreach ($rows as $s) {
                    foreach ($s->items as $i) {
                        $tx = $i->recyclingTransaction;
                        fputcsv($out, SafeCsv::row(array_merge(
                            [$s->submission_code, $s->planned_date->toDateString(), $s->method->value, $s->status->label(), $s->center?->name],
                            $withResident ? [$s->user?->name] : [],
                            [$i->item?->name ? "{$i->category?->name} · {$i->item->name}" : $i->category?->name, $i->estimated_quantity, $i->estimated_unit?->value,
                                $i->received_weight_kg, $i->accepted_weight_kg, $i->rejected_weight_kg, $i->grade?->short(),
                                $i->grade_reason?->label().($i->grade_reason_text ? ": {$i->grade_reason_text}" : ''),
                                $tx?->processing_status === ProcessingStatus::Completed ? $tx->recycled_weight : '',
                                $tx ? ($tx->processing_status === ProcessingStatus::Completed ? 'Recycled' : ($tx->processing_status === ProcessingStatus::Rejected ? 'Rejected' : 'In process')) : ''],
                        )));
                    }
                }
            });
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
