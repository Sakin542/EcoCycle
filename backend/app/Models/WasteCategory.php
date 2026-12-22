<?php

namespace App\Models;

use App\Enums\WasteUnit;
use Database\Factories\WasteCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of waste (Plastic, Paper, ...). The spec's `recyclable` is
 * is_recyclable and its `status` is is_active.
 */
class WasteCategory extends Model
{
    /** @use HasFactory<WasteCategoryFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'icon',
        'unit',
        'is_recyclable',
        'is_biodegradable',
        'points_per_unit',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'unit' => WasteUnit::class,
            'is_recyclable' => 'boolean',
            'is_biodegradable' => 'boolean',
            'points_per_unit' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function wasteItems(): HasMany
    {
        return $this->hasMany(WasteItem::class);
    }

    public function wasteReports(): HasMany
    {
        return $this->hasMany(WasteReport::class);
    }

    public function smartBins(): HasMany
    {
        return $this->hasMany(SmartBin::class);
    }

    public function recyclingTransactions(): HasMany
    {
        return $this->hasMany(RecyclingTransaction::class);
    }

    public function wasteTransactions(): HasMany
    {
        return $this->hasMany(WasteTransaction::class);
    }

    /** @param Builder<WasteCategory> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param Builder<WasteCategory> $query */
    public function scopeRecyclable(Builder $query): void
    {
        $query->where('is_recyclable', true);
    }
}
