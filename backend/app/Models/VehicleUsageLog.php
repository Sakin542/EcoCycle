<?php

namespace App\Models;

use App\Enums\UsagePurpose;
use App\Models\Concerns\RecordsAudit;
use App\Services\VehicleBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A trip: who drove, when, and the odometer at both ends. The void fields are set by the server. Never deleted. */
class VehicleUsageLog extends Model
{
    use RecordsAudit;

    protected $fillable = ['started_at', 'ended_at', 'start_odometer_km', 'end_odometer_km', 'purpose', 'notes'];

    /** Live updates (STEP 12): every change is pushed to open vehicle pages. */
    protected static function booted(): void
    {
        static::saved(fn (VehicleUsageLog $m) => app(VehicleBroadcaster::class)->touched($m->vehicle_id, 'usage'));
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'start_odometer_km' => 'decimal:1',
            'end_odometer_km' => 'decimal:1',
            'purpose' => UsagePurpose::class,
            'voided_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** @param Builder<VehicleUsageLog> $query */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('voided_at');
    }
}
