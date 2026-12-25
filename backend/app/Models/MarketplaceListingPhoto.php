<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** STEP 20: one cleaned, privately stored listing photo. */
class MarketplaceListingPhoto extends Model
{
    protected $fillable = [];

    protected $hidden = ['path', 'phash'];

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }
}
