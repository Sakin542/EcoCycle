<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * A collection run (STEP 10): only the collector it is assigned to may update its progress
 * (needs collections.update-status). Other collectors get 404.
 */
class CollectionPolicy
{
    public function view(User $actor, Collection $run): Response
    {
        if ($actor->hasPermission(PermissionSlug::PickupsManage)) {
            return Response::allow();
        }

        return $this->isMine($actor, $run) ? Response::allow() : Response::denyAsNotFound();
    }

    public function updateProgress(User $actor, Collection $run): Response
    {
        if (! $this->isMine($actor, $run)) {
            return Response::denyAsNotFound();
        }

        return $actor->hasPermission(PermissionSlug::CollectionsUpdateStatus) ? Response::allow() : Response::deny('You are not allowed to update collections.');
    }

    private function isMine(User $actor, Collection $run): bool
    {
        $collectorId = $actor->relationLoaded('collector') ? $actor->collector?->id : $actor->collector()->value('id');

        return $collectorId !== null && $collectorId === $run->collector_id && $actor->isActive();
    }
}
