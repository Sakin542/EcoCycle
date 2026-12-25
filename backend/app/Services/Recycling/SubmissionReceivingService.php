<?php

namespace App\Services\Recycling;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\GradeReason;
use App\Enums\MaterialGrade;
use App\Enums\SubmissionStatus;
use App\Enums\WasteTransactionType;
use App\Enums\WasteUnit;
use App\Events\RecyclingSubmissionCompleted;
use App\Exceptions\ApiException;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\RecyclingCenter;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\User;
use App\Models\WasteTransaction;
use App\Services\CollectionSchedulingService;
use App\Services\RecyclingCenters\CenterCapacityService;
use App\Services\RecyclingCenters\CenterMaterialService;
use App\Services\RecyclingCenters\CenterNotifier;
use App\Services\RecyclingCenters\RecyclingRecordService;
use App\Services\WasteBank\DepositService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The center side of a submission (STEP 18): accept or reject, receive, weigh and grade each
 * material, then complete. Completing runs in ONE transaction on a locked submission: one
 * processing record (Step 17 rules and logs) and one ledger row per material, never twice
 * (a second click, a retry or a second worker finds it completed; UNIQUE item keys back it up).
 * Weights are compared in hundredths of a kg, so decimals never drift.
 */
class SubmissionReceivingService
{
    public function __construct(
        private readonly RecyclingSubmissionService $submissions,
        private readonly SubmissionRules $rules,
        private readonly RecyclingRecordService $records,
        private readonly CenterMaterialService $materials,
        private readonly CenterCapacityService $capacity,
        private readonly CenterNotifier $centerNotifier,
        private readonly SubmissionNotifier $notify,
        private readonly CollectionSchedulingService $scheduling,
        private readonly GradeSuggestionService $suggestions,
    ) {}

    public function findByCode(array $centerIds, string $code): RecyclingSubmission
    {
        $s = RecyclingSubmission::query()->whereIn('recycling_center_id', $centerIds ?: [0])
            ->where('submission_code', strtoupper(trim($code)))->first();
        if (! $s) {
            throw new ApiException('No submission with this code for your center.', 404);
        }

        return $s;
    }

    public function accept(RecyclingSubmission $submission, User $by): RecyclingSubmission
    {
        $s = DB::transaction(function () use ($submission, $by) {
            $s = $this->locked($submission);
            if ($s->status === SubmissionStatus::Accepted) {
                return $s;
            }
            $this->expect($s, [SubmissionStatus::Submitted], 'accepted');
            $s->forceFill(['accepted_at' => now(), 'decided_by' => $by->id]);
            $this->submissions->move($s, SubmissionStatus::Accepted, $by, 'Accepted by the center.');

            return $s;
        });
        $this->notify->accepted($s);

        return $s->refresh();
    }

    public function reject(RecyclingSubmission $submission, User $by, string $reason): RecyclingSubmission
    {
        $s = DB::transaction(function () use ($submission, $by, $reason) {
            $s = $this->locked($submission);
            if ($s->status === SubmissionStatus::Rejected) {
                return $s;
            }
            $this->expect($s, [SubmissionStatus::Submitted, SubmissionStatus::Accepted], 'rejected');
            $s->forceFill(['decided_by' => $by->id, 'reason' => mb_substr($reason, 0, 250)]);
            $this->submissions->move($s, SubmissionStatus::Rejected, $by, $reason);
            $this->cancelPickup($s, $by, "The recycling center did not accept submission {$s->submission_code}: {$reason}");

            return $s;
        });
        $this->notify->rejected($s);

        return $s->refresh();
    }

