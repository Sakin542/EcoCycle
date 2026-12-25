<?php

namespace App\Models;

use App\Enums\ListingKind;
use App\Enums\ListingStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * STEP 20: a material for sale (kind sell) or a verified buyer's request (kind buy). The exact
 * place (latitude, longitude) is private: it is hidden from JSON and never sent in lists or
 * detail; only the area and a location rounded to about 1 km are. Status is not mass assignable.
 */
class MarketplaceListing extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    protected $hidden = ['latitude', 'longitude'];

    protected function casts(): array
    {
        return [
            'kind' => ListingKind::class,
            'status' => ListingStatus::class,
            'quantity_kg' => 'decimal:2',
            'remaining_kg' => 'decimal:2',
            'minimum_kg' => 'decimal:2',
            'price_per_kg' => 'decimal:2',
            'negotiable' => 'boolean',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'available_until' => 'date',
            'hidden_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    public function photos(): HasMany
    {
        return $this->hasMany(MarketplaceListingPhoto::class)->orderBy('position')->orderBy('id');
    }

    /** Visible to others: active and not hidden by reports. */
    public function isPublic(): bool
    {
        return $this->status === ListingStatus::Active && $this->hidden_at === null;
    }
}
