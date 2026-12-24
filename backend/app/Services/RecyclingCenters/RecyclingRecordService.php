<?php

namespace App\Services\RecyclingCenters;

use App\Enums\CollectionStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RecyclingSource;
use App\Enums\TrackingStatus;
use App\Exceptions\ApiException;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\Collection as CollectionRun;
use App\Models\RecyclingCenter;
use App\Models\RecyclingProcessingLog;
use App\Models\RecyclingTransaction;
use App\Models\User;
use App\Support\SafeCsv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Processing records (STEP 17), on recycling_transactions.
 *
 * - Received from an EcoCycle pickup (collection_id, UNIQUE: never twice) or another source
 *   (direct, other; with a supplier note). A pickup continues the existing flow: the run moves to
 *   "delivered" with a tracking event, and to "processed" when its record is completed.
 * - Over today's or the storage capacity: a warning, sent again with confirm = true.
 * - Status: only the next steps of ProcessingStatus; every change is a recycling_processing_logs row.
 * - Weights: recycled + rejected ≤ received, always. Completed needs both, and they add up to the
 *   received weight unless a loss note says why not.
 * - Completed and rejected records are final: only an admin corrects them, with a reason.
 *   Records are never deleted.
 */
class RecyclingRecordService
{
    public function __construct(private readonly CenterCapacityService $capacity) {}