    /** The waste is at the counter. A pickup must have been collected first. */
    public function receive(RecyclingSubmission $submission, User $by): RecyclingSubmission
    {
        $s = DB::transaction(function () use ($submission, $by) {
            $s = $this->locked($submission);
            if ($s->status === SubmissionStatus::Received) {
                return $s;
            }
            $this->expect($s, [SubmissionStatus::Submitted, SubmissionStatus::Accepted], 'received');
            if ($s->isPickup() && ! $this->collectedRun($s)) {
                throw new ApiException('The pickup has not been collected yet. Receive it when the collector brings it.', 409);
            }
            if ($s->status === SubmissionStatus::Submitted) {
                $s->forceFill(['accepted_at' => now(), 'decided_by' => $by->id]);
                $this->submissions->move($s, SubmissionStatus::Accepted, $by, 'Accepted at the counter.');
            }
            $s->forceFill(['received_at' => now(), 'received_by' => $by->id]);
            $this->submissions->move($s, SubmissionStatus::Received, $by, 'Received at the center.');

            return $s;
        });
        $this->notify->received($s);

        return $s->refresh();
    }

    /**
     * Saves weights, grades and changed or added materials while received (the tablet saves as
     * staff go). The resident's original entry stays on each row.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function saveItems(RecyclingSubmission $submission, User $by, array $rows, bool $confirm = false): RecyclingSubmission
    {
        return DB::transaction(function () use ($submission, $by, $rows, $confirm) {
            $s = $this->locked($submission);
            $this->expect($s, [SubmissionStatus::Received], 'weighed');
            $this->applyRows($s, $by, $rows, $confirm, false);

            return $s->refresh();
        });
    }

    /**
     * Everything at once: final weights and grades, one record and one ledger row per material,
     * the pickup's tracking, history. Idempotent: completing again changes nothing.
     *
     * @param  list<array<string, mixed>>|null  $rows
     */
    public function complete(RecyclingSubmission $submission, User $by, ?array $rows = null, bool $confirm = false): RecyclingSubmission
    {
        $done = false;
        $s = DB::transaction(function () use ($submission, $by, $rows, $confirm, &$done) {
            $s = $this->locked($submission);
            if ($s->status === SubmissionStatus::Completed) {
                return $s; // double click, retry or a second worker: already done
            }
            $this->expect($s, [SubmissionStatus::Received], 'completed');
            $center = RecyclingCenter::withTrashed()->findOrFail($s->recycling_center_id);
            if ($rows !== null) {
                $this->applyRows($s, $by, $rows, $confirm, true);
            }
            $items = $s->items()->lockForUpdate()->get();
            foreach ($items as $i => $item) {
                $this->assertFinal($item, $i);
            }
            if ($items->every(fn ($item) => $this->cents($item->received_weight_kg) === 0)) {
                throw ValidationException::withMessages(['items' => 'Nothing was received. Enter the weights, or reject the submission instead.']);
            }
            $run = $s->isPickup() ? $this->collectedRun($s) : null;
            $source = $s->isPickup() ? 'collection' : 'direct';
            foreach ($items as $item) {
                if ($this->cents($item->received_weight_kg) === 0) {
                    continue; // did not arrive: no record, no ledger row
                }
                $item->setRelation('submission', $s);
                $this->records->recordSubmittedItem($center, $item, $by, $source);
                if ($this->cents($item->accepted_weight_kg) > 0) {
                    $wt = new WasteTransaction([
                        'user_id' => $s->user_id, 'waste_category_id' => $item->waste_category_id, 'waste_item_id' => $item->waste_item_id,
                        'collection_id' => $run?->id, 'quantity' => $item->accepted_weight_kg, 'unit' => WasteUnit::Kilogram,
                        'transaction_type' => $s->isPickup() ? WasteTransactionType::Collection : WasteTransactionType::DropOff,
                        'transaction_date' => now(), 'notes' => "Recycling submission {$s->submission_code}",
                    ]);
                    $wt->forceFill(['recycling_submission_item_id' => $item->id])->save();
                }
            }
            if ($run) {
                $this->records->markDelivered($run, $center);
            }
            $s->forceFill(['completed_at' => now()]);
            $this->submissions->move($s, SubmissionStatus::Completed, $by, 'Weighed, graded and recorded.');
            $done = true;

            return $s;
        }, 3);

        if ($done) {
            $accepted = number_format($s->items()->get()->sum(fn ($i) => (float) $i->accepted_weight_kg), 2);
            RecyclingSubmissionCompleted::dispatch($s->id);
            $this->notify->completed($s, $accepted);
            $center = RecyclingCenter::withTrashed()->find($s->recycling_center_id);
            if ($center && $this->capacity->usage($center)['suggest_full']) {
                $this->centerNotifier->storageFull($center);
            }
        }

        return $s->refresh();
    }

