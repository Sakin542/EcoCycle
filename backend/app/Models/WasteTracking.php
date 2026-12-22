<?php

namespace App\Models;

use App\Enums\TrackingStatus;
use Database\Factories\WasteTrackingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A checkpoint on a collection's journey (table: waste_tracking). */
class WasteTracking extends Model
{
    /** @use HasFactory<WasteTrackingFactory> */
    use HasFactory;

    protected $table = 'waste_tracking';

    protected $fillable = [
        'collection_id',
        'status',
        'latitude',
        'longitude',
        'location_description',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => TrackingStatus::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'recorded_at' => 'datetime',
        ];
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }
}
