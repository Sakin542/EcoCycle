<?php

namespace App\Models;

use App\Enums\RecordStatus;
use Database\Factories\WasteBankFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A resident's waste-bank account (BDT). The three balance columns are a cache
 * of waste_bank_transactions and change only through WasteBankService.
 */
class WasteBank extends Model
{
    /** @use HasFactory<WasteBankFactory> */
    use HasFactory;

    /** Nothing is mass assignable: balances and status change through WasteBankService. */
    protected $fillable = [];

    protected $attributes = [
        'current_balance' => '0.00',
        'held_balance' => '0.00',
        'total_deposited' => '0.00',
        'total_redeemed' => '0.00',
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'current_balance' => 'decimal:2',
            'held_balance' => 'decimal:2',
            'frozen_at' => 'datetime',
            'total_deposited' => 'decimal:2',
            'total_redeemed' => 'decimal:2',
            'status' => RecordStatus::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ledger rows, newest first. */
    public function transactions(): HasMany
    {
        return $this->hasMany(WasteBankTransaction::class)->latest('transacted_at')->latest('id');
    }

    /** STEP 19: deposits made from completed recycling submissions. */
    public function deposits(): HasMany
    {
        return $this->hasMany(WasteBankDeposit::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(WasteBankRedemption::class);
    }

    public function statements(): HasMany
    {
        return $this->hasMany(WasteBankStatement::class);
    }

    /** current_balance - held_balance, as a decimal string. */
    public function available(): string
    {
        return bcsub((string) $this->current_balance, (string) $this->held_balance, 2);
    }

    /** Frozen: still receives deposits and corrections, cannot pay out. */
    public function isFrozen(): bool
    {
        return $this->frozen_at !== null;
    }

    public function isActive(): bool
    {
        return $this->status === RecordStatus::Active;
    }
}
