<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\CollectionRoute;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Collection routes (STEP 13). Staff with routes.manage see every route; a collector sees and
 * works only routes assigned to them (a draft is not theirs yet). Everyone else gets 404, so
 * other routes are not even confirmed to exist.
 */
class CollectionRoutePolicy
{
    public function view(User $actor, CollectionRoute $route): Response
    {
        if ($actor->hasPermission(PermissionSlug::RoutesManage)) {
            return Response::allow();
        }

        return $this->isMine($actor, $route) ? Response::allow() : Response::denyAsNotFound();
    }

    /** Start, stop buttons, position, finish: the assigned collector with collections.update-status. */
    public function work(User $actor, CollectionRoute $route): Response
    {
        if (! $this->isMine($actor, $route)) {
            return Response::denyAsNotFound();
        }

        return $actor->hasPermission(PermissionSlug::CollectionsUpdateStatus) ? Response::allow() : Response::deny('You are not allowed to update collections.');
    }

    private function isMine(User $actor, CollectionRoute $route): bool
    {
        if (! $actor->isActive() || $route->collector_id === null || $route->status?->value === 'draft') {
            return false;
        }
        $collectorId = $actor->relationLoaded('collector') ? $actor->collector?->id : $actor->collector()->value('id');

        return $collectorId !== null && $collectorId === $route->collector_id && $actor->hasPermission(PermissionSlug::RoutesViewAssigned);
    }
}
