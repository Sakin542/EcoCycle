<?php

namespace App\Models;

use App\Enums\EstimateConfidence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How accurate an estimate was (STEP 15): what it said the level would be at the moment of the
 * next real reading, against that reading. error = actual − estimated, in percentage points.
 */
class SmartBinEstimateCheck extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'estimated_level' => 'integer',
            'actual_level' => 'integer',
            'error' => 'integer',
            'hours_ahead' => 'float',
            'confidence' => EstimateConfidence::class,
            'estimate_calculated_at' => 'datetime',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function reading(): BelongsTo
    {
        return $this->belongsTo(SmartBinReading::class, 'reading_id');
    }
}
