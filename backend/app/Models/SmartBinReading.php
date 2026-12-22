<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One sensor report from a smart bin. Append-only (no updated_at). */
class SmartBinReading extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'fill_percentage',
        'battery_level',
        'temperature',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'fill_percentage' => 'integer',
            'battery_level' => 'integer',
            'temperature' => 'decimal:2',
            'recorded_at' => 'datetime',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class);
    }
}
