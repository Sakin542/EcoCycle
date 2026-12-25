<?php

namespace App\Models;

use App\Enums\WasteBankRedemptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** STEP 19: one status change of a payout request. Never changed or deleted. */
class WasteBankRedemptionHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['old_status' => WasteBankRedemptionStatus::class, 'new_status' => WasteBankRedemptionStatus::class];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payout history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Payout history cannot be deleted.'));
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
