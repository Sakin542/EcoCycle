<?php

namespace App\Services\SmartBins;

use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Events\BinProblemReported;
use App\Exceptions\ApiException;
use App\Models\SmartBin;
use App\Models\SmartBinProblemReport;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Problem reports on bins (STEP 14), by staff and collectors.
 *
 * - The same open problem (bin + type) is not created twice: the existing report is returned
 *   (`created: false`). open_key is UNIQUE, so this holds even for two reports at once.
 * - "Overflowing" also opens a reported overflow event on the bin.
 * - BinProblemReported fires for each new report, after it is saved (alerts: STEP 16).
 * - Staff move a report to in progress, resolve or reject it, or turn it into a maintenance job.
 */
class SmartBinProblemService
{
    public function __construct(
        private readonly BinFileStorage $files,
        private readonly SmartBinReadingService $readings,
        private readonly SmartBinMaintenanceService $maintenance,
    ) {}

    /** @return array{report: SmartBinProblemReport, created: bool} */
    public function report(SmartBin $bin, User $by, BinProblemType $type, ?string $description, ?UploadedFile $photo = null): array
    {
        if ($bin->trashed()) {
            throw new ApiException('This bin is archived.', 409);
        }
        $key = SmartBinProblemReport::openKey($bin->id, $type);
        if ($existing = SmartBinProblemReport::query()->where('open_key', $key)->first()) {
            return ['report' => $existing, 'created' => false];
        }

        $path = $photo ? $this->files->store($photo, "smart-bins/{$bin->id}/problems") : null;
        try {
            $report = DB::transaction(function () use ($bin, $by, $type, $description, $path, $key) {
                $report = new SmartBinProblemReport(['type' => $type, 'description' => $description ?: null]);
                $report->forceFill([
                    'smart_bin_id' => $bin->id, 'reported_by' => $by->id, 'photo_path' => $path,
                    'status' => BinProblemStatus::Open, 'open_key' => $key,
                ])->save();

                return $report;
            });
        } catch (UniqueConstraintViolationException) {
            // Someone reported the same problem a moment earlier.
            $this->files->delete($path);

            return ['report' => SmartBinProblemReport::query()->where('open_key', $key)->firstOrFail(), 'created' => false];
        }

        if ($type === BinProblemType::Overflowing) {
            $this->readings->reportOverflow($bin, $by, $description ?: 'Reported overflowing.');
        }
        BinProblemReported::dispatch($report);

        return ['report' => $report, 'created' => true];
    }

    /** Staff: in progress, resolved or rejected (a note is needed to resolve or reject). */
    public function setStatus(SmartBinProblemReport $report, User $by, BinProblemStatus $status, ?string $note): SmartBinProblemReport
    {
        if ($status === BinProblemStatus::Open) {
            throw ValidationException::withMessages(['status' => 'Choose in progress, resolved or rejected.']);
        }
        if (in_array($status, [BinProblemStatus::Resolved, BinProblemStatus::Rejected], true) && blank($note)) {
            throw ValidationException::withMessages(['resolution_note' => 'Say what was done, or why the report is rejected.']);
        }

        return DB::transaction(function () use ($report, $by, $status, $note) {
            $report = SmartBinProblemReport::query()->lockForUpdate()->findOrFail($report->id);
            if (! $report->status->isOpen()) {
                throw new ApiException("This report is already {$report->status->value}.", 409);
            }
            $closed = ! $status->isOpen();
            $report->forceFill([
                'status' => $status,
                'open_key' => $closed ? null : $report->open_key,
                'resolved_by' => $closed ? $by->id : null,
                'resolved_at' => $closed ? now() : null,
                'resolution_note' => $note ?: $report->resolution_note,
            ])->save();

            return $report;
        });
    }

    /** Turns an open report into a maintenance job; finishing the job resolves the report. */
    public function toMaintenance(SmartBinProblemReport $report, User $by, array $data): SmartBinProblemReport
    {
        if (! $report->status->isOpen()) {
            throw new ApiException("This report is already {$report->status->value}.", 409);
        }
        if ($report->maintenance()->whereIn('status', ['scheduled', 'in_progress'])->exists()) {
            throw new ApiException('A maintenance job already exists for this report.', 409);
        }
        $bin = SmartBin::withTrashed()->findOrFail($report->smart_bin_id);
        $this->maintenance->schedule($bin, $by, $data, $report);

        return $report->refresh();
    }

    public function photoUrl(SmartBinProblemReport $report): ?string
    {
        return $this->files->link($report->photo_path);
    }
}
