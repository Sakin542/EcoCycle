<?php

namespace App\Services\Marketplace;

use App\Enums\OrganizationType;
use App\Models\MarketplaceListing;
use App\Models\User;

/**
 * STEP 20: how a listing leaves the API. Never the exact place, a phone number or an email address:
 * only the area and a point rounded to about 1 km, the seller's first name and a CALCULATED badge.
 */
class ListingPresenter
{
    public function __construct(private readonly ListingService $listings, private readonly MarketplaceAccess $access) {}

    /** @return array<string, mixed> */
    public function present(MarketplaceListing $l, ?User $viewer = null, bool $detail = false): array
    {
        $point = $this->listings->publicPoint($l);
        $own = $viewer && (int) $viewer->id === (int) $l->user_id;
        $row = [
            'id' => $l->id,
            'code' => $l->code,
            'kind' => $l->kind->value,
            'kind_label' => $l->kind->label(),
            'title' => $l->title,
            'category' => $l->category ? ['id' => $l->category->id, 'name' => $l->category->name, 'slug' => $l->category->slug] : null,
            'item' => $l->item ? ['id' => $l->item->id, 'name' => $l->item->name] : null,
            'expected_grade' => $l->expected_grade,
            'grade_note' => $l->expected_grade ? "Seller's estimate, not an official grade" : null,
            'quantity_kg' => (string) $l->quantity_kg,
            'remaining_kg' => (string) $l->remaining_kg,
            'minimum_kg' => $l->minimum_kg !== null ? (string) $l->minimum_kg : null,
            'price_per_kg' => $l->price_per_kg !== null ? (string) $l->price_per_kg : null,
            'open_to_offers' => $l->price_per_kg === null,
            'negotiable' => (bool) $l->negotiable,
            'location' => [
                'division' => $l->division, 'district' => $l->district, 'upazila' => $l->upazila, 'area' => $l->area,
                'approx' => $point ? ['lat' => $point[0], 'lng' => $point[1], 'note' => 'Rounded to about 1 km'] : null,
            ],
            'distance_km' => $l->getAttributes()['distance_km'] ?? null,
            'available_until' => $l->available_until?->toDateString(),
            'status' => $l->status->value,
            'status_label' => $l->status->label(),
            'status_icon' => $l->status->icon(),
            'hidden' => $l->hidden_at !== null,
            'photos' => $l->relationLoaded('photos') ? $this->listings->photoLinks($l) : [],
            'party' => $this->party($l),
            'is_own' => $own,
            'published_at' => $l->published_at?->toIso8601String(),
        ];
        if ($detail) {
            $row['description'] = $l->description;
            $row['reference_price'] = $this->listings->referencePrice((int) $l->waste_category_id, $l->waste_item_id ? (int) $l->waste_item_id : null, $l->expected_grade);
            $row['price_warning'] = $this->listings->priceWarning($l);
            if ($own) {
                $row['renewals'] = $l->renewals;
                $row['status_reason'] = $l->status_reason;
            }
        }

        return $row;
    }

    /** The other side as people see it: first name, organization or center, and the calculated badge. @return array<string, mixed> */
    public function party(MarketplaceListing $l): array
    {
        $org = $l->relationLoaded('organization') ? $l->organization : null;
        $center = $l->relationLoaded('center') ? $l->center : null;
        $verified = ($org && $this->access->isVerified($org, $org->organization_type ?? OrganizationType::Recycler)) || ($center && $center->isPublic());

        return [
            'user_id' => (int) $l->user_id, // for blocking; never a phone or email
            'first_name' => $l->relationLoaded('user') && $l->user ? (strtok((string) $l->user->name, ' ') ?: 'Member') : 'Member',
            'organization' => $org ? ['id' => $org->id, 'name' => $org->name, 'type' => $org->organization_type?->value] : null,
            'center' => $center ? ['id' => $center->id, 'name' => $center->name] : null,
            'verified' => $verified,
            'badge' => $verified ? ($center ? 'Verified recycling center' : 'Verified recycler') : null,
        ];
    }
}
