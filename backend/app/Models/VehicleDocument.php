<?php

namespace App\Models;

use App\Enums\VehicleDocumentType;
use App\Models\Concerns\RecordsAudit;
use App\Services\VehicleBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A registration, insurance, fitness or tax-token paper. A renewal is a new row and the old
 * one points at it (renewed_by_id), so the history stays. expires_on NULL = never expires.
 */
class VehicleDocument extends Model
{
    use RecordsAudit;

    protected $fillable = ['type', 'document_number', 'issuer', 'starts_on', 'expires_on', 'cost'];

    /** Live updates (STEP 12): every change is pushed to open vehicle pages. */
    protected static function booted(): void
    {
        static::saved(fn (VehicleDocument $m) => app(VehicleBroadcaster::class)->touched($m->vehicle_id, 'documents'));
    }

    protected function casts(): array
    {
        return [
            'type' => VehicleDocumentType::class,
            'starts_on' => 'date',
            'expires_on' => 'date',
            'cost' => 'decimal:2',
            'archived_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function renewedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_by_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** Not archived and not replaced by a renewal. @param Builder<VehicleDocument> $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('archived_at')->whereNull('renewed_by_id');
    }
}
