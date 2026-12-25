<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * STEP 19: a monthly waste bank statement. The PDF is on the private disk; only the owner and
 * permitted admins download it. Made once per account and month; never changed afterwards.
 */
class WasteBankStatement extends Model
{
    protected $fillable = [];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'total_in' => 'decimal:2',
            'total_out' => 'decimal:2',
            'closing_balance' => 'decimal:2',
            'held_at_end' => 'decimal:2',
            'entries' => 'integer',
            'points' => 'integer',
        ];
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(WasteBank::class, 'waste_bank_id');
    }
}
