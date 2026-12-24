<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\RecyclingCenter;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Recycling centers (STEP 17). Admins (recycling-centers.manage) see and change every center. A
 * manager (recycling-center.manage-own) only their own: another center answers 404. Residents
 * see verified, active centers only (public fields).
 */
class RecyclingCenterPolicy
{
    public function viewPublic(User $actor, RecyclingCenter $center): Response
    {
        return $center->isPublic() ? Response::allow() : Response::denyAsNotFound();
    }

    public function manage(User $actor, RecyclingCenter $center): Response
    {
        if ($actor->hasPermission(PermissionSlug::RecyclingCentersManage)) {
            return Response::allow();
        }

        return $actor->hasPermission(PermissionSlug::RecyclingCenterManageOwn) && (int) $center->manager_id === (int) $actor->id && ! $center->trashed()
            ? Response::allow() : Response::denyAsNotFound();
    }
}
