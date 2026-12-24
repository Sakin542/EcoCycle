<?php

namespace App\Models;

use App\Enums\WasteTransactionType;
use App\Enums\WasteUnit;
use Database\Factories\WasteTransactionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A quantity of waste attributed to a user, by category; feeds impact statistics. */
class WasteTransaction extends Model
{
    /** @use HasFactory<WasteTransactionFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'waste_category_id',
        'waste_item_id',
        'collection_id',
        'quantity',
        'unit',
        'transaction_type',
        'transaction_date',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'unit' => WasteUnit::class,
            'transaction_type' => WasteTransactionType::class,
            'transaction_date' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    /** STEP 18: the submitted material this ledger row belongs to. */
    public function submissionItem(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmissionItem::class, 'recycling_submission_item_id');
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /** @param Builder<WasteTransaction> $query */
    public function scopeForUser(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }
}
