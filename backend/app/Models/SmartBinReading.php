<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fill-level reading of a smart bin. Append-only (no updated_at). */
class SmartBinReading extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'fill_percentage',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'fill_percentage' => 'integer',
            'recorded_at' => 'datetime',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class);
    }
}
