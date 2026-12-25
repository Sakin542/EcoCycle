<?php

namespace App\Services\Marketplace;

use App\Models\ContentFlag;
use App\Models\MarketplaceListing;
use App\Models\OrganizationVerification;
use App\Services\LiveRecords;
use Closure;

/**
 * STEP 20: real-time marketplace pages. A listing change sends record.changed (marketplace, id) to
 * everyone on live.marketplace and to its owner; flags and verifications reach the staff pages.
 * Parts B and C add offers, orders, chats, disputes and reuse posts. Only { topic, id } travels.
 */
final class MarketplaceLive
{
    /** @param Closure(): LiveRecords $live */
    public static function register(Closure $live): void
    {
        MarketplaceListing::saved(fn (MarketplaceListing $l) => $live()->touched('marketplace', $l->id, [$l->user_id]));
        ContentFlag::saved(fn (ContentFlag $f) => $live()->touched('moderation', (int) $f->flaggable_id, [$f->owner_id]));
        OrganizationVerification::saved(fn (OrganizationVerification $v) => $live()->touched('moderation', $v->id, [$v->applied_by]));
    }
}
