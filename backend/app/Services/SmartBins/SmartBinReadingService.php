<?php

namespace App\Services\SmartBins;

use App\Enums\BinReadingSource;
use App\Enums\OverflowCause;
use App\Enums\SmartBinStatus;
use App\Events\BinOverflowDetected;
use App\Events\SmartBinUpdated;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinReading;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fill-level readings and overflow events (STEP 14). The only writer of bin levels.
 *
 * - Every reading is kept, with who, when and its source; history is never edited.
 * - The bin row is locked for the whole write, so two readings at once cannot conflict.
 * - A reading older than the bin's latest is kept in history only (it never replaces a newer level).
 * - Status: active ↔ full (100 %) follows the level only while the bin is in use; a bin in
 *   maintenance keeps that status and an inactive (or archived) bin takes no readings.
 * - Overflow: one open event per bin. A level reaching `overflowing` opens one (cause level);
 *   it closes when the level drops below `full` or the bin is emptied. An overflow a person
 *   reported closes only when the bin is emptied or staff resolve it.
 * - BinOverflowDetected fires once per overflow, after the transaction is saved.
 * - The bin is saved quietly: routine readings stay out of the audit log.
 */
class SmartBinReadingService
{
    /**
     * @return array{reading: SmartBinReading, applied: bool, bin: SmartBin, overflow_opened: ?SmartBinOverflowEvent}
     */
    public function record(SmartBin $bin, ?User $by, int $level, ?\DateTimeInterface $at = null, ?string $note = null, BinReadingSource $source = BinReadingSource::Manual): array
    {
        if ($level < 0 || $level > 100) {
            throw ValidationException::withMessages(['fill_percentage' => 'The fill level must be between 0 and 100.']);
        }
        $at = $at ? Carbon::instance($at) : now();
        if ($at->gt(now()->addMinutes((int) config('ecocycle.smart_bins.future_tolerance_minutes')))) {
            throw ValidationException::withMessages(['recorded_at' => 'A reading cannot be in the future.']);
        }

        $result = DB::transaction(function () use ($bin, $by, $level, $at, $note, $source) {
            $bin = SmartBin::withTrashed()->lockForUpdate()->findOrFail($bin->id);
            if ($bin->trashed()) {
                throw new ApiException('This bin is archived. Restore it before recording levels.', 409);
            }
            if ($bin->status === SmartBinStatus::Inactive) {
                throw ValidationException::withMessages(['fill_percentage' => 'This bin is inactive and cannot take readings. Activate it first.']);
            }

            $reading = new SmartBinReading(['fill_percentage' => $level, 'recorded_at' => $at->copy()->setTimezone(config('app.timezone')), 'note' => $note ?: null]);
            $reading->forceFill(['smart_bin_id' => $bin->id, 'recorded_by' => $by?->id, 'source' => $source])->save();

            // A late reading (older than the latest) goes into history only.
            $applied = $bin->last_reading_at === null || $at->gte($bin->last_reading_at);
            if ($applied) {
                $bin->forceFill(['current_fill_percentage' => $level, 'last_reading_at' => $reading->recorded_at]);
                if ($bin->status->inService()) {
                    $bin->status = $level >= 100 ? SmartBinStatus::Full : SmartBinStatus::Active;
                }
            }
            if ($source === BinReadingSource::Emptied && ($bin->last_emptied_at === null || $at->gte($bin->last_emptied_at))) {
                $bin->last_emptied_at = $reading->recorded_at;
            }
            $bin->saveQuietly();

            $opened = $applied || $source === BinReadingSource::Emptied ? $this->followLevel($bin, $by, $level, $source, $at) : null;
            // Inside the transaction, so level and overflow go out as one live update at commit.
            app(SmartBinBroadcaster::class)->touched($bin->id, 'level');

            return ['reading' => $reading, 'applied' => $applied, 'bin' => $bin, 'overflow_opened' => $opened];
        });

        $this->announce($result['bin'], $result['overflow_opened']);

        return $result;
    }

    /** "Mark as emptied": a 0 % reading with source emptied, which also closes any open overflow. */
    public function markEmptied(SmartBin $bin, ?User $by, ?string $note = null): array
    {
        return $this->record($bin, $by, 0, now(), $note ?: 'Emptied', BinReadingSource::Emptied);
    }

