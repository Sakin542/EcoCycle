<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The vision service's result for one report photo (STEP 08b). Written only by AnalyzeWasteReportImage. */
class WasteReportImageAnalysis extends Model
{
    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'top_predictions' => 'array',
            'detections' => 'array',
            'attempts' => 'integer',
            'analysed_at' => 'datetime',
        ];
    }

    public function image(): BelongsTo
    {
        return $this->belongsTo(WasteReportImage::class, 'waste_report_image_id');
    }
}
