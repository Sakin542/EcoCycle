<?php

namespace App\Models;

use App\Enums\EstimateConfidence;
use App\Enums\FillEstimateState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The latest fill estimate of a bin (STEP 15), one row per bin, written only by
 * FillEstimateService. An estimate is NEVER a reading: it never changes the level, status,
 * condition or overflow events, and every page shows it with the word "Estimated".
 */
class SmartBinFillEstimate extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'state' => FillEstimateState::class,
            'confidence' => EstimateConfidence::class,
            'estimated_level' => 'integer',
            'based_on_level' => 'integer',
            'rate_per_hour' => 'float',
            'based_on_reading_at' => 'datetime',
            'almost_full_at' => 'datetime',
            'full_at' => 'datetime',
            'calculated_at' => 'datetime',
            'periods_used' => 'integer',
            'readings_used' => 'integer',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }
}
