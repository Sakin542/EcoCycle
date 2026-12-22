<?php

namespace App\Models;

use App\Enums\LedgerDirection;
use App\Enums\RewardStatus;
use App\Enums\RewardType;
use Database\Factories\RewardFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One row of the points ledger. `transaction_type` is credit or debit; points
 * are always positive. A user's balance is approved credits minus approved debits.
 * Rows are created through RewardService, not mass assignment.
 */
class Reward extends Model
{
    /** @use HasFactory<RewardFactory> */
    use HasFactory;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'reward_type' => RewardType::class,
            'transaction_type' => LedgerDirection::class,
            'status' => RewardStatus::class,
            'points' => 'integer',
            'awarded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /** The redemption this debit paid for, if any. */
    public function redemption(): HasOne
    {
        return $this->hasOne(RewardRedemption::class);
    }

    /** @param Builder<Reward> $query */
    public function scopeApproved(Builder $query): void
    {
        $query->where('status', RewardStatus::Approved->value);
    }

    /** @param Builder<Reward> $query */
    public function scopeCredits(Builder $query): void
    {
        $query->where('transaction_type', LedgerDirection::Credit->value);
    }

    /** @param Builder<Reward> $query */
    public function scopeDebits(Builder $query): void
    {
        $query->where('transaction_type', LedgerDirection::Debit->value);
    }
}
