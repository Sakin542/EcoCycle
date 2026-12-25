<?php

namespace App\Services\Marketplace;

use App\Enums\OrganizationMemberRole;
use App\Enums\OrganizationType;
use App\Enums\OrgVerificationStatus;
use App\Enums\PermissionSlug;
use App\Exceptions\ApiException;
use App\Models\Organization;
use App\Models\OrganizationVerification;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Services\Moderation\ModerationService;
use Illuminate\Support\Collection;

/**
 * STEP 20: who may do what. Checked in the backend for every action (a permission alone is not
 * enough to buy):
 * - posting, offering, chatting: marketplace.use (or reuse.use), an active account, not suspended;
 * - buying (buyer requests, offers on sell listings, accepting as buyer): a VALID recycler
 *   verification of an organization the user owns or administers, or a verified, active
 *   recycling center the user manages (Step 17, no second application);
 * - acting for an organization: its owner or admin only.
 */
class MarketplaceAccess
{
    public function __construct(private readonly ModerationService $moderation) {}

    public function assertCanPost(User $user, PermissionSlug $permission = PermissionSlug::MarketplaceUse): void
    {
        if (! $user->isActive() || ! $user->hasPermission($permission)) {
            throw ApiException::forbidden('You do not have access to this.');
        }
        if ($until = $this->moderation->suspendedUntil($user)) {
            throw ApiException::forbidden('Your marketplace and reuse board access is suspended until '.$until->setTimezone(config('ecocycle.marketplace.timezone'))->format('j M Y').'. You can still finish open orders.');
        }
    }

    public function canAct(User $user, Organization $org): bool
    {
        return $org->members()->where('users.id', $user->id)
            ->wherePivotIn('role', [OrganizationMemberRole::Owner->value, OrganizationMemberRole::Admin->value])->exists();
    }

    public function validVerification(Organization $org, ?OrganizationType $type = null): ?OrganizationVerification
    {
        return OrganizationVerification::query()->where('organization_id', $org->id)->where('status', OrgVerificationStatus::Approved->value)
            ->when($type, fn ($q) => $q->where('type', $type->value))
            ->where(fn ($q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', now(config('ecocycle.marketplace.timezone'))->toDateString()))
            ->latest('id')->first();
    }

    public function isVerified(Organization $org, OrganizationType $type): bool
    {
        return $org->status?->value === 'active' && $this->validVerification($org, $type) !== null;
    }

    /**
     * The identities a user can BUY as right now: verified recycler organizations they own or
     * administer, and verified active centers they manage.
     *
     * @return array{organizations: Collection<int, Organization>, centers: Collection<int, RecyclingCenter>}
     */
    public function buyerIdentities(User $user): array
    {
        $orgs = Organization::query()->where('organization_type', OrganizationType::Recycler->value)
            ->whereHas('members', fn ($q) => $q->where('users.id', $user->id)->whereIn('organization_users.role', [OrganizationMemberRole::Owner->value, OrganizationMemberRole::Admin->value]))
            ->get()->filter(fn (Organization $o) => $this->isVerified($o, OrganizationType::Recycler))->values();
        $centers = RecyclingCenter::query()->where('manager_id', $user->id)->publicVisible()->get();

        return ['organizations' => $orgs, 'centers' => $centers];
    }

    public function canBuy(User $user): bool
    {
        $ids = $this->buyerIdentities($user);

        return $ids['organizations']->isNotEmpty() || $ids['centers']->isNotEmpty();
    }

    /**
     * Resolves and checks the identity a user buys as (one organization or one center).
     *
     * @return array{organization_id: ?int, recycling_center_id: ?int}
     */
    public function assertBuyer(User $user, ?int $organizationId, ?int $centerId): array
    {
        $ids = $this->buyerIdentities($user);
        if ($organizationId) {
            abort_unless($ids['organizations']->contains('id', $organizationId), 403, 'Only a verified recycler can buy. Your verification is missing or has expired.');

            return ['organization_id' => $organizationId, 'recycling_center_id' => null];
        }
        if ($centerId) {
            abort_unless($ids['centers']->contains('id', $centerId), 403, 'Only a verified, active recycling center you manage can buy.');

            return ['organization_id' => null, 'recycling_center_id' => $centerId];
        }
        $first = $ids['organizations']->first();
        if ($first) {
            return ['organization_id' => $first->id, 'recycling_center_id' => null];
        }
        if ($c = $ids['centers']->first()) {
            return ['organization_id' => null, 'recycling_center_id' => $c->id];
        }
        throw ApiException::forbidden('Only verified recyclers and recycling centers can buy. Apply for verification first.');
    }
}