    /**
     * Admin only, after completion: change one material's weights or grade with a reason. The old
     * values stay in the history; the processing record and the ledger row follow.
     *
     * @param  array<string, mixed>  $data
     */
    public function correct(RecyclingSubmissionItem $item, User $admin, array $data): RecyclingSubmissionItem
    {
        return DB::transaction(function () use ($item, $admin, $data) {
            $item = RecyclingSubmissionItem::query()->lockForUpdate()->findOrFail($item->id);
            $s = RecyclingSubmission::query()->lockForUpdate()->findOrFail($item->recycling_submission_id);
            if ($s->status !== SubmissionStatus::Completed) {
                throw new ApiException('Only completed submissions are corrected. Change the weights at the counter instead.', 409);
            }
            $before = $this->summary($item);
            $oldRejected = (float) $item->rejected_weight_kg;
            $row = [
                'received_weight_kg' => $data['received_weight_kg'] ?? $item->received_weight_kg,
                'accepted_weight_kg' => $data['accepted_weight_kg'] ?? $item->accepted_weight_kg,
                'rejected_weight_kg' => $data['rejected_weight_kg'] ?? $item->rejected_weight_kg,
                'grade' => $data['grade'] ?? $item->grade?->value,
                'grade_reason' => array_key_exists('grade_reason', $data) ? $data['grade_reason'] : $item->grade_reason?->value,
                'grade_reason_text' => array_key_exists('grade_reason_text', $data) ? $data['grade_reason_text'] : $item->grade_reason_text,
            ];
            $this->fillWeights($item, $row, 0, true);
            $this->fillGrade($item, $row, 0, $admin, true);
            $item->save();

            if ($tx = $item->recyclingTransaction()->first()) {
                $this->records->correctSubmittedItem($tx, $admin, (float) $item->received_weight_kg, (float) $item->rejected_weight_kg - $oldRejected, $item->grade?->value, $data['reason']);
            } elseif ($this->cents($item->received_weight_kg) > 0) {
                $this->records->recordSubmittedItem(RecyclingCenter::withTrashed()->findOrFail($s->recycling_center_id), $item->setRelation('submission', $s), $admin, $s->isPickup() ? 'collection' : 'direct');
            }
            $wt = $item->wasteTransaction()->first();
            if ($wt) {
                $wt->forceFill(['quantity' => $item->accepted_weight_kg])->save();
            } elseif ($this->cents($item->accepted_weight_kg) > 0) {
                $new = new WasteTransaction([
                    'user_id' => $s->user_id, 'waste_category_id' => $item->waste_category_id, 'waste_item_id' => $item->waste_item_id,
                    'collection_id' => $s->isPickup() ? $this->collectedRun($s)?->id : null, 'quantity' => $item->accepted_weight_kg, 'unit' => WasteUnit::Kilogram,
                    'transaction_type' => $s->isPickup() ? WasteTransactionType::Collection : WasteTransactionType::DropOff, 'transaction_date' => now(),
                    'notes' => "Recycling submission {$s->submission_code} (corrected)",
                ]);
                $new->forceFill(['recycling_submission_item_id' => $item->id])->save();
            }
            $this->submissions->history($s, $s->status, $s->status, $admin, "Correction of {$this->materialName($item)}: {$before} → {$this->summary($item)}. Reason: {$data['reason']}");
            // STEP 19: the deposit follows with ONE adjustment entry (or waits for an admin).
            app(DepositService::class)->corrected($item->refresh(), $admin, $data['reason']);

            return $item->refresh();
        });
    }

