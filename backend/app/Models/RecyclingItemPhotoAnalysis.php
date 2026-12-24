<?php

namespace App\Models;

use App\Enums\PhotoCheckResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the vision service said about one recycling photo (STEP 18, Part B): the photo check
 * (existing models: material only) and, only from a trained grading model, a grade suggestion.
 * Center staff and admins only; never shown to residents, never saved as the final grade.
 */
class RecyclingItemPhotoAnalysis extends Model
{
    public const PENDING = 'pending';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'top_predictions' => 'array',
            'detections' => 'array',
            'check_result' => PhotoCheckResult::class,
            'grade_confidence' => 'float',
            'grade_probabilities' => 'array',
            'analysed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(RecyclingItemPhoto::class, 'recycling_item_photo_id');
    }
}
