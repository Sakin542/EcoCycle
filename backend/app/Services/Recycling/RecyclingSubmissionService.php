<?php

namespace App\Services\Recycling;

use App\Enums\CollectionRequestStatus;
use App\Enums\SubmissionMethod;
use App\Enums\SubmissionStatus;
use App\Exceptions\ApiException;
use App\Jobs\AnalyzeRecyclingPhoto;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\RecyclingCenter;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionHistory;
use App\Models\RecyclingSubmissionItem;
use App\Models\User;
use App\Services\CollectionAssignmentService;
use App\Services\CollectionRequestService;
use App\Services\CollectionSchedulingService;
use App\Services\VisionClient;
use App\Support\CleanImage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A resident's recycling submissions (STEP 18): draft → submitted, edits until the center accepts,
 * cancel until it is received, photos, and the link to ONE normal collection request for pickups
 * (created through CollectionRequestService, never a second pickup system). Every status change
 * is a recycling_submission_histories row.
 */
class RecyclingSubmissionService
{
    public const DISK = 'local';

    public function __construct(
        private readonly SubmissionRules $rules,
        private readonly CollectionRequestService $requests,
        private readonly CollectionSchedulingService $scheduling,
        private readonly CollectionAssignmentService $assignments,
    ) {}

    // ---------------------------------------------------------------- resident

    /** @param array<string, mixed> $data validated SubmissionRequest data */
    public function create(User $resident, array $data): RecyclingSubmission
    {
        $open = RecyclingSubmission::query()->where('user_id', $resident->id)->open()->count();
        $max = (int) config('ecocycle.recycling.max_open_per_resident');
        if ($open >= $max) {
            throw new ApiException("You already have {$max} open submissions. Finish or cancel one before starting another.", 409);
        }
        [$center, $resolved] = $this->check($resident, $data);

        $submission = DB::transaction(function () use ($resident, $data, $center, $resolved) {
            $s = new RecyclingSubmission(['notes' => $data['notes'] ?? null]);
            $s->forceFill([
                'submission_code' => $this->code(), 'user_id' => $resident->id, 'recycling_center_id' => $center->id,
                'method' => SubmissionMethod::from($data['method']), 'planned_date' => $data['planned_date'],
                'address_id' => $data['method'] === 'pickup' ? $data['address_id'] : null,
                'pickup_time_slot_id' => $data['method'] === 'pickup' ? $data['pickup_time_slot_id'] : null,
                'status' => SubmissionStatus::Draft,
            ])->save();
            $this->syncItems($s, $data['items'], $resolved);
            $this->history($s, null, SubmissionStatus::Draft, $resident, 'Created by the resident.');

            return $s;
        });

        return ! empty($data['submit']) ? $this->submit($submission, $resident) : $submission->refresh();
    }

    /** Changes while draft or submitted (before the center accepts). @param array<string, mixed> $data */
    public function update(RecyclingSubmission $submission, User $resident, array $data): RecyclingSubmission
    {
        return DB::transaction(function () use ($submission, $resident, $data) {
            $s = RecyclingSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if (! $s->status->editable()) {
                throw new ApiException("A {$s->status->label()} submission can no longer be changed.", 409);
            }
            $merged = $data + [
                'recycling_center_id' => $s->recycling_center_id, 'method' => $s->method->value, 'planned_date' => $s->planned_date->toDateString(),
                'address_id' => $s->address_id, 'pickup_time_slot_id' => $s->pickup_time_slot_id,
                'items' => $s->items()->get()->map(fn ($i) => ['id' => $i->id, 'waste_category_id' => $i->waste_category_id, 'waste_item_id' => $i->waste_item_id,
                    'estimated_quantity' => $i->estimated_quantity, 'estimated_unit' => $i->estimated_unit?->value, 'note' => $i->note])->all(),
            ];
            if ($s->status === SubmissionStatus::Submitted && $merged['method'] !== $s->method->value) {
                throw ValidationException::withMessages(['method' => 'Cancel this submission and create a new one to change how it reaches the center.']);
            }
            [$center, $resolved] = $this->check($resident, $merged);
            $s->fill(['notes' => array_key_exists('notes', $data) ? $data['notes'] : $s->notes]);
            $s->forceFill([
                'recycling_center_id' => $center->id, 'method' => SubmissionMethod::from($merged['method']), 'planned_date' => $merged['planned_date'],
                'address_id' => $merged['method'] === 'pickup' ? $merged['address_id'] : null,
                'pickup_time_slot_id' => $merged['method'] === 'pickup' ? $merged['pickup_time_slot_id'] : null,
            ])->save();
            if (array_key_exists('items', $data)) {
                $this->syncItems($s, $merged['items'], $resolved);
            }
            if ($s->collection_request_id) {
                $this->updatePickup($s, $resident);
            }

            return $s->refresh();
        });
    }

