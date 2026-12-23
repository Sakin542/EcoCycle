<?php

namespace App\Services;

use App\Enums\DocumentState;
use App\Enums\VehicleDocumentType;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registration, insurance, fitness and tax-token papers, and their state.
 *
 * - The current document of a type is the newest one that is not archived and not renewed.
 * - A document is valid through its expiry day; with no expiry date it never expires.
 * - "Expiring soon" = within ecocycle.vehicles.expiring_soon_days.
 * - A missing required document (registration, insurance) is a warning only.
 * - An expired required document blocks NEW assignments when block_expired_documents is on.
 */
class VehicleDocumentService
{
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('ecocycle.collection.timezone'))->startOfDay();
    }

    public function stateOf(?VehicleDocument $doc, ?CarbonImmutable $today = null): DocumentState
    {
        if (! $doc) {
            return DocumentState::Missing;
        }
        if (! $doc->expires_on) {
            return DocumentState::Valid;
        }
        $today ??= $this->today();
        $expires = CarbonImmutable::parse($doc->expires_on->toDateString(), $today->getTimezone());
        if ($expires->lt($today)) {
            return DocumentState::Expired;
        }

        return $expires->lte($today->addDays((int) config('ecocycle.vehicles.expiring_soon_days'))) ? DocumentState::ExpiringSoon : DocumentState::Valid;
    }

    /** The current document per type (newest, not archived, not renewed). @return Collection<string, VehicleDocument> */
    public function current(Vehicle $vehicle): Collection
    {
        $docs = $vehicle->relationLoaded('documents') ? $vehicle->documents : $vehicle->documents()->get();

        return $docs->filter(fn (VehicleDocument $d) => $d->archived_at === null && $d->renewed_by_id === null)
            ->groupBy(fn (VehicleDocument $d) => $d->type->value)
            // No expiry date beats any date; otherwise the latest expiry wins.
            ->map(fn ($g) => $g->sortByDesc(fn (VehicleDocument $d) => [$d->expires_on === null ? 1 : 0, $d->expires_on?->timestamp ?? 0, $d->id])->first());
    }

    /**
     * Per type: state and the current document. Required types are always listed (Missing
     * when absent); other types only when present. `overall` is the worst state.
     *
     * @return array{overall: string, overall_label: string, blocking: bool, items: list<array<string, mixed>>}
     */
    public function summary(Vehicle $vehicle, ?CarbonImmutable $today = null): array
    {
        $today ??= $this->today();
        $current = $this->current($vehicle);
        $required = config('ecocycle.vehicles.required_documents');
        $items = [];
        foreach (VehicleDocumentType::cases() as $type) {
            $doc = $current->get($type->value);
            if (! $doc && ! in_array($type->value, $required, true)) {
                continue;
            }
            $state = $this->stateOf($doc, $today);
            $items[] = [
                'type' => $type->value,
                'label' => $type->label(),
                'required' => in_array($type->value, $required, true),
                'state' => $state->value,
                'state_label' => $state->label(),
                'expires_on' => $doc?->expires_on?->toDateString(),
                'days_left' => $doc?->expires_on ? (int) $today->diffInDays(CarbonImmutable::parse($doc->expires_on->toDateString(), $today->getTimezone()), false) : null,
                'document_id' => $doc?->id,
            ];
        }
        $worst = collect($items)->map(fn ($i) => DocumentState::from($i['state']))->sortByDesc(fn (DocumentState $s) => $s->severity())->first() ?? DocumentState::Valid;

        return [
            'overall' => $worst->value,
            'overall_label' => $worst->label(),
            'blocking' => $this->blocking($items) !== [],
            'items' => $items,
        ];
    }

    /** Messages for expired required documents that block new assignments (empty when the switch is off). @param list<array<string, mixed>> $items @return list<string> */
    public function blocking(array $items): array
    {
        if (! config('ecocycle.vehicles.block_expired_documents')) {
            return [];
        }

        return collect($items)
            ->filter(fn ($i) => $i['required'] && $i['state'] === DocumentState::Expired->value)
            ->map(fn ($i) => "{$i['label']} expired on {$i['expires_on']}")
            ->values()->all();
    }

    /** @param array<string, mixed> $data */
    public function add(Vehicle $vehicle, User $actor, array $data, ?UploadedFile $file = null, ?VehicleDocument $renews = null): VehicleDocument
    {
        $this->checkDates($data);

        return DB::transaction(function () use ($vehicle, $actor, $data, $file, $renews) {
            $doc = new VehicleDocument;
            $doc->fill($data);
            $doc->vehicle_id = $vehicle->id;
            $doc->type = $renews?->type ?? VehicleDocumentType::from($data['type']);
            $doc->created_by = $actor->id;
            if ($file) {
                [$doc->file_path, $doc->file_name] = $this->storeFile($vehicle, $file);
            }
            $doc->save();

            if ($renews) {
                $locked = VehicleDocument::query()->lockForUpdate()->findOrFail($renews->id);
                if ($locked->renewed_by_id !== null) {
                    throw new ApiException('This document was already renewed. Renew the newest one instead.', 409);
                }
                $locked->renewed_by_id = $doc->id;
                $locked->save();
            }

            return $doc;
        });
    }

    public function archive(VehicleDocument $doc): VehicleDocument
    {
        if ($doc->archived_at === null) {
            $doc->archived_at = now();
            $doc->save();
        }

        return $doc;
    }

    public function fileUrl(VehicleDocument $doc): ?string
    {
        return $this->link($doc->file_path);
    }

    /** A short-lived signed link to a private file. */
    public function link(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        return $disk->temporaryUrl($path, now()->addMinutes((int) config('ecocycle.vehicles.file_link_minutes')));
    }

    /**
     * Stores an uploaded PDF or image on the private disk, checking its real type.
     *
     * @return array{0: string, 1: string}
     */
    public function storeFile(Vehicle $vehicle, UploadedFile $file, string $folder = 'documents'): array
    {
        $ext = $this->realExtension($file, ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], 'file');
        $path = $file->storeAs("vehicles/{$vehicle->id}/{$folder}", Str::uuid().'.'.$ext, 'local');

        return [$path, Str::limit($file->getClientOriginalName(), 140, '')];
    }

    /** The file's real type from its bytes (not its name), limited to `$allowed`. @param array<string, string> $allowed */
    public function realExtension(UploadedFile $file, array $allowed, string $field): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if (! isset($allowed[$mime])) {
            throw ValidationException::withMessages([$field => 'Upload a '.implode(', ', array_map('strtoupper', array_values(array_unique($allowed)))).' file.']);
        }

        return $allowed[$mime];
    }

    /** @param array<string, mixed> $data */
    private function checkDates(array $data): void
    {
        if (! empty($data['starts_on']) && ! empty($data['expires_on']) && $data['expires_on'] < $data['starts_on']) {
            throw ValidationException::withMessages(['expires_on' => 'The expiry date must be on or after the start date.']);
        }
    }
}
