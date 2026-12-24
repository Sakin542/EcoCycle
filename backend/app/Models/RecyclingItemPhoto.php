<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A photo of a submitted material (STEP 18), on the private disk. taken_by: resident | center. */
class RecyclingItemPhoto extends Model
{
    public const RESIDENT = 'resident';

    public const CENTER = 'center';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmissionItem::class, 'recycling_submission_item_id');
    }

    public function analysis(): HasOne
    {
        return $this->hasOne(RecyclingItemPhotoAnalysis::class);
    }
}
