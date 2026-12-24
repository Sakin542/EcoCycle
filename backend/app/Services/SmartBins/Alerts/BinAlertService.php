<?php

namespace App\Services\SmartBins\Alerts;

use App\Enums\BinAlertStatus;
use App\Enums\BinAlertType;
use App\Enums\BinFreshness;
use App\Enums\BinProblemSource;
use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Enums\BinReportReview;
use App\Enums\SmartBinStatus;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinAlert;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinReading;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Smart bin alerts (STEP 16). One method decides, for one bin, which alerts should be open,
 * and opens and resolves them to match. It is called after every saved bin change (through
 * BinAlertQueue), on BinOverflowDetected / BinProblemReported, and every 15 minutes for all bins
 * (missed alerts, "no recent update", old ones). Running it again changes nothing.
 *
 * Types (limits from config ecocycle.smart_bins, never repeated):
 *  - almost_full (info): level from almost_full up to full − 1;
 *  - full (warning): level from full up to overflowing − 1, or status full;
 *  - overflow (critical): an open overflow event;
 *  - no_recent_update (warning): the STEP 15 freshness rule (no recent update or never updated);
 *  - damaged (warning): an open damaged / blocked / lid broken report; from residents only once
 *    it is confirmed.
 * Rules:
 *  - one level alert per bin: a worse level opens the higher alert and resolves the lower one
 *    ("Replaced by a higher alert");
 *  - a level alert is resolved only when the level is clear_margin points below its limit;
 *  - inactive and archived bins have no alerts; in maintenance only "damaged" stays;
 *  - estimates are never used (only real readings);
 *  - resolved by hand while the cause still existed (`suppressed`): not reopened until the cause
 *    has ended and come back.
 */
class BinAlertService
{
    public function __construct(
        private readonly BinAlertNotifier $notifier,
        private readonly BinTaskService $tasks,
    ) {}

    /**
     * Brings one bin's alerts in line with its state.
     *
     * @return array{opened: list<SmartBinAlert>, resolved: list<SmartBinAlert>}
     */
    public function evaluate(int $binId, ?Carbon $now = null): array
    {
        $now ??= now();
        $result = DB::transaction(function () use ($binId, $now) {
            $bin = SmartBin::withTrashed()->with('category')->lockForUpdate()->find($binId);
            if (! $bin) {
                return ['opened' => [], 'resolved' => []];
            }
            $open = SmartBinAlert::query()->where('smart_bin_id', $bin->id)->unresolved()->lockForUpdate()->get()->keyBy(fn ($a) => $a->type->value);
            [$wanted, $why] = $this->wanted($bin, $open, $now);

            $opened = [];
            $resolved = [];
            // Resolve first (a lower level alert gives way before the higher one opens).
            foreach ($open as $type => $alert) {
                if (! isset($wanted[$type])) {
                    $resolved[] = $this->close($alert, null, $why[$type] ?? 'The cause has ended.');
                }
            }
            // A cause that ended clears the "resolved by hand" block, so it may open next time.
            $ended = array_diff(BinAlertType::values(), array_keys($wanted));
            if ($ended) {
                SmartBinAlert::query()->where('smart_bin_id', $bin->id)->where('suppressed', true)->whereIn('type', $ended)->update(['suppressed' => false, 'updated_at' => $now]);
            }

            foreach ($wanted as $type => $w) {
                if (isset($open[$type])) {
                    $this->refresh($open[$type], $w);

                    continue;
                }
                if (SmartBinAlert::query()->where('smart_bin_id', $bin->id)->where('type', $type)->where('suppressed', true)->exists()) {
                    continue; // resolved by hand; the cause has not ended yet
                }
                if ($alert = $this->openAlert($bin, BinAlertType::from($type), $w, $now)) {
                    $opened[] = $alert;
                }
            }

            return ['opened' => $opened, 'resolved' => $resolved];
        });

        foreach ($result['opened'] as $alert) {
            rescue(fn () => $this->tasks->alertOpened($alert));
            rescue(fn () => $this->notifier->opened($alert));
        }

        return $result;
    }

