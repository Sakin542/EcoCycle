<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A photo attached to a waste report, stored on the private disk (see WasteReportImageService). */
class WasteReportImage extends Model
{
    /** Written only by WasteReportImageService. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class, 'waste_report_id');
    }

    public function analysis(): HasOne
    {
        return $this->hasOne(WasteReportImageAnalysis::class);
    }
}