    // ---------------------------------------------------------------- helpers

    /** @param list<array<string, mixed>> $rows */
    private function applyRows(RecyclingSubmission $s, User $by, array $rows, bool $confirm, bool $final): void
    {
        $center = RecyclingCenter::withTrashed()->with('materials')->findOrFail($s->recycling_center_id);
        $existing = $s->items()->get()->keyBy('id');
        $resolved = $this->rules->checkMaterials(array_map(fn ($r) => ['waste_category_id' => $r['waste_category_id'], 'waste_item_id' => $r['waste_item_id'] ?? null], $rows));
        $warnings = [];
        $position = $existing->max('position') ?? 0;
        foreach (array_values($rows) as $i => $row) {
            $item = ! empty($row['id']) ? $existing->get($row['id']) : null;
            if (! empty($row['id']) && ! $item) {
                throw ValidationException::withMessages(["items.{$i}.id" => 'This material is not part of the submission.']);
            }
            ['category' => $cat, 'item' => $wasteItem] = $resolved[$i];
            if (! $item) {
                $item = new RecyclingSubmissionItem;
                $item->forceFill(['recycling_submission_id' => $s->id, 'position' => ++$position, 'added_by_center' => true]);
            } elseif ((int) $item->waste_category_id !== (int) $cat->id || (int) $item->waste_item_id !== (int) ($wasteItem?->id ?? 0)) {
                // Staff changed the material: keep what the resident entered.
                $item->forceFill([
                    'original_waste_category_id' => $item->original_waste_category_id ?? $item->waste_category_id,
                    'original_waste_item_id' => $item->original_waste_category_id ? $item->original_waste_item_id : $item->waste_item_id,
                ]);
            }
            $item->forceFill(['waste_category_id' => $cat->id, 'waste_item_id' => $wasteItem?->id]);
            $item->unsetRelation('category')->unsetRelation('item');
            if (array_key_exists('note', $row)) {
                $item->fill(['note' => $row['note']]);
            }
            $this->fillWeights($item, $row, $i, $final);
            $this->fillGrade($item, $row, $i, $by, $final);
            if ($item->grade && $item->grade !== MaterialGrade::Rejected && ! $this->materials->ruleFor($center, (int) $cat->id, $wasteItem?->id)) {
                throw ValidationException::withMessages(["items.{$i}.grade" => $this->rules->label($cat, $wasteItem)." is not a material {$center->name} accepts. Reject it (wrong material) or choose the right material."]);
            }
            $this->recordSuggestion($item, $row);
            if (! $confirm && ($w = $this->bigDifference($item))) {
                $warnings[] = $w;
            }
            $item->save();
        }
        if ($warnings) {
            throw new ConfirmationRequiredException(implode(' ', $warnings).' Check the weights and confirm.', ['warnings' => $warnings]);
        }
    }

