<?php

namespace App\Models;

use App\Enums\Biodegradability;
use App\Enums\CatalogStatus;
use App\Enums\Recyclability;
use App\Enums\WasteUnit;
use Database\Factories\WasteCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of waste (Organic, Plastic, ...). All descriptive content (recycling
 * info, disposal guidance, safety notice, icon) lives here, not in the frontend.
 * Archived = soft deleted: hidden everywhere public, kept for history.
 */
class WasteCategory extends Model
{
    /** @use HasFactory<WasteCategoryFactory> */
    use HasFactory, SoftDeletes;

    /** image_path and status change through WasteCategoryService, not mass assignment. */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'icon',
        'unit',
        'recyclable',
        'biodegradable',
        'recycling_info',
        'disposal_guidance',
        'safety_notice',
        'points_per_unit',
        'sort_order',
    ];

    protected $attributes = [
        'status' => 'active',
        'recyclable' => 'yes',
        'biodegradable' => 'no',
    ];

    protected function casts(): array
    {
        return [
            'unit' => WasteUnit::class,
            'recyclable' => Recyclability::class,
            'biodegradable' => Biodegradability::class,
            'status' => CatalogStatus::class,
            'points_per_unit' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function wasteItems(): HasMany
    {
        return $this->hasMany(WasteItem::class);
    }

    public function activeItems(): HasMany
    {
        return $this->wasteItems()->where('status', CatalogStatus::Active->value);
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

    public function isActive(): bool
    {
        return $this->status === CatalogStatus::Active;
    }

    /** @param Builder<WasteCategory> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', CatalogStatus::Active->value);
    }

    /** Recyclable in some way (yes, conditional or specialised). @param Builder<WasteCategory> $query */
    public function scopeRecyclable(Builder $query): void
    {
        $query->where('recyclable', '!=', Recyclability::No->value);
    }
}