    /** @return array{bins: int, opened: int, resolved: int} */
    public function evaluateAll(?Carbon $now = null): array
    {
        $totals = ['bins' => 0, 'opened' => 0, 'resolved' => 0];
        SmartBin::withTrashed()->select('id')->orderBy('id')->chunkById(200, function ($bins) use (&$totals, $now) {
            foreach ($bins as $bin) {
                $r = $this->evaluate($bin->id, $now);
                $totals['bins']++;
                $totals['opened'] += count($r['opened']);
                $totals['resolved'] += count($r['resolved']);
            }
        });

        return $totals;
    }

    // ---------------------------------------------------------------- staff actions

    public function acknowledge(SmartBinAlert $alert, User $by): SmartBinAlert
    {
        return DB::transaction(function () use ($alert, $by) {
            $alert = SmartBinAlert::query()->lockForUpdate()->findOrFail($alert->id);
            if ($alert->status === BinAlertStatus::Resolved) {
                throw new ApiException('This alert is already resolved.', 409);
            }
            if ($alert->status === BinAlertStatus::Open) {
                $alert->forceFill(['status' => BinAlertStatus::Acknowledged, 'acknowledged_by' => $by->id, 'acknowledged_at' => now()])->save();
            }

            return $alert;
        });
    }

    /** @param list<int> $ids @return int how many were acknowledged now */
    public function acknowledgeMany(array $ids, User $by): int
    {
        return DB::transaction(function () use ($ids, $by) {
            $count = 0;
            SmartBinAlert::query()->whereKey($ids)->where('status', BinAlertStatus::Open->value)->lockForUpdate()->get()
                ->each(function (SmartBinAlert $a) use ($by, &$count) {
                    $a->forceFill(['status' => BinAlertStatus::Acknowledged, 'acknowledged_by' => $by->id, 'acknowledged_at' => now()])->save();
                    $count++;
                });

            return $count;
        });
    }

    /**
     * Resolved by hand. While the cause still exists a note is required, and the alert will not
     * open again until the cause has ended and come back.
     */
    public function resolve(SmartBinAlert $alert, User $by, ?string $note): SmartBinAlert
    {
        return DB::transaction(function () use ($alert, $by, $note) {
            $bin = SmartBin::withTrashed()->with('category')->lockForUpdate()->findOrFail($alert->smart_bin_id);
            $alert = SmartBinAlert::query()->lockForUpdate()->findOrFail($alert->id);
            if ($alert->status === BinAlertStatus::Resolved) {
                throw new ApiException('This alert is already resolved.', 409);
            }
            $open = SmartBinAlert::query()->where('smart_bin_id', $bin->id)->unresolved()->get()->keyBy(fn ($a) => $a->type->value);
            [$wanted] = $this->wanted($bin, $open, now());
            $stillThere = isset($wanted[$alert->type->value]);
            if ($stillThere && blank($note)) {
                throw ValidationException::withMessages(['resolution_note' => 'The cause is still there. Say why you resolve it; it will not open again until the cause ends and comes back.']);
            }

            return $this->close($alert, $by, $note ?: 'Resolved by staff.', suppress: $stillThere);
        });
    }

    // ---------------------------------------------------------------- rules

