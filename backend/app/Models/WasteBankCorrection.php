<?php

namespace App\Models;

use App\Enums\CorrectionStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * STEP 19: the money and points difference after an admin corrected a weight or grade of a
 * deposited material (Step 18). Uses the deposit's original price. One ledger entry each.
 */
class WasteBankCorrection extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'value_change' => 'decimal:2',
            'points_change' => 'integer',
            'status' => CorrectionStatus::class,
            'decided_at' => 'datetime',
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

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WasteBankTransaction::class, 'waste_bank_transaction_id');
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }
}
