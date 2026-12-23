<?php

namespace App\Models;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use Database\Factories\WasteItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A specific item within a category (PET bottle, newspaper, ...) with an optional guide price. */
class WasteItem extends Model
{
    /** @use HasFactory<WasteItemFactory> */
    use HasFactory, SoftDeletes;

    /** image_path and status change through WasteItemService. */
    protected $fillable = [
        'waste_category_id',
        'name',
        'slug',
        'description',
        'unit',
        'estimated_price',
        'is_recyclable',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'unit' => WasteUnit::class,
            'estimated_price' => 'decimal:2',
            'is_recyclable' => 'boolean',
            'status' => CatalogStatus::class,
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

    public function isActive(): bool
    {
        return $this->status === CatalogStatus::Active;
    }

    /** @param Builder<WasteItem> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', CatalogStatus::Active->value);
    }

    /** Visible to the public: active, in an active category that isn't archived. @param Builder<WasteItem> $query */
    public function scopePubliclyVisible(Builder $query): void
    {
        $query->active()->whereHas('category', fn ($q) => $q->active());
    }
}
