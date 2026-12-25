<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** STEP 19: one material line of a deposit, copied at the time it was paid. */
class WasteBankDepositItem extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'accepted_weight_kg' => 'decimal:2',
            'rejected_weight_kg' => 'decimal:2',
            'price_per_kg' => 'decimal:2',
            'value' => 'decimal:2',
            'points_basis' => 'decimal:4',
        ];
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(WasteBankDeposit::class, 'waste_bank_deposit_id');
    }

    public function submissionItem(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmissionItem::class, 'recycling_submission_item_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(MaterialPrice::class, 'material_price_id');
    }
}
