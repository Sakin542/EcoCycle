<?php

namespace App\Services\SmartBins;

use App\Enums\BinMaintenanceType;
use App\Enums\BinProblemStatus;
use App\Enums\MaintenanceStatus;
use App\Enums\SmartBinStatus;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinMaintenanceRecord;
use App\Models\SmartBinProblemReport;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bin maintenance jobs (STEP 14): scheduled → in progress → completed, or cancelled.
 *
 * - Starting a job sets the bin to "maintenance" (so it never needs emptying); only one job per
 *   bin is in progress (active_bin_id is UNIQUE); an inactive bin must be activated first.
 * - Completing or cancelling a running job puts the bin back to active, or full at 100 %.
 * - A job made from a problem report moves the report to in progress; completing the job
 *   resolves it, cancelling sends it back to open.
 */
class SmartBinMaintenanceService
{
    /** @param array{type: string, scheduled_for?: ?string, assigned_to?: ?int, notes?: ?string, cost?: ?float} $data */
    public function schedule(SmartBin $bin, User $by, array $data, ?SmartBinProblemReport $report = null): SmartBinMaintenanceRecord
    {
        if ($bin->trashed()) {
            throw new ApiException('This bin is archived.', 409);
        }

        return DB::transaction(function () use ($bin, $by, $data, $report) {
            $record = new SmartBinMaintenanceRecord([
                'type' => BinMaintenanceType::from($data['type']),
                'scheduled_for' => $data['scheduled_for'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            $record->forceFill([
                'smart_bin_id' => $bin->id,
                'problem_report_id' => $report?->id,
                'status' => MaintenanceStatus::Scheduled,
                'assigned_to' => $data['assigned_to'] ?? null,
                'created_by' => $by->id,
            ])->save();
            if ($report && $report->status === BinProblemStatus::Open) {
                $report->forceFill(['status' => BinProblemStatus::InProgress])->save();
            }

            return $record;
        });
    }

    public function start(SmartBinMaintenanceRecord $record): SmartBinMaintenanceRecord
    {
        try {
            return DB::transaction(function () use ($record) {
                $bin = SmartBin::query()->lockForUpdate()->findOrFail($record->smart_bin_id);
                $record = SmartBinMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
                if ($record->status !== MaintenanceStatus::Scheduled) {
                    throw new ApiException("This job is {$record->status->value} and can't be started.", 409);
                }
                if ($bin->status === SmartBinStatus::Inactive) {
                    throw ValidationException::withMessages(['status' => 'This bin is inactive. Activate it before starting maintenance.']);
                }
                if (SmartBinMaintenanceRecord::query()->where('active_bin_id', $bin->id)->exists()) {
                    throw ValidationException::withMessages(['status' => 'Another maintenance job is already in progress on this bin.']);
                }
                $record->forceFill(['status' => MaintenanceStatus::InProgress, 'started_at' => now(), 'active_bin_id' => $bin->id])->save();
                $bin->status = SmartBinStatus::Maintenance;
                $bin->save();

                return $record;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['status' => 'Another maintenance job is already in progress on this bin.']);
        }
    }

    /** @param array{cost?: ?float, notes?: ?string} $data */
    public function complete(SmartBinMaintenanceRecord $record, User $by, array $data = []): SmartBinMaintenanceRecord
    {
        return DB::transaction(function () use ($record, $by, $data) {
            $bin = SmartBin::withTrashed()->lockForUpdate()->findOrFail($record->smart_bin_id);
            $record = SmartBinMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
            if ($record->status !== MaintenanceStatus::InProgress) {
                throw new ApiException('Only a job in progress can be completed. Start it first.', 409);
            }
            $record->forceFill([
                'status' => MaintenanceStatus::Completed, 'completed_at' => now(), 'active_bin_id' => null,
                'cost' => array_key_exists('cost', $data) ? $data['cost'] : $record->cost,
                'notes' => $data['notes'] ?? $record->notes,
            ])->save();
            $this->backInService($bin);

            if ($record->problem_report_id && ($report = SmartBinProblemReport::query()->lockForUpdate()->find($record->problem_report_id)) && $report->status->isOpen()) {
                $report->forceFill([
                    'status' => BinProblemStatus::Resolved, 'open_key' => null, 'resolved_by' => $by->id, 'resolved_at' => now(),
                    'resolution_note' => "Fixed by maintenance job #{$record->id}.",
                ])->save();
            }

            return $record;
        });
    }

    public function cancel(SmartBinMaintenanceRecord $record, ?string $reason = null): SmartBinMaintenanceRecord
    {
        return DB::transaction(function () use ($record, $reason) {
            $bin = SmartBin::withTrashed()->lockForUpdate()->findOrFail($record->smart_bin_id);
            $record = SmartBinMaintenanceRecord::query()->lockForUpdate()->findOrFail($record->id);
            if (! in_array($record->status, [MaintenanceStatus::Scheduled, MaintenanceStatus::InProgress], true)) {
                throw new ApiException("This job is {$record->status->value} and can't be cancelled.", 409);
            }
            $wasRunning = $record->status === MaintenanceStatus::InProgress;
            $record->forceFill([
                'status' => MaintenanceStatus::Cancelled, 'cancelled_at' => now(), 'active_bin_id' => null,
                'notes' => trim(($record->notes ? $record->notes.' · ' : '').($reason ? "Cancelled: {$reason}" : 'Cancelled')),
            ])->save();
            if ($wasRunning) {
                $this->backInService($bin);
            }
            if ($record->problem_report_id) {
                SmartBinProblemReport::query()->whereKey($record->problem_report_id)->where('status', BinProblemStatus::InProgress->value)
                    ->get()->each(fn ($r) => $r->forceFill(['status' => BinProblemStatus::Open])->save());
            }

            return $record;
        });
    }

    /** After maintenance: active, or full when the last level is 100 %. */
    private function backInService(SmartBin $bin): void
    {
        if ($bin->status === SmartBinStatus::Maintenance) {
            $bin->status = $bin->last_reading_at && $bin->current_fill_percentage >= 100 ? SmartBinStatus::Full : SmartBinStatus::Active;
            $bin->save();
        }
    }
}
