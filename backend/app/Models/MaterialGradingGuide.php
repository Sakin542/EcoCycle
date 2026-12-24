<?php

namespace App\Models;

use App\Enums\MaterialGrade;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a grade means for one material (STEP 18): a whole category (waste_item_id NULL) or one
 * item. Shown beside the grade buttons at the center and to residents before they submit.
 */
class MaterialGradingGuide extends Model
{
    protected $fillable = ['description', 'active'];

    protected function casts(): array
    {
        return [
            'grade' => MaterialGrade::class,
            'active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }
}