    /**
     * The alerts a bin should have now, and why each other type should be resolved.
     *
     * @param  Collection<string, SmartBinAlert>  $open
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
     */
    public function wanted(SmartBin $bin, Collection $open, Carbon $now): array
    {
        $why = [];
        $wanted = [];
        $code = $bin->bin_code;
        if ($bin->trashed() || $bin->status === SmartBinStatus::Inactive) {
            $note = $bin->trashed() ? 'Bin archived.' : 'Bin made inactive.';

            return [[], array_fill_keys(BinAlertType::values(), $note)];
        }
        $maintenance = $bin->status === SmartBinStatus::Maintenance;

        // Damaged: staff reports, or residents' reports once confirmed.
        $problem = SmartBinProblemReport::query()->where('smart_bin_id', $bin->id)
            ->whereIn('status', [BinProblemStatus::Open->value, BinProblemStatus::InProgress->value])
            ->whereIn('type', [BinProblemType::Damaged->value, BinProblemType::Blocked->value, BinProblemType::LidBroken->value])
            ->where(fn ($q) => $q->where('source', '!=', BinProblemSource::Resident->value)->orWhere('review_result', BinReportReview::Confirmed->value))
            ->orderBy('created_at')->first();
        if ($problem) {
            $wanted['damaged'] = [
                'title' => "{$code}: {$problem->type->label()}",
                'details' => trim(($problem->description ? "{$problem->description} " : '').'Location: '.$bin->locationText()),
                'source_type' => 'problem_report', 'source_id' => $problem->id, 'level' => null,
            ];
        } else {
            $why['damaged'] = 'Problem resolved.';
        }

        if ($maintenance) {
            foreach (['almost_full', 'full', 'overflow', 'no_recent_update'] as $t) {
                $why[$t] = 'Maintenance started.';
            }

            return [$wanted, $why];
        }

        // No recent update (STEP 15 rule, real readings only).
        $fresh = $bin->freshness($now);
        if ($fresh === BinFreshness::NoRecentUpdate || $fresh === BinFreshness::NeverUpdated) {
            $wanted['no_recent_update'] = [
                'title' => $fresh === BinFreshness::NeverUpdated ? "{$code} was never updated" : "No update from {$code} for ".$bin->last_reading_at->diffForHumans($now, ['syntax' => Carbon::DIFF_ABSOLUTE, 'parts' => 1]),
                'details' => ($fresh === BinFreshness::NeverUpdated ? 'No reading since it was added. ' : 'Last real reading '.$bin->current_fill_percentage.'% at '.$this->when($bin->last_reading_at).'. ').'Limit: '.$bin->updateLimitHours().' h. Location: '.$bin->locationText(),
                'source_type' => null, 'source_id' => null, 'level' => $bin->last_reading_at ? $bin->current_fill_percentage : null,
            ];
        } else {
            $why['no_recent_update'] = $bin->last_reading_at ? 'New reading at '.$this->when($bin->last_reading_at).'.' : 'Back within its first update period.';
        }

        // Level alerts: one at most, worst first, with the clear margin.
        $limits = config('ecocycle.smart_bins');
        $margin = (int) config('ecocycle.bin_alerts.clear_margin');
        $level = $bin->last_reading_at ? (int) $bin->current_fill_percentage : null;
        $overflow = SmartBinOverflowEvent::query()->where('open_bin_id', $bin->id)->first();
        $raw = match (true) {
            $overflow !== null => BinAlertType::Overflow,
            ($level !== null && $level >= $limits['full']) || $bin->status === SmartBinStatus::Full => BinAlertType::Full,
            $level !== null && $level >= $limits['almost_full'] => BinAlertType::AlmostFull,
            default => null,
        };
        $current = $open->first(fn (SmartBinAlert $a) => $a->type->isLevel())?->type;
        $keep = match ($current) {
            BinAlertType::Full => ($level !== null && $level >= $limits['full'] - $margin) || $bin->status === SmartBinStatus::Full,
            BinAlertType::AlmostFull => $level !== null && $level >= $limits['almost_full'] - $margin,
            default => false, // an overflow ends with its overflow event
        };
        $type = match (true) {
            $raw && (! $current || $raw->rank() >= $current->rank()) => $raw,
            $current && $keep => $current,
            default => $raw,
        };

        $emptied = $bin->last_emptied_at && $bin->last_reading_at && $bin->last_emptied_at->equalTo($bin->last_reading_at);
        $lower = $emptied ? 'Bin emptied.' : ($level !== null ? "Level dropped to {$level}%." : 'The level is below the limit.');
        foreach ([BinAlertType::AlmostFull, BinAlertType::Full, BinAlertType::Overflow] as $t) {
            if ($t === $type) {
                continue;
            }
            $why[$t->value] = $type && $type->rank() > $t->rank() ? 'Replaced by a higher alert.'
                : ($t === BinAlertType::Overflow ? ($emptied ? 'Bin emptied.' : 'Overflow ended.') : $lower);
        }
        if ($type) {
            $reading = SmartBinReading::query()->where('smart_bin_id', $bin->id)->orderByDesc('recorded_at')->orderByDesc('id')->value('id');
            $wanted[$type->value] = match ($type) {
                BinAlertType::Overflow => [
                    'title' => "{$code} is overflowing",
                    'details' => 'Since '.$this->when($overflow->started_at).($overflow->cause?->value === 'reported' ? ' (reported by a person)' : '').'. Location: '.$bin->locationText(),
                    'source_type' => 'overflow_event', 'source_id' => $overflow->id, 'level' => $level,
                ],
                default => [
                    'title' => "{$code} is ".mb_strtolower($type->label()).($level !== null ? " ({$level}%)" : ''),
                    'details' => ($level !== null ? "Real level {$level}% at ".$this->when($bin->last_reading_at).'. ' : 'Status full. ').'Location: '.$bin->locationText(),
                    'source_type' => $reading ? 'reading' : null, 'source_id' => $reading, 'level' => $level,
                ],
            };
        }

        return [$wanted, $why];
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string, mixed> $w */
    private function openAlert(SmartBin $bin, BinAlertType $type, array $w, Carbon $now): ?SmartBinAlert
    {
        try {
            return DB::transaction(function () use ($bin, $type, $w, $now) {
                $alert = new SmartBinAlert(['details' => $w['details']]);
                $alert->forceFill([
                    'smart_bin_id' => $bin->id,
                    'type' => $type,
                    'severity' => $type->severity(),
                    'status' => BinAlertStatus::Open,
                    'title' => mb_substr($w['title'], 0, 160),
                    'source_type' => $w['source_type'],
                    'source_id' => $w['source_id'],
                    'open_key' => SmartBinAlert::openKey($bin->id, $type),
                    'level_key' => $type->isLevel() ? $bin->id : null,
                    'level_at_open' => $w['level'],
                    'opened_at' => $now,
                ])->save();

                return $alert;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // opened by another request at the same moment
        }
    }

    /** Keeps an open alert's title and details current (quietly: not a new alert). @param array<string, mixed> $w */
    private function refresh(SmartBinAlert $alert, array $w): void
    {
        $title = mb_substr($w['title'], 0, 160);
        if ($alert->title !== $title || $alert->details !== $w['details'] || ($w['source_id'] && $alert->source_id !== $w['source_id'])) {
            $alert->forceFill(['title' => $title, 'details' => $w['details'], 'source_type' => $w['source_type'] ?? $alert->source_type, 'source_id' => $w['source_id'] ?? $alert->source_id])->saveQuietly();
        }
    }

    private function close(SmartBinAlert $alert, ?User $by, string $note, bool $suppress = false): SmartBinAlert
    {
        $alert->forceFill([
            'status' => BinAlertStatus::Resolved,
            'open_key' => null,
            'level_key' => null,
            'resolved_at' => now(),
            'resolved_by' => $by?->id,
            'resolution_note' => mb_substr($note, 0, 255),
            'suppressed' => $suppress,
        ])->save();

        return $alert;
    }

    private function when(?\DateTimeInterface $at): string
    {
        return $at ? Carbon::instance($at)->setTimezone(config('ecocycle.collection.timezone'))->format('H:i, j M') : 'never';
    }
}
