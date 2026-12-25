<?php

namespace App\Models;

use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * STEP 19: an admin credit, debit or reversal, with a reason. Above the limit it waits for a
 * second admin (never the requester, never the account owner).
 */
class WasteBankAdjustment extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'decided_at' => 'datetime'];
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(WasteBank::class, 'waste_bank_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(WasteBankTransaction::class, 'target_transaction_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WasteBankTransaction::class, 'waste_bank_transaction_id');
    }
}
