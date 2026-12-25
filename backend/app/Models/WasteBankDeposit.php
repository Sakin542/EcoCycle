<?php

namespace App\Models;

use App\Enums\DepositStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * STEP 19: the money a completed recycling submission earned: one per submission, made by
 * DepositService. Its lines are copies (kg, grade, price), so a later price change never alters
 * it. Nothing is mass assignable.
 */
class WasteBankDeposit extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'received_on' => 'date',
            'total_weight_kg' => 'decimal:2',
            'rejected_weight_kg' => 'decimal:2',
            'total_value' => 'decimal:2',
            'points' => 'integer',
            'status' => DepositStatus::class,
            'credited_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'missing_prices' => 'array',
        ];
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(WasteBank::class, 'waste_bank_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmission::class, 'recycling_submission_id');
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(WasteBankDepositItem::class)->orderBy('id');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(WasteBankCorrection::class)->orderBy('id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WasteBankTransaction::class, 'waste_bank_transaction_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
