<?php

namespace App\Models;

use App\Enums\BankTransactionType;
use App\Enums\LedgerDirection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * One immutable waste-bank ledger entry. Corrections are new `reversal` or `adjustment` rows.
 * STEP 19: reference_type / reference_id point at the deposit, correction, redemption or
 * adjustment it belongs to (one entry of each type per record), reversed_transaction_id at the
 * entry a reversal undoes (once).
 */
class WasteBankTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'transaction_type',
        'direction',
        'amount',
        'balance_after',
        'collection_id',
        'description',
        'transacted_at',
    ];

    protected function casts(): array
    {
        return [
            'transaction_type' => BankTransactionType::class,
            'direction' => LedgerDirection::class,
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'transacted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries are immutable; post a reversal instead.'));
        static::deleting(fn () => throw new LogicException('Ledger entries cannot be deleted.'));
    }

    public function wasteBank(): BelongsTo
    {
        return $this->belongsTo(WasteBank::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /** The entry this reversal undoes. */
    public function reversed(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_transaction_id');
    }

    /** The reversal of this entry, if any. */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversed_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