    /** @param array<string, mixed> $row */
    private function fillWeights(RecyclingSubmissionItem $item, array $row, int $i, bool $final): void
    {
        foreach (['received_weight_kg', 'accepted_weight_kg', 'rejected_weight_kg'] as $k) {
            if (array_key_exists($k, $row)) {
                $item->forceFill([$k => $row[$k] === null || $row[$k] === '' ? null : round((float) $row[$k], 2)]);
            }
        }
        $r = $item->received_weight_kg;
        $a = $item->accepted_weight_kg;
        $x = $item->rejected_weight_kg;
        if ($r === null && $a === null && $x === null) {
            if ($final) {
                throw ValidationException::withMessages(["items.{$i}.received_weight_kg" => "Weigh {$this->materialName($item)} (enter 0 if it did not arrive)."]);
            }

            return;
        }
        if ($r === null || $a === null || $x === null) {
            throw ValidationException::withMessages(["items.{$i}.received_weight_kg" => "{$this->materialName($item)}: enter received, accepted and rejected kg."]);
        }
        foreach (['received_weight_kg' => $r, 'accepted_weight_kg' => $a, 'rejected_weight_kg' => $x] as $k => $v) {
            if ($this->cents($v) < 0) {
                throw ValidationException::withMessages(["items.{$i}.{$k}" => 'Weights cannot be negative.']);
            }
        }
        if ($this->cents($a) + $this->cents($x) !== $this->cents($r)) {
            throw ValidationException::withMessages(["items.{$i}.accepted_weight_kg" => "{$this->materialName($item)}: accepted + rejected (".number_format(($this->cents($a) + $this->cents($x)) / 100, 2).' kg) must equal received ('.number_format($this->cents($r) / 100, 2).' kg).']);
        }
    }

    /** @param array<string, mixed> $row */
    private function fillGrade(RecyclingSubmissionItem $item, array $row, int $i, User $by, bool $final): void
    {
        if (array_key_exists('grade', $row)) {
            $grade = $row['grade'] ? MaterialGrade::from($row['grade']) : null;
            $reason = ! empty($row['grade_reason']) ? GradeReason::from($row['grade_reason']) : null;
            $text = isset($row['grade_reason_text']) ? trim(strip_tags((string) $row['grade_reason_text'])) : null;
            if ($item->grade !== $grade || $item->grade_reason !== $reason || $item->grade_reason_text !== ($text ?: null)) {
                $item->forceFill(['grade' => $grade, 'grade_reason' => $grade?->needsReason() ? $reason : null,
                    'grade_reason_text' => $grade?->needsReason() && $reason === GradeReason::Other ? ($text ?: null) : null,
                    'graded_by' => $grade ? $by->id : null, 'graded_at' => $grade ? now() : null]);
            }
        }
        $received = $this->cents($item->received_weight_kg);
        if ($received === 0 || $item->received_weight_kg === null) {
            if ($received === 0 && $item->received_weight_kg !== null) {
                $item->forceFill(['grade' => null, 'grade_reason' => null, 'grade_reason_text' => null]);
            }

            return;
        }
        $name = $this->materialName($item);
        if (! $item->grade) {
            if ($final) {
                throw ValidationException::withMessages(["items.{$i}.grade" => "Choose a grade for {$name}."]);
            }

            return;
        }
        if ($item->grade->needsReason() && ! $item->grade_reason) {
            throw ValidationException::withMessages(["items.{$i}.grade_reason" => "{$name}: {$item->grade->short()} needs a reason."]);
        }
        if ($item->grade_reason === GradeReason::Other && blank($item->grade_reason_text)) {
            throw ValidationException::withMessages(["items.{$i}.grade_reason_text" => "{$name}: describe the reason."]);
        }
        if ($item->grade === MaterialGrade::Rejected && $this->cents($item->accepted_weight_kg) > 0) {
            throw ValidationException::withMessages(["items.{$i}.accepted_weight_kg" => "{$name} is rejected: accepted must be 0 kg."]);
        }
        if ($item->grade !== MaterialGrade::Rejected && $this->cents($item->accepted_weight_kg) === 0) {
            throw ValidationException::withMessages(["items.{$i}.grade" => "{$name}: nothing was accepted, so choose Rejected."]);
        }
    }

