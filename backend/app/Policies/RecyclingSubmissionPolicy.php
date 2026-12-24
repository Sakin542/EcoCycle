<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\RecyclingCenter;
use App\Models\RecyclingSubmission;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Recycling submissions (STEP 18). A resident sees and changes only their own; a center manager
 * only submissions to their own centers; admins all. Anyone else gets 404, not 403.
 */
class RecyclingSubmissionPolicy
{
    /** The resident's own submission. */
    public function own(User $actor, RecyclingSubmission $s): Response
    {
        return $actor->hasPermission(PermissionSlug::RecyclingSubmit) && (int) $s->user_id === (int) $actor->id
            ? Response::allow() : Response::denyAsNotFound();
    }

    /** Center staff: the manager of the submission's center, or an admin. */
    public function handle(User $actor, RecyclingSubmission $s): Response
    {
        if ($actor->hasPermission(PermissionSlug::RecyclingCentersManage)) {
            return Response::allow();
        }
        $center = RecyclingCenter::query()->find($s->recycling_center_id);

        return $center && $actor->hasPermission(PermissionSlug::RecyclingCenterManageOwn) && (int) $center->manager_id === (int) $actor->id
            ? Response::allow() : Response::denyAsNotFound();
    }
}
