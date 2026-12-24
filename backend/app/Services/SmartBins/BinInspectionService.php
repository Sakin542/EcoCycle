<?php

namespace App\Services\SmartBins;

use App\Enums\BinProblemType;
use App\Enums\InspectionResult;
use App\Enums\InspectionStatus;
use App\Exceptions\ApiException;
use App\Models\Collector;
use App\Models\SmartBin;
use App\Models\SmartBinInspection;
use App\Models\SmartBinInspectionSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bin inspection schedules and inspections (STEP 15). Dates are days in the collection
 * timezone (Dhaka).
 *
 * - A bin has at most one schedule: every N days from next_due_on, optionally one collector.
 *   Staff set it for one bin, or for many at once by area or type.
 * - The daily command (createDue) makes one due inspection per schedule and date. It is safe to
 *   run twice: UNIQUE (schedule_id, due_on) and UNIQUE open_schedule_id (one due at a time).
 *   While the last one is still due, no new one is made: it is marked overdue instead.
 * - Completing saves a normal reading (SmartBinReadingService) and sets the next date from the
 *   completion day. "Needs repair" opens a problem report; "needs cleaning" suggests a cleaning
 *   job that staff can schedule with one click.
 */
class BinInspectionService
{
    public function __construct(
        private readonly SmartBinReadingService $readings,
        private readonly SmartBinProblemService $problems,
        private readonly SmartBinMaintenanceService $maintenance,
        private readonly BinFileStorage $files,
    ) {}

    public function today(): Carbon
    {
        return now(config('ecocycle.collection.timezone'))->startOfDay();
    }

    // ---------------------------------------------------------------- schedules

