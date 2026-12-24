<?php

namespace App\Models;

use App\Enums\InspectionResult;
use App\Enums\InspectionStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One bin inspection (STEP 15): due on a date, then completed (with a real reading, a
 * checklist and a result) or skipped. Overdue = still due after its date. open_schedule_id is
 * the schedule id while due (UNIQUE), so a schedule never has two due at once.
 */
class SmartBinInspection extends Model
{
    use RecordsAudit;

    protected $fillable = ['notes'];

    protected static function booted(): void
    {
        static::saved(fn (self $m) => app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'inspection'));
    }

    protected function casts(): array
    {
        return [
            'status' => InspectionStatus::class,
            'result' => InspectionResult::class,
            'due_on' => 'date',
            'overdue_at' => 'datetime',
            'inspected_at' => 'datetime',
            'fill_percentage' => 'integer',
            'checklist' => 'array',
            'cleaning_suggested' => 'boolean',
        ];
    }

    public function isOverdue(?\DateTimeInterface $today = null): bool
    {
        $today = $today ? Carbon::instance($today) : now(config('ecocycle.collection.timezone'));

        return $this->status === InspectionStatus::Due && $this->due_on->lt($today->copy()->startOfDay());
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(SmartBinInspectionSchedule::class, 'schedule_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by')->withTrashed();
    }

    public function problemReport(): BelongsTo
    {
        return $this->belongsTo(SmartBinProblemReport::class, 'problem_report_id');
    }

    public function maintenanceRecord(): BelongsTo
    {
        return $this->belongsTo(SmartBinMaintenanceRecord::class, 'maintenance_record_id');
    }
}
