<?php

namespace App\Models;

use App\Enums\MaterialApproval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a center accepts (STEP 17): a whole waste category (waste_item_id NULL) or one item;
 * an item row with is_excluded removes it from an accepted category. UNIQUE (center, category,
 * item_key). Hazardous, e-waste and medical rows wait for an admin (approval_status).
 */
class RecyclingCenterMaterial extends Model
{
    protected $fillable = ['min_kg', 'max_kg', 'daily_limit_kg', 'condition_note'];

    protected function casts(): array
    {
        return [
            'is_excluded' => 'boolean',
            'active' => 'boolean',
            'min_kg' => 'float',
            'max_kg' => 'float',
            'daily_limit_kg' => 'float',
            'approval_status' => MaterialApproval::class,
            'approved_at' => 'datetime',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    /** Shown to residents as accepted. */
    public function isAccepted(): bool
    {
        return $this->active && ! $this->is_excluded && $this->approval_status === MaterialApproval::Approved;
    }
}