    /**
     * Sets (or replaces) the schedule of the chosen bins in one statement.
     *
     * @param  Builder<SmartBin>  $bins
     * @param  array{every_days: int, next_due_on: string, collector_id?: ?int, active?: ?bool}  $data
     * @return array{bins: int}
     */
    public function setSchedules(User $by, Builder $bins, array $data): array
    {
        $ids = $bins->pluck('id');
        $max = (int) config('ecocycle.bin_monitoring.inspection.bulk_limit');
        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['smart_bin_ids' => 'No bins match. Choose bins, an area or a type.']);
        }
        if ($ids->count() > $max) {
            throw ValidationException::withMessages(['smart_bin_ids' => "That is {$ids->count()} bins; set at most {$max} at once."]);
        }
        $now = now()->format('Y-m-d H:i:s');
        $rows = $ids->map(fn ($id) => [
            'smart_bin_id' => $id,
            'every_days' => (int) $data['every_days'],
            'next_due_on' => Carbon::parse($data['next_due_on'])->toDateString(),
            'collector_id' => $data['collector_id'] ?? null,
            'active' => (bool) ($data['active'] ?? true),
            'created_by' => $by->id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        DB::transaction(function () use ($rows, $ids) {
            DB::table('smart_bin_inspection_schedules')->upsert($rows, ['smart_bin_id'], ['every_days', 'next_due_on', 'collector_id', 'active', 'updated_at']);
            $broadcaster = app(SmartBinBroadcaster::class);
            $ids->each(fn ($id) => $broadcaster->touched((int) $id, 'inspection'));
        });

        return ['bins' => $ids->count()];
    }

    /** @param array{every_days?: int, next_due_on?: string, collector_id?: ?int, active?: bool} $data */
    public function updateSchedule(SmartBinInspectionSchedule $schedule, array $data): SmartBinInspectionSchedule
    {
        $schedule->fill(array_intersect_key($data, ['every_days' => true, 'collector_id' => true]));
        if (isset($data['next_due_on'])) {
            $schedule->next_due_on = Carbon::parse($data['next_due_on'])->toDateString();
        }
        if (array_key_exists('active', $data)) {
            $schedule->active = (bool) $data['active'];
        }
        $schedule->save();

        return $schedule;
    }

    // ---------------------------------------------------------------- daily command

    /** @return array{created: int, overdue: int} */
    public function createDue(?Carbon $today = null): array
    {
        $today = ($today ?? $this->today())->copy()->startOfDay();
        $created = 0;
        $overdue = 0;

        SmartBinInspectionSchedule::query()->where('active', true)->whereDate('next_due_on', '<=', $today->toDateString())
            ->whereHas('smartBin', fn ($q) => $q->whereIn('status', ['active', 'full']))
            ->chunkById(200, function ($schedules) use ($today, &$created, &$overdue) {
                $open = SmartBinInspection::query()->whereIn('open_schedule_id', $schedules->modelKeys())->get(['id', 'smart_bin_id', 'open_schedule_id', 'due_on', 'overdue_at'])->keyBy('open_schedule_id');
                $late = [];
                $rows = [];
                $now = now()->format('Y-m-d H:i:s');
                foreach ($schedules as $s) {
                    if ($due = $open->get($s->id)) {
                        if ($due->due_on->lt($today) && $due->overdue_at === null) {
                            $late[$due->id] = $due->smart_bin_id;
                        }

                        continue;
                    }
                    $rows[] = [
                        'smart_bin_id' => $s->smart_bin_id, 'schedule_id' => $s->id, 'open_schedule_id' => $s->id,
                        'due_on' => $s->next_due_on->toDateString(), 'status' => InspectionStatus::Due->value,
                        'cleaning_suggested' => false, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                $broadcaster = app(SmartBinBroadcaster::class);
                if ($late) {
                    $overdue += SmartBinInspection::query()->whereKey(array_keys($late))->update(['overdue_at' => $now, 'updated_at' => $now]);
                    // Live: collectors' lists and the dashboard show "Overdue" at once.
                    foreach (array_unique($late) as $binId) {
                        $broadcaster->touched((int) $binId, 'inspection');
                    }
                }
                if ($rows) {
                    $created += DB::table('smart_bin_inspections')->insertOrIgnore($rows);
                    foreach ($rows as $r) {
                        $broadcaster->touched($r['smart_bin_id'], 'inspection');
                    }
                }
                $broadcaster->flush();
            });

        return ['created' => $created, 'overdue' => $overdue];
    }

    // ---------------------------------------------------------------- inspections

    /** Due inspections a collector may do: theirs, or ones without a collector. @return Builder<SmartBinInspection> */
    public function forCollector(Collector $collector): Builder
    {
        return SmartBinInspection::query()->where('status', InspectionStatus::Due->value)
            ->whereHas('smartBin', fn ($q) => $q->whereIn('status', ['active', 'full', 'maintenance']))
            ->whereHas('schedule', fn ($q) => $q->where(fn ($c) => $c->whereNull('collector_id')->orWhere('collector_id', $collector->id)));
    }

    /**
     * @param  array{fill_percentage: int, checklist: array<string, string>, result: string, notes?: ?string}  $data
     */
    public function complete(SmartBinInspection $inspection, User $by, array $data, ?UploadedFile $photo = null): SmartBinInspection
    {
        $result = InspectionResult::from($data['result']);
        $checklist = $this->checklist($data['checklist'] ?? []);
        $path = $photo ? $this->files->store($photo, "smart-bins/{$inspection->smart_bin_id}/inspections") : null;

        try {
            return DB::transaction(function () use ($inspection, $by, $data, $result, $checklist, $path) {
                $inspection = $this->lockDue($inspection);
                $bin = SmartBin::query()->findOrFail($inspection->smart_bin_id);
                $reading = $this->readings->record($bin, $by, (int) $data['fill_percentage'], now(), 'Inspection')['reading'];

                $problemId = null;
                if ($result === InspectionResult::NeedsRepair) {
                    $failed = array_keys(array_filter($checklist, fn ($v) => $v === 'problem'));
                    $text = 'Inspection: '.($failed ? implode(', ', $failed).' need repair' : 'needs repair').'.'.(! empty($data['notes']) ? ' '.$data['notes'] : '');
                    $problemId = $this->problems->report($bin, $by, BinProblemType::Damaged, $text)['report']->id;
                }

                $inspection->fill(['notes' => $data['notes'] ?? null]);
                $inspection->forceFill([
                    'status' => InspectionStatus::Completed,
                    'open_schedule_id' => null,
                    'inspected_by' => $by->id,
                    'inspected_at' => now(),
                    'fill_percentage' => (int) $data['fill_percentage'],
                    'reading_id' => $reading->id,
                    'checklist' => $checklist,
                    'result' => $result,
                    'photo_path' => $path,
                    'problem_report_id' => $problemId,
                    'cleaning_suggested' => $result === InspectionResult::NeedsCleaning,
                ])->save();
                $this->advance($inspection);

                return $inspection;
            });
        } catch (\Throwable $e) {
            $this->files->delete($path);
            throw $e;
        }
    }

    public function skip(SmartBinInspection $inspection, User $by, string $reason): SmartBinInspection
    {
        return DB::transaction(function () use ($inspection, $by, $reason) {
            $inspection = $this->lockDue($inspection);
            $inspection->fill(['notes' => $reason]);
            $inspection->forceFill(['status' => InspectionStatus::Skipped, 'open_schedule_id' => null, 'inspected_by' => $by->id, 'inspected_at' => now()])->save();
            $this->advance($inspection);

            return $inspection;
        });
    }

    /** Staff accept a "needs cleaning" suggestion: a STEP 14 cleaning job. */
    public function scheduleCleaning(SmartBinInspection $inspection, User $by, array $data): SmartBinInspection
    {
        if (! $inspection->cleaning_suggested || $inspection->maintenance_record_id) {
            throw new ApiException($inspection->maintenance_record_id ? 'A cleaning job is already scheduled.' : 'This inspection did not suggest cleaning.', 409);
        }
        $bin = SmartBin::withTrashed()->findOrFail($inspection->smart_bin_id);
        $job = $this->maintenance->schedule($bin, $by, ['type' => 'cleaning'] + array_intersect_key($data, ['scheduled_for' => true, 'assigned_to' => true, 'notes' => true]));
        $inspection->forceFill(['maintenance_record_id' => $job->id])->save();

        return $inspection;
    }

    public function photoUrl(SmartBinInspection $inspection): ?string
    {
        return $this->files->link($inspection->photo_path);
    }

    // ---------------------------------------------------------------- helpers

    private function lockDue(SmartBinInspection $inspection): SmartBinInspection
    {
        $inspection = SmartBinInspection::query()->lockForUpdate()->findOrFail($inspection->id);
        if ($inspection->status !== InspectionStatus::Due) {
            throw new ApiException("This inspection is already {$inspection->status->value}.", 409);
        }

        return $inspection;
    }

    /** The next date counts from the day it was done (or skipped). */
    private function advance(SmartBinInspection $inspection): void
    {
        $schedule = $inspection->schedule_id ? SmartBinInspectionSchedule::query()->lockForUpdate()->find($inspection->schedule_id) : null;
        if ($schedule) {
            $schedule->next_due_on = $this->today()->addDays($schedule->every_days)->toDateString();
            $schedule->save();
        }
    }

    /** @param array<string, mixed> $raw @return array<string, string> */
    private function checklist(array $raw): array
    {
        $out = [];
        foreach (InspectionResult::CHECKLIST as $item) {
            $value = $raw[$item] ?? null;
            if (! in_array($value, ['ok', 'problem'], true)) {
                throw ValidationException::withMessages(["checklist.{$item}" => "Mark the {$item} as OK or a problem."]);
            }
            $out[$item] = $value;
        }

        return $out;
    }
}
