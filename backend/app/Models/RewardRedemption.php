<?php

namespace App\Models;

use App\Enums\RedemptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to spend points. The points leave the balance through its debit `reward`. */
class RewardRedemption extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'status' => RedemptionStatus::class,
            'points' => 'integer',
            'requested_at' => 'datetime',
            'fulfilled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The debit ledger row for this redemption. */
    public function reward(): BelongsTo
    {
        return $this->belongsTo(Reward::class);
    }
}
