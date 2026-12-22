<?php

namespace App\Models;

use App\Enums\WasteUnit;
use Database\Factories\WasteItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A specific item within a category (PET bottle, newspaper, ...) with a guide price. */
class WasteItem extends Model
{
    /** @use HasFactory<WasteItemFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'waste_category_id',
        'name',
        'description',
        'unit',
        'estimated_price',
        'is_recyclable',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'unit' => WasteUnit::class,
            'estimated_price' => 'decimal:2',
            'is_recyclable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id');
    }

    public function wasteTransactions(): HasMany
    {
        return $this->hasMany(WasteTransaction::class);
    }

    /** @param Builder<WasteItem> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
