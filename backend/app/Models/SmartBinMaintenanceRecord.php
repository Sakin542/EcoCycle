<?php

namespace App\Models;

use App\Enums\BinMaintenanceType;
use App\Enums\MaintenanceStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A maintenance job on a bin (STEP 14). active_bin_id is the bin id while the job is in
 * progress (UNIQUE): one job in progress per bin. Status changes only through
 * SmartBinMaintenanceService.
 */
class SmartBinMaintenanceRecord extends Model
{
    use RecordsAudit;

    protected $fillable = ['type', 'scheduled_for', 'notes', 'cost'];

    protected static function booted(): void
    {
        // STEP 14: live updates on the `smart-bins` channel.
        static::saved(fn (self $m) => app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'maintenance'));
    }

    protected function casts(): array
    {
        return [
            'type' => BinMaintenanceType::class,
            'status' => MaintenanceStatus::class,
            'scheduled_for' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cost' => 'decimal:2',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function problemReport(): BelongsTo
    {
        return $this->belongsTo(SmartBinProblemReport::class, 'problem_report_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
