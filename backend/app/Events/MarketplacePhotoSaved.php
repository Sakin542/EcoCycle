<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * STEP 20: a marketplace or reuse photo was saved. Part D's optional photo check listens (only
 * when MARKETPLACE_PHOTO_CHECK is on); without it nothing happens.
 */
class MarketplacePhotoSaved
{
    use Dispatchable;

    public function __construct(public readonly string $kind, public readonly int $photoId) {}
}
