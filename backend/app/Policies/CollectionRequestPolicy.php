<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\CollectionRequest;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Residents see and change only their own pickups; others' answer 404 (STEP 10). Staff use /admin routes. */
class CollectionRequestPolicy
{
    public function view(User $actor, CollectionRequest $request): Response
    {
        return $actor->id === $request->user_id || $actor->hasPermission(PermissionSlug::PickupsManage) ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $actor, CollectionRequest $request): Response
    {
        return $actor->id === $request->user_id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $actor, CollectionRequest $request): Response
    {
        return $this->update($actor, $request);
    }
}
