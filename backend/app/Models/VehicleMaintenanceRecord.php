<?php

namespace App\Models;

use App\Enums\MaintenanceStatus;
use App\Enums\MaintenanceType;
use App\Models\Concerns\RecordsAudit;
use App\Services\VehicleBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A service, repair or inspection. status and its timestamps are set by VehicleMaintenanceService. */
class VehicleMaintenanceRecord extends Model
{
    use RecordsAudit;

    protected $fillable = ['type', 'title', 'description', 'scheduled_for', 'odometer_km', 'workshop', 'next_due_on', 'next_due_km'];

    /** Live updates (STEP 12): every change is pushed to open vehicle pages. */
    protected static function booted(): void
    {
        static::saved(fn (VehicleMaintenanceRecord $m) => app(VehicleBroadcaster::class)->touched($m->vehicle_id, 'maintenance'));
    }

    protected function casts(): array
    {
        return [
            'type' => MaintenanceType::class,
            'status' => MaintenanceStatus::class,
            'scheduled_for' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'odometer_km' => 'decimal:1',
            'cost' => 'decimal:2',
            'next_due_on' => 'date',
            'next_due_km' => 'decimal:1',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
