<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\Address;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Owners manage their own addresses. Staff with users.view (Admin, Super Admin)
 * may look at any address, for example to resolve a pickup, but never change it.
 * Denials for other people's addresses answer 404 so ids can't be probed.
 */
class AddressPolicy
{
    public function view(User $actor, Address $address): Response
    {
        return $actor->id === $address->user_id || $actor->hasPermission(PermissionSlug::UsersView)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $actor, Address $address): Response
    {
        return $this->ownerOnly($actor, $address);
    }

    public function delete(User $actor, Address $address): Response
    {
        return $this->ownerOnly($actor, $address);
    }

    public function setDefault(User $actor, Address $address): Response
    {
        return $this->ownerOnly($actor, $address);
    }

    private function ownerOnly(User $actor, Address $address): Response
    {
        if ($actor->id === $address->user_id) {
            return Response::allow();
        }

        // Staff who may view it learn it exists but can't change it; others get 404.
        return $actor->hasPermission(PermissionSlug::UsersView)
            ? Response::deny('Only the owner can change this address.')
            : Response::denyAsNotFound();
    }
}
