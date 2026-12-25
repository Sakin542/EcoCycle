<?php

namespace App\Models;

use App\Enums\RedemptionMethod;
use App\Enums\WasteBankRedemptionStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * STEP 19: a payout request from a resident's waste bank. receiver_details (wallet or bank
 * account) is encrypted and HIDDEN: it never appears in JSON, the audit log (RecordsAudit skips
 * hidden attributes), notifications, exports or lists. Only the cash code's hash is stored.
 * Nothing is mass assignable; RedemptionService changes it.
 */
class WasteBankRedemption extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected $hidden = ['receiver_details', 'cash_code_hash'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'method' => RedemptionMethod::class,
            'status' => WasteBankRedemptionStatus::class,
            'receiver_details' => 'encrypted:array',
            'requested_on' => 'date',
            'cash_code_expires_at' => 'datetime',
            'cash_code_tries' => 'integer',
            'cash_code_locked_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(WasteBank::class, 'waste_bank_id');
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function histories(): HasMany
    {
        return $this->hasMany(WasteBankRedemptionHistory::class)->orderBy('id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by')->withTrashed();
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(WasteBankTransaction::class, 'waste_bank_transaction_id');
    }
}