    /**
     * Part B: what the AI suggested when staff chose this grade, kept for the accuracy page and
     * the training export. The suggestion is never the grade itself.
     *
     * @param  array<string, mixed>  $row
     */
    private function recordSuggestion(RecyclingSubmissionItem $item, array $row): void
    {
        if (! array_key_exists('grade', $row) || ! $item->isDirty('grade') || ! $item->grade) {
            return;
        }
        $shown = (bool) ($row['suggestion_shown'] ?? false);
        $before = $shown && (bool) ($row['suggestion_before_choice'] ?? false);
        $suggestion = $item->exists ? $this->suggestions->forItem($item) : null;
        $item->forceFill([
            'ai_suggestion_shown' => $shown && $suggestion !== null,
            'ai_shown_before_choice' => $before && $suggestion !== null,
            'ai_suggested_grade' => $suggestion['grade'] ?? null,
            'ai_confidence' => $suggestion['confidence'] ?? null,
            'ai_model' => $suggestion['model'] ?? null,
            'ai_agreed' => $suggestion ? $suggestion['grade'] === $item->grade->value : null,
        ]);
    }

    private function bigDifference(RecyclingSubmissionItem $item): ?string
    {
        $limit = (float) config('ecocycle.recycling.weight_difference_confirm_percent');
        if ($item->estimated_unit !== WasteUnit::Kilogram || ! $item->estimated_quantity || $item->received_weight_kg === null || ! $item->isDirty('received_weight_kg')) {
            return null; // items and litres become kg only by weighing: nothing to compare
        }
        $est = (float) $item->estimated_quantity;
        $got = (float) $item->received_weight_kg;
        $diff = abs($got - $est) / $est * 100;

        return $diff > $limit ? "{$this->materialName($item)}: {$got} kg weighed, the resident estimated {$est} kg." : null;
    }

    private function assertFinal(RecyclingSubmissionItem $item, int $i): void
    {
        $this->fillWeights($item, [], $i, true);
        if ($this->cents($item->received_weight_kg) > 0) {
            $this->fillGrade($item, [], $i, new User, true);
        }
    }

    private function collectedRun(RecyclingSubmission $s): ?CollectionRun
    {
        if (! $s->collection_request_id) {
            return null;
        }

        return CollectionRun::query()->where('collection_request_id', $s->collection_request_id)
            ->whereIn('collection_status', [CollectionStatus::Collected->value, CollectionStatus::PartiallyCollected->value, CollectionStatus::Delivered->value])
            ->latest('id')->first();
    }

    private function cancelPickup(RecyclingSubmission $s, User $by, string $note): void
    {
        $request = $s->collection_request_id ? CollectionRequest::query()->find($s->collection_request_id) : null;
        if (! $request || in_array($request->status, [CollectionRequestStatus::Cancelled, CollectionRequestStatus::Rejected, CollectionRequestStatus::Completed, CollectionRequestStatus::PartiallyCompleted], true)) {
            return;
        }
        try {
            $this->scheduling->changeStatus($request, $by, CollectionRequestStatus::Cancelled, $note);
        } catch (Throwable $e) {
            throw new ApiException('The pickup could not be cancelled ('.$e->getMessage().'). Ask an admin to cancel it under Collection scheduling.', 409);
        }
    }

    private function locked(RecyclingSubmission $s): RecyclingSubmission
    {
        return RecyclingSubmission::query()->lockForUpdate()->findOrFail($s->id);
    }

    /** @param list<SubmissionStatus> $from */
    private function expect(RecyclingSubmission $s, array $from, string $action): void
    {
        if (! in_array($s->status, $from, true)) {
            throw new ApiException("A {$s->status->label()} submission cannot be {$action}.", 409);
        }
    }

    private function cents(mixed $kg): int
    {
        return $kg === null ? 0 : (int) round(((float) $kg) * 100);
    }

    private function materialName(RecyclingSubmissionItem $item): string
    {
        $item->loadMissing(['category', 'item']);

        return $item->item?->name ?? $item->category?->name ?? 'This material';
    }

    private function summary(RecyclingSubmissionItem $item): string
    {
        return sprintf('%s kg received, %s accepted, %s rejected, %s', $item->received_weight_kg ?? '–', $item->accepted_weight_kg ?? '–', $item->rejected_weight_kg ?? '–', $item->grade?->short() ?? 'no grade');
    }
}
