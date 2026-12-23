<?php

namespace App\Models;

use App\Enums\SmartBinStatus;
use App\Events\SmartBinUpdated;
use Database\Factories\SmartBinFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/** A street or community bin. Holds the latest fill level people entered; history is in smart_bin_readings. */
class SmartBin extends Model
{
    /** @use HasFactory<SmartBinFactory> */
    use HasFactory, SoftDeletes;

    /** Fill level and last_reading_at come from readings, not mass assignment. */
    protected $fillable = [
        'bin_code',
        'waste_category_id',
        'address_id',
        'latitude',
        'longitude',
        'capacity',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'status' => SmartBinStatus::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'capacity' => 'decimal:2',
            'current_fill_percentage' => 'integer',
            'last_reading_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id');
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function readings(): HasMany
    {
        return $this->hasMany(SmartBinReading::class);
    }

    /** Bins at or above the given fill level (default 80%). @param Builder<SmartBin> $query */
    public function scopeNeedsEmptying(Builder $query, int $threshold = 80): void
    {
        $query->where('current_fill_percentage', '>=', $threshold);
    }

    /** Stores a fill-level reading and updates the bin's latest values. */
    public function recordReading(int $fillPercentage, ?\DateTimeInterface $at = null): SmartBinReading
    {
        $at ??= now();

        $reading = $this->readings()->create([
            'fill_percentage' => $fillPercentage,
            'recorded_at' => $at,
        ]);

        $this->forceFill([
            'current_fill_percentage' => $fillPercentage,
            'last_reading_at' => $at,
            'status' => $fillPercentage >= 100 ? SmartBinStatus::Full : ($this->status === SmartBinStatus::Full ? SmartBinStatus::Active : $this->status),
        ])->save();

        // Move the bin on every open recycling map (never fails the reading).
        DB::afterCommit(fn () => rescue(fn () => broadcast(new SmartBinUpdated($this))));

        return $reading;
    }
}