    /** @param array<string, mixed> $data */
    public function receive(RecyclingCenter $center, User $by, array $data): RecyclingTransaction
    {
        $source = RecyclingSource::from($data['source'] ?? (isset($data['collection_id']) ? 'collection' : 'direct'));
        if ($center->verification_status?->value !== 'verified') {
            throw new ApiException('This center is not verified yet.', 409);
        }
        $run = null;
        if ($source === RecyclingSource::Collection) {
            if (empty($data['collection_id'])) {
                throw ValidationException::withMessages(['collection_id' => 'Choose the pickup that was delivered.']);
            }
            $run = CollectionRun::query()->with('collectionRequest')->find($data['collection_id']);
            if (! $run || ! in_array($run->collection_status, [CollectionStatus::Collected, CollectionStatus::PartiallyCollected, CollectionStatus::Delivered], true)) {
                throw ValidationException::withMessages(['collection_id' => 'Only a collected pickup can be received.']);
            }
            if (RecyclingTransaction::query()->where('collection_id', $run->id)->exists()) {
                throw new ApiException('This pickup was already received.', 409);
            }
        }
        $weight = (float) ($data['received_weight'] ?? $run?->actual_weight ?? 0);
        if ($weight <= 0) {
            throw ValidationException::withMessages(['received_weight' => 'Enter the weight received (kg).']);
        }
        $categoryId = $data['waste_category_id'] ?? $run?->collectionRequest?->waste_category_id;
        if (! $categoryId) {
            throw ValidationException::withMessages(['waste_category_id' => 'Choose the material.']);
        }
        if (empty($data['confirm']) && ($warnings = $this->capacity->wouldExceed($center, $weight))) {
            throw new ConfirmationRequiredException(implode(' ', $warnings).' Receive it anyway?', ['warnings' => $warnings]);
        }
        $at = ! empty($data['transaction_date']) ? Carbon::parse($data['transaction_date'], config('ecocycle.recycling_centers.timezone')) : now();
        if ($at->isFuture()) {
            throw ValidationException::withMessages(['transaction_date' => 'The time received cannot be in the future.']);
        }

        try {
            return DB::transaction(function () use ($center, $by, $data, $source, $run, $weight, $categoryId, $at) {
                $tx = new RecyclingTransaction(['supplier_note' => $source === RecyclingSource::Collection ? null : ($data['supplier_note'] ?? null), 'notes' => $data['notes'] ?? null]);
                $tx->forceFill([
                    'recycling_center_id' => $center->id, 'collection_id' => $run?->id, 'source' => $source, 'waste_category_id' => $categoryId,
                    'received_weight' => $weight, 'recycled_weight' => 0, 'rejected_weight' => 0,
                    'processing_status' => ProcessingStatus::Received, 'transaction_date' => $at->copy()->setTimezone(config('app.timezone')), 'received_by' => $by->id,
                ])->save();
                $this->log($tx, null, ProcessingStatus::Received, $by, $source === RecyclingSource::Collection ? 'Received from pickup' : 'Received');

                if ($run) {
                    // The existing collection flow: the run reaches "delivered" once, with its tracking event.
                    $run = CollectionRun::query()->lockForUpdate()->find($run->id);
                    if ($run->collection_status !== CollectionStatus::Delivered) {
                        $run->forceFill(['collection_status' => CollectionStatus::Delivered, 'delivered_at' => now()])->save();
                    }
                    if (! $run->trackingEvents()->where('status', TrackingStatus::Delivered->value)->exists()) {
                        $run->trackingEvents()->create(['status' => TrackingStatus::Delivered, 'location_description' => $center->name, 'latitude' => $center->latitude, 'longitude' => $center->longitude, 'recorded_at' => now()]);
                    }
                }

                return $tx;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiException('This pickup was already received.', 409);
        }
    }

    /**
     * The next status step, with weights when completing or rejecting.
     *
     * @param  array{status: string, recycled_weight?: ?float, rejected_weight?: ?float, note?: ?string, loss_note?: ?string}  $data
     */
    public function move(RecyclingTransaction $tx, User $by, array $data): RecyclingTransaction
    {
        return DB::transaction(function () use ($tx, $by, $data) {
            $tx = RecyclingTransaction::query()->lockForUpdate()->findOrFail($tx->id);
            $next = ProcessingStatus::from($data['status']);
            $old = $tx->processing_status;
            if (! $old->canMoveTo($next)) {
                $allowed = implode(', ', array_map(fn ($s) => $s->value, $old->nextSteps())) ?: 'none (final)';
                throw ValidationException::withMessages(['status' => "From {$old->value} the next step can be: {$allowed}."]);
            }
            $received = (float) $tx->received_weight;
            [$recycled, $rejected] = [(float) ($data['recycled_weight'] ?? $tx->recycled_weight), (float) ($data['rejected_weight'] ?? $tx->rejected_weight)];
            if ($next === ProcessingStatus::Rejected) {
                // The whole delivery was turned away, unless the weights say otherwise.
                [$recycled, $rejected] = isset($data['rejected_weight']) ? [$recycled, $rejected] : [0.0, $received];
            }
            $this->checkWeights($next, $received, $recycled, $rejected, $data['loss_note'] ?? $tx->loss_note, isset($data['recycled_weight']) || $next !== ProcessingStatus::Completed);

            $tx->forceFill([
                'processing_status' => $next, 'recycled_weight' => $recycled, 'rejected_weight' => $rejected,
                'loss_note' => $data['loss_note'] ?? $tx->loss_note,
                'completed_at' => $next->isFinal() ? now() : null,
            ])->save();
            $this->log($tx, $old, $next, $by, $data['note'] ?? null);
            if ($next->isFinal()) {
                $this->trackProcessed($tx);
            }

            return $tx;
        });
    }

    /** Admin only: change a final record's weights (or status), with a reason. @param array<string, mixed> $data */
    public function correct(RecyclingTransaction $tx, User $admin, array $data): RecyclingTransaction
    {
        return DB::transaction(function () use ($tx, $admin, $data) {
            $tx = RecyclingTransaction::query()->lockForUpdate()->findOrFail($tx->id);
            if (! $tx->processing_status->isFinal()) {
                throw new ApiException('Only completed or rejected records are corrected. Move this one to its next step instead.', 409);
            }
            $status = isset($data['status']) ? ProcessingStatus::from($data['status']) : $tx->processing_status;
            if (! $status->isFinal()) {
                throw ValidationException::withMessages(['status' => 'A correction keeps the record completed or rejected.']);
            }
            $received = (float) ($data['received_weight'] ?? $tx->received_weight);
            $recycled = (float) ($data['recycled_weight'] ?? $tx->recycled_weight);
            $rejected = (float) ($data['rejected_weight'] ?? $tx->rejected_weight);
            $loss = $data['loss_note'] ?? $tx->loss_note;
            $this->checkWeights($status, $received, $recycled, $rejected, $loss, true);
            $old = $tx->processing_status;
            $tx->forceFill([
                'processing_status' => $status, 'received_weight' => $received, 'recycled_weight' => $recycled, 'rejected_weight' => $rejected,
                'loss_note' => $loss, 'corrected_at' => now(), 'corrected_by' => $admin->id, 'correction_reason' => $data['reason'],
            ])->save();
            $this->log($tx, $old, $status, $admin, 'Correction: '.$data['reason']);

            return $tx;
        });
    }

    /** @param array<string, mixed> $f @return Builder<RecyclingTransaction> */
    public function query(array $f, ?array $centerIds = null): Builder
    {
        return RecyclingTransaction::query()
            ->when($centerIds !== null, fn ($q) => $q->whereIn('recycling_center_id', $centerIds ?: [0]))
            ->when(! empty($f['recycling_center_id']), fn ($q) => $q->where('recycling_center_id', $f['recycling_center_id']))
            ->when(! empty($f['status']), fn ($q) => $q->where('processing_status', $f['status']))
            ->when(! empty($f['waste_category_id']), fn ($q) => $q->where('waste_category_id', $f['waste_category_id']))
            ->when(! empty($f['from']), fn ($q) => $q->where('transaction_date', '>=', Carbon::parse($f['from'], config('ecocycle.recycling_centers.timezone'))->startOfDay()->setTimezone(config('app.timezone'))))
            ->when(! empty($f['to']), fn ($q) => $q->where('transaction_date', '<=', Carbon::parse($f['to'], config('ecocycle.recycling_centers.timezone'))->endOfDay()->setTimezone(config('app.timezone'))));
    }

    /**
     * Received, recycled, rejected, waiting, recovery rate, by material and by month.
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function statistics(array $f, ?array $centerIds = null): array
    {
        $rows = $this->query($f, $centerIds)->with('category')->get(['id', 'recycling_center_id', 'waste_category_id', 'received_weight', 'recycled_weight', 'rejected_weight', 'processing_status', 'transaction_date']);
        $sum = function ($set) {
            $received = round((float) $set->sum('received_weight'), 2);
            $recycled = round((float) $set->sum('recycled_weight'), 2);
            $done = $set->filter(fn ($t) => $t->processing_status->isFinal());
            $doneReceived = (float) $done->sum('received_weight');

            return [
                'records' => $set->count(),
                'received_kg' => $received,
                'recycled_kg' => $recycled,
                'rejected_kg' => round((float) $set->sum('rejected_weight'), 2),
                'waiting_kg' => round((float) $set->filter(fn ($t) => ! $t->processing_status->isFinal())->sum('received_weight'), 2),
                'recovery_rate' => $doneReceived > 0 ? round((float) $done->sum('recycled_weight') / $doneReceived * 100, 1) : null,
            ];
        };
        $tz = config('ecocycle.recycling_centers.timezone');

        return [
            'totals' => $sum($rows),
            'by_material' => $rows->groupBy('waste_category_id')->map(fn ($set) => ['material' => $set->first()->category?->name ?? 'Unknown'] + $sum($set))->sortByDesc('received_kg')->values()->all(),
            'by_month' => $rows->groupBy(fn ($t) => $t->transaction_date->copy()->setTimezone($tz)->format('Y-m'))->sortKeys()->map(fn ($set, $month) => ['month' => $month] + $sum($set))->values()->all(),
        ];
    }

    /** CSV of the records, safe against formula injection. */
    public function csv(array $f, ?array $centerIds = null): string
    {
        $tz = config('ecocycle.recycling_centers.timezone');
        $rows = $this->query($f, $centerIds)->with(['category', 'recyclingCenter'])->orderBy('transaction_date')->get()
            ->map(fn (RecyclingTransaction $t) => [
                $t->id, $t->recyclingCenter?->center_code, $t->recyclingCenter?->name, $t->transaction_date->copy()->setTimezone($tz)->format('Y-m-d H:i'),
                $t->source?->label(), $t->category?->name, $t->received_weight, $t->recycled_weight, $t->rejected_weight,
                $t->processing_status->value, $t->recoveryRate(), $t->loss_note, $t->correction_reason,
            ]);

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Record', 'Center code', 'Center', 'Received at', 'Source', 'Material', 'Received kg', 'Recycled kg', 'Rejected kg', 'Status', 'Recovery %', 'Loss note', 'Correction']);
        foreach ($rows as $row) {
            fputcsv($out, SafeCsv::row($row));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    // ---------------------------------------------------------------- helpers

    private function checkWeights(ProcessingStatus $status, float $received, float $recycled, float $rejected, ?string $loss, bool $given): void
    {
        if ($recycled < 0 || $rejected < 0) {
            throw ValidationException::withMessages(['recycled_weight' => 'Weights cannot be negative.']);
        }
        if (round($recycled + $rejected, 2) > round($received, 2)) {
            throw ValidationException::withMessages(['recycled_weight' => 'Recycled + rejected ('.round($recycled + $rejected, 2).' kg) cannot be more than received ('.round($received, 2).' kg).']);
        }
        if ($status === ProcessingStatus::Completed) {
            if (! $given) {
                throw ValidationException::withMessages(['recycled_weight' => 'Enter the recycled and rejected weight to complete this record.']);
            }
            if (round($recycled + $rejected, 2) < round($received, 2) && blank($loss)) {
                throw ValidationException::withMessages(['loss_note' => 'Recycled + rejected is less than received ('.round($received - $recycled - $rejected, 2).' kg missing). Add a loss note.']);
            }
        }
    }

    private function log(RecyclingTransaction $tx, ?ProcessingStatus $old, ProcessingStatus $new, ?User $by, ?string $note): void
    {
        $log = new RecyclingProcessingLog(['note' => $note ? mb_substr($note, 0, 500) : null]);
        $log->forceFill([
            'recycling_transaction_id' => $tx->id, 'old_status' => $old, 'new_status' => $new,
            'recycled_weight' => $tx->recycled_weight, 'rejected_weight' => $tx->rejected_weight, 'changed_by' => $by?->id, 'created_at' => now(),
        ])->save();
    }

    /** The pickup's tracking reaches "processed" once (existing waste tracking flow). */
    private function trackProcessed(RecyclingTransaction $tx): void
    {
        if (! $tx->collection_id) {
            return;
        }
        $run = CollectionRun::query()->find($tx->collection_id);
        if ($run && ! $run->trackingEvents()->where('status', TrackingStatus::Processed->value)->exists()) {
            $center = RecyclingCenter::withTrashed()->find($tx->recycling_center_id);
            $run->trackingEvents()->create(['status' => TrackingStatus::Processed, 'location_description' => $center?->name, 'recorded_at' => now()]);
        }
    }
}
