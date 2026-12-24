<?php

namespace App\Models;

use App\Enums\BinTaskPriority;
use App\Enums\BinTaskStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Emptying a smart bin (STEP 16). Not a collection_request (those belong to residents and use
 * their slot places). active_bin_id is the bin id while the task is active and is UNIQUE, so a
 * bin has one active task at most. Status, priority, people and times are set by
 * BinTaskService only.
 */
class SmartBinCollectionTask extends Model
{
    use RecordsAudit;

    protected $fillable = ['reason', 'notes'];

    protected static function booted(): void
    {
        static::saved(fn (self $t) => app(SmartBinBroadcaster::class)->touched($t->smart_bin_id, 'task'));
    }

    protected function casts(): array
    {
        return [
            'status' => BinTaskStatus::class,
            'priority' => BinTaskPriority::class,
            'created_automatically' => 'boolean',
            'due_at' => 'datetime',
            'planned_date' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'approved_at' => 'datetime',
            'level_before' => 'integer',
            'estimated_load_kg' => 'float',
            'collected_weight' => 'float',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(SmartBinAlert::class, 'alert_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function routeStop(): BelongsTo
    {
        return $this->belongsTo(CollectionRouteStop::class, 'route_stop_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }
}