    /** draft → submitted; a pickup gets its collection request now. */
    public function submit(RecyclingSubmission $submission, User $resident): RecyclingSubmission
    {
        return DB::transaction(function () use ($submission, $resident) {
            $s = RecyclingSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($s->status === SubmissionStatus::Submitted) {
                return $s; // sent twice: nothing more to do
            }
            if ($s->status !== SubmissionStatus::Draft) {
                throw new ApiException("A {$s->status->label()} submission cannot be sent again.", 409);
            }
            $items = $s->items()->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Add at least one material.']);
            }
            $this->check($resident, [
                'recycling_center_id' => $s->recycling_center_id, 'method' => $s->method->value, 'planned_date' => $s->planned_date->toDateString(),
                'address_id' => $s->address_id, 'pickup_time_slot_id' => $s->pickup_time_slot_id,
                'items' => $items->map(fn ($i) => ['waste_category_id' => $i->waste_category_id, 'waste_item_id' => $i->waste_item_id,
                    'estimated_quantity' => $i->estimated_quantity, 'estimated_unit' => $i->estimated_unit?->value])->all(),
            ]);
            if ($s->isPickup()) {
                $this->createPickup($s, $resident, $items);
            }
            $s->forceFill(['submitted_at' => now()]);
            $this->move($s, SubmissionStatus::Submitted, $resident, $s->isPickup() ? 'Sent to the center; pickup requested.' : 'Sent to the center.');

            return $s->refresh();
        });
    }

    /** Until the center has received it. A pickup's collection request is cancelled too. */
    public function cancel(RecyclingSubmission $submission, User $resident, ?string $reason): RecyclingSubmission
    {
        return DB::transaction(function () use ($submission, $resident, $reason) {
            $s = RecyclingSubmission::query()->lockForUpdate()->findOrFail($submission->id);
            if ($s->status === SubmissionStatus::Cancelled) {
                return $s;
            }
            if (! $s->status->cancellable()) {
                throw new ApiException("A {$s->status->label()} submission can no longer be cancelled.", 409);
            }
            $reason = $reason ?: 'Cancelled by the resident.';
            $s->forceFill(['cancelled_at' => now(), 'reason' => Str::limit($reason, 250, '')]);
            $this->move($s, SubmissionStatus::Cancelled, $resident, $reason);
            if ($request = $s->collectionRequest()->first()) {
                if (! in_array($request->status, [CollectionRequestStatus::Cancelled, CollectionRequestStatus::Rejected], true)) {
                    if (! $request->status->residentCanCancel()) {
                        throw new ApiException('The pickup is already on its way and cannot be cancelled here. Contact EcoCycle support.', 409);
                    }
                    $this->requests->cancel($request, $resident, "Recycling submission {$s->submission_code} cancelled.", $this->assignments);
                }
            }

            return $s->refresh();
        });
    }

    /** Resident photos (until the center has received it) and center photos (while receiving). */
    public function addPhoto(RecyclingSubmissionItem $item, User $by, UploadedFile $file, string $takenBy): RecyclingItemPhoto
    {
        $s = $item->submission()->firstOrFail();
        $allowed = $takenBy === RecyclingItemPhoto::RESIDENT
            ? in_array($s->status, [SubmissionStatus::Draft, SubmissionStatus::Submitted, SubmissionStatus::Accepted], true)
            : in_array($s->status, [SubmissionStatus::Submitted, SubmissionStatus::Accepted, SubmissionStatus::Received], true);
        if (! $allowed) {
            throw new ApiException("Photos cannot be added to a {$s->status->label()} submission.", 409);
        }
        $max = (int) config('ecocycle.recycling.max_photos_per_item');
        if ($item->photos()->where('taken_by', $takenBy)->count() >= $max) {
            throw ValidationException::withMessages(['photo' => "Up to {$max} photos per material."]);
        }
        [$bytes, $ext] = CleanImage::from($file, 'photo', (int) config('ecocycle.recycling.max_photo_kb'));
        $path = "recycling/{$s->id}/{$item->id}/".Str::uuid().".{$ext}";
        Storage::disk(self::DISK)->put($path, $bytes);
        try {
            $photo = new RecyclingItemPhoto;
            $photo->forceFill(['recycling_submission_item_id' => $item->id, 'taken_by' => $takenBy, 'path' => $path, 'size_bytes' => strlen($bytes), 'uploaded_by' => $by->id])->save();
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }
        // The photo check is a hint only: a missing or failing vision service never blocks the upload.
        if (app(VisionClient::class)->enabled()) {
            DB::afterCommit(fn () => AnalyzeRecyclingPhoto::dispatch($photo->id));
        }

        return $photo;
    }

    public function deletePhoto(RecyclingItemPhoto $photo, User $by): void
    {
        $s = $photo->item()->firstOrFail()->submission()->firstOrFail();
        if ($photo->taken_by === RecyclingItemPhoto::RESIDENT && ! $s->status->editable()) {
            throw new ApiException('Photos cannot be removed once the center has accepted the submission.', 409);
        }
        if ($s->status->isFinal()) {
            throw new ApiException('Photos of a finished submission are kept.', 409);
        }
        Storage::disk(self::DISK)->delete($photo->path);
        $photo->delete();
    }

    /** A 10-minute link to a private photo. */
    public function link(?string $path): ?string
    {
        if (! $path || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return $disk->temporaryUrl($path, now()->addMinutes(10));
    }

    // ---------------------------------------------------------------- shared

    /** Saves the new status and writes the history row (inside the caller's transaction). */
    public function move(RecyclingSubmission $s, SubmissionStatus $next, ?User $by, ?string $note = null): void
    {
        $old = $s->status;
        $s->forceFill(['status' => $next])->save();
        $this->history($s, $old, $next, $by, $note);
    }

    public function history(RecyclingSubmission $s, ?SubmissionStatus $old, SubmissionStatus $new, ?User $by, ?string $note = null): void
    {
        $h = new RecyclingSubmissionHistory(['note' => $note ? Str::limit($note, 495, '') : null]);
        $h->forceFill(['recycling_submission_id' => $s->id, 'old_status' => $old, 'new_status' => $new, 'changed_by' => $by?->id, 'created_at' => now()])->save();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Center, day, materials and (for pickups) address and slot.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: RecyclingCenter, 1: array<int, array<string, mixed>>}
     */
    private function check(User $resident, array $data): array
    {
        $center = RecyclingCenter::query()->with(['materials', 'hours', 'specialHours'])->find($data['recycling_center_id'] ?? 0);
        if (! $center) {
            throw ValidationException::withMessages(['recycling_center_id' => 'Choose a recycling center.']);
        }
        $date = Carbon::parse($data['planned_date'], $this->rules->tz())->startOfDay();
        $today = now($this->rules->tz())->startOfDay();
        if ($date->lt($today) || $date->gt($today->copy()->addDays((int) config('ecocycle.recycling.max_days_ahead')))) {
            throw ValidationException::withMessages(['planned_date' => 'Choose a day from today up to '.config('ecocycle.recycling.max_days_ahead').' days ahead.']);
        }
        $items = array_values($data['items'] ?? []);
        if (! $items || count($items) > (int) config('ecocycle.recycling.max_items')) {
            throw ValidationException::withMessages(['items' => 'Add 1 to '.config('ecocycle.recycling.max_items').' materials.']);
        }
        $resolved = $this->rules->checkMaterials($items);
        $this->rules->assertCenterCanTake($center, $date->toDateString(), $items, $resolved);
        if (($data['method'] ?? null) === 'pickup') {
            $address = Address::query()->where('user_id', $resident->id)->find($data['address_id'] ?? 0);
            if (! $address) {
                throw ValidationException::withMessages(['address_id' => 'Choose one of your saved addresses for the pickup.']);
            }
            if (empty($data['pickup_time_slot_id'])) {
                throw ValidationException::withMessages(['pickup_time_slot_id' => 'Choose a pickup time.']);
            }
        }

        return [$center, $resolved];
    }

    /**
     * Replaces the materials: rows with an id are updated, new rows created, missing rows (and
     * their photos) removed.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $resolved
     */
    private function syncItems(RecyclingSubmission $s, array $rows, array $resolved): void
    {
        $existing = $s->items()->with('photos')->get()->keyBy('id');
        $keep = [];
        foreach (array_values($rows) as $i => $row) {
            $item = ! empty($row['id']) ? $existing->get($row['id']) : null;
            if (! empty($row['id']) && ! $item) {
                throw ValidationException::withMessages(["items.{$i}.id" => 'This material is not part of the submission.']);
            }
            $item ??= new RecyclingSubmissionItem;
            $item->fill(['note' => $row['note'] ?? null]);
            $item->forceFill([
                'recycling_submission_id' => $s->id, 'position' => $i,
                'waste_category_id' => $resolved[$i]['category']->id, 'waste_item_id' => $resolved[$i]['item']?->id,
                'estimated_quantity' => $row['estimated_quantity'] ?? null, 'estimated_unit' => $row['estimated_unit'] ?? 'kg',
            ])->save();
            $keep[] = $item->id;
        }
        foreach ($existing as $id => $item) {
            if (! in_array($id, $keep, true)) {
                foreach ($item->photos as $p) {
                    Storage::disk(self::DISK)->delete($p->path);
                }
                $item->delete();
            }
        }
    }

    private function createPickup(RecyclingSubmission $s, User $resident, $items): void
    {
        $first = $items->first();
        $request = $this->requests->create($resident, [
            'address_id' => $s->address_id, 'requested_date' => $s->planned_date->toDateString(), 'pickup_time_slot_id' => $s->pickup_time_slot_id,
            'request_type' => 'recyclable', 'waste_category_id' => $first->waste_category_id, 'waste_item_id' => $first->waste_item_id,
            'estimated_quantity' => $this->kgTotal($items), 'quantity_unit' => 'kg',
            'waste_description' => $this->describe($s, $items),
            'special_instructions' => "Recycling submission {$s->submission_code}: deliver to ".($s->center?->name ?? 'the center').'.',
        ], $this->scheduling);
        $s->forceFill(['collection_request_id' => $request->id])->save();
    }

    private function updatePickup(RecyclingSubmission $s, User $resident): void
    {
        $request = CollectionRequest::query()->find($s->collection_request_id);
        if (! $request) {
            return;
        }
        $items = $s->items()->get();
        $this->requests->update($request, $resident, [
            'address_id' => $s->address_id, 'requested_date' => $s->planned_date->toDateString(), 'pickup_time_slot_id' => $s->pickup_time_slot_id,
            'waste_category_id' => $items->first()->waste_category_id, 'waste_item_id' => $items->first()->waste_item_id,
            'estimated_quantity' => $this->kgTotal($items), 'quantity_unit' => 'kg', 'waste_description' => $this->describe($s, $items),
        ], $this->scheduling);
    }

    private function kgTotal($items): ?float
    {
        $kg = $items->filter(fn ($i) => $i->estimated_unit?->value === 'kg')->sum(fn ($i) => (float) $i->estimated_quantity);

        return $kg > 0 ? round($kg, 2) : null;
    }

    private function describe(RecyclingSubmission $s, $items): string
    {
        $items->loadMissing(['category', 'item']);

        return Str::limit('Recyclables for '.($s->center?->name ?? 'a recycling center').': '.$items->map(fn ($i) => ($i->item?->name ?? $i->category?->name)
            .($i->estimated_quantity ? ' '.rtrim(rtrim((string) $i->estimated_quantity, '0'), '.').' '.($i->estimated_unit?->value ?? 'kg') : ''))->implode(', '), 1990, '');
    }

    private function code(): string
    {
        do {
            // Letters and digits that are easy to read aloud at a counter (no 0/O, 1/I/L).
            $tail = substr(str_shuffle(str_repeat('ABCDEFGHJKMNPQRSTUVWXYZ23456789', 4)), 0, 5);
            $code = 'RS-'.now($this->rules->tz())->format('ymd').'-'.$tail;
        } while (RecyclingSubmission::query()->where('submission_code', $code)->exists());

        return $code;
    }
}