    /**
     * A person reports the bin overflowing (STEP 14: a problem report of type "overflowing").
     * Opens an overflow event (cause reported) unless one is already open.
     */
    public function reportOverflow(SmartBin $bin, ?User $by, ?string $note = null): SmartBinOverflowEvent
    {
        $opened = null;
        $event = DB::transaction(function () use ($bin, $by, $note, &$opened) {
            $bin = SmartBin::query()->lockForUpdate()->findOrFail($bin->id);
            $open = $this->open($bin);
            if ($open) {
                return $open;
            }

            // The highest level is the last known level (people report overflow when it isn't typed in).
            $level = $bin->last_reading_at ? (int) $bin->current_fill_percentage : 100;

            return $opened = $this->openEvent($bin, $by, OverflowCause::Reported, $level, now(), $note);
        });
        $this->announce($bin->refresh(), $opened);

        return $event;
    }

    /** A staff decision: the overflow is over (e.g. a reported overflow that was a mistake). */
    public function resolveOverflow(SmartBinOverflowEvent $event, User $by, ?string $note = null): SmartBinOverflowEvent
    {
        return DB::transaction(function () use ($event, $by, $note) {
            SmartBin::withTrashed()->lockForUpdate()->find($event->smart_bin_id);
            $event = SmartBinOverflowEvent::query()->lockForUpdate()->findOrFail($event->id);
            if (! $event->isOpen()) {
                throw new ApiException('This overflow is already resolved.', 409);
            }
            $this->close($event, $by, $note ?: 'Resolved by staff.');

            return $event;
        });
    }

    // ---------------------------------------------------------------- helpers

    /** Opens, raises or closes the overflow event after an applied reading. Returns a newly opened event. */
    private function followLevel(SmartBin $bin, ?User $by, int $level, BinReadingSource $source, Carbon $at): ?SmartBinOverflowEvent
    {
        $limits = config('ecocycle.smart_bins');
        $open = $this->open($bin);

        if ($source === BinReadingSource::Emptied) {
            if ($open) {
                $this->close($open, $by, 'Bin emptied.');
            }

            return null;
        }
        if ($level >= $limits['overflowing']) {
            if ($open) {
                $open->forceFill(['highest_level' => max($open->highest_level, $level)])->save();

                return null;
            }

            return $this->openEvent($bin, $by, OverflowCause::Level, $level, $at);
        }
        if ($open && $open->cause === OverflowCause::Level && $level < $limits['full']) {
            $this->close($open, $by, "Level dropped to {$level}%.");
        } elseif ($open && $level > $open->highest_level) {
            $open->forceFill(['highest_level' => $level])->save();
        }

        return null;
    }

    private function open(SmartBin $bin): ?SmartBinOverflowEvent
    {
        return SmartBinOverflowEvent::query()->where('open_bin_id', $bin->id)->lockForUpdate()->first();
    }

    private function openEvent(SmartBin $bin, ?User $by, OverflowCause $cause, int $level, Carbon $at, ?string $note = null): SmartBinOverflowEvent
    {
        $event = new SmartBinOverflowEvent(['note' => $note ?: null]);
        $event->forceFill([
            'smart_bin_id' => $bin->id,
            'open_bin_id' => $bin->id,
            'cause' => $cause,
            'highest_level' => $level,
            'started_at' => $at->copy()->setTimezone(config('app.timezone')),
            'reported_by' => $by?->id,
        ])->save();

        return $event;
    }

    private function close(SmartBinOverflowEvent $event, ?User $by, string $note): void
    {
        $event->forceFill([
            'open_bin_id' => null,
            'resolved_at' => now(),
            'resolved_by' => $by?->id,
            'note' => trim(($event->note ? $event->note.' · ' : '').$note),
        ])->save();
    }

    /** After commit: move the bin on open maps, and announce a new overflow once. */
    private function announce(SmartBin $bin, ?SmartBinOverflowEvent $opened): void
    {
        DB::afterCommit(function () use ($bin, $opened) {
            rescue(fn () => event(new SmartBinUpdated($bin)));
            if ($opened) {
                BinOverflowDetected::dispatch($bin, $opened);
            }
        });
    }
}
