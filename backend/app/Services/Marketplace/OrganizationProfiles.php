<?php

namespace App\Services\Marketplace;

use App\Enums\ListingKind;
use App\Enums\OrganizationMemberRole;
use App\Models\MarketplaceListing;
use App\Models\Organization;
use App\Models\OrganizationVerification;
use App\Models\User;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 20: a recycler's or NGO's public profile: the CALCULATED badge, materials, service area,
 * rating ("No ratings yet" when there are none, never 0) and active buyer requests. No phone or
 * email. Owners and admins of the organization also see their verification history.
 */
class OrganizationProfiles
{
    public function __construct(private readonly MarketplaceAccess $access, private readonly ListingPresenter $listings) {}

    /** @return array<string, mixed> */
    public function present(Organization $org, ?User $viewer = null): array
    {
        $type = $org->organization_type;
        $valid = $this->access->validVerification($org);
        $mine = $viewer && $this->access->canAct($viewer, $org);
        $materials = $valid?->materials ? WasteCategory::query()->whereKey($valid->materials)->orderBy('name')->pluck('name')->all() : [];

        return [
            'id' => $org->id,
            'name' => $org->name,
            'type' => $type?->value,
            'description' => $org->description,
            'verified' => $valid !== null && $org->status?->value === 'active',
            'badge' => $valid ? ($type?->value === 'ngo' ? 'Verified NGO' : 'Verified recycler') : null,
            'verified_until' => $valid?->expires_on?->toDateString(),
            'materials' => $materials,
            'service_area' => $valid?->service_area,
            'rating' => $this->rating($org),
            'buyer_requests' => MarketplaceListing::query()->where('organization_id', $org->id)->where('kind', ListingKind::Buy->value)->where('status', 'active')->whereNull('hidden_at')
                ->with(['photos', 'category:id,name,slug', 'item:id,name', 'organization:id,name,organization_type,status', 'user:id,name'])->latest('id')->limit(10)->get()
                ->map(fn ($l) => $this->listings->present($l, $viewer))->values(),
            'can_manage' => $mine,
            // Only for its owners and admins, to edit them; never shown on the public profile.
            'details' => $mine ? ['registration_number' => $org->registration_number, 'contact_person' => $org->contact_person, 'email' => $org->email, 'phone' => $org->phone] : null,
            'verifications' => $mine ? OrganizationVerification::query()->where('organization_id', $org->id)->latest('id')->get()
                ->map(fn (OrganizationVerification $v) => $this->verification($v))->values() : null,
        ];
    }

    /** @return array<string, mixed> */
    public function verification(OrganizationVerification $v): array
    {
        return [
            'id' => $v->id, 'type' => $v->type?->value, 'license_number' => $v->license_number, 'materials' => $v->materials, 'service_area' => $v->service_area,
            'status' => $v->status->value, 'status_label' => $v->status->label(), 'status_icon' => $v->status->icon(), 'reason' => $v->reason,
            'expires_on' => $v->expires_on?->toDateString(), 'documents' => count($v->documents ?? []), 'applied_at' => $v->created_at?->toIso8601String(),
            'reviewed_at' => $v->reviewed_at?->toIso8601String(),
        ];
    }

    /** "No ratings yet" until Part C's ratings exist; hidden ratings never count. @return array{average: ?float, count: int, label: string} */
    public function rating(Organization $org): array
    {
        if (! Schema::hasTable('marketplace_ratings')) {
            return ['average' => null, 'count' => 0, 'label' => 'No ratings yet'];
        }

        return app(RatingService::class)->summaryForOrganization($org);
    }

    /** Organizations the user owns or administers, with their verification. @return list<array<string, mixed>> */
    public function mine(User $user): array
    {
        return Organization::query()->whereHas('members', fn ($q) => $q->where('users.id', $user->id)
            ->whereIn('organization_users.role', [OrganizationMemberRole::Owner->value, OrganizationMemberRole::Admin->value]))
            ->orderBy('name')->get()->map(fn (Organization $o) => $this->present($o, $user))->all();
    }
}
