<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\CleanupAssignment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Cleanup jobs (STEP 09). Staff with cleanups.manage see and manage every job; a
 * collector sees and works only the job currently assigned to them. Anyone else gets
 * 404, so job ids can't be probed. Evidence photos follow the same rules.
 */
class CleanupAssignmentPolicy
{
    public function view(User $actor, CleanupAssignment $assignment): Response
    {
        return $this->manage($actor) || $this->isCurrentCollector($actor, $assignment) ? Response::allow() : Response::denyAsNotFound();
    }

    /** Start the work and hand it in: the assigned collector only. */
    public function work(User $actor, CleanupAssignment $assignment): Response
    {
        if ($this->isCurrentCollector($actor, $assignment)) {
            return Response::allow();
        }

        return $this->manage($actor)
            ? Response::deny('Only the assigned collector can do this.')
            : Response::denyAsNotFound();
    }

    /** Change status: the assigned collector (to start) or staff (schedule, cancel). */
    public function updateStatus(User $actor, CleanupAssignment $assignment): Response
    {
        return $this->view($actor, $assignment);
    }

    /** Upload or withdraw photos: the assigned collector (needs evidence.upload) or staff. */
    public function uploadEvidence(User $actor, CleanupAssignment $assignment): Response
    {
        if ($this->manage($actor)) {
            return Response::allow();
        }
        if (! $this->isCurrentCollector($actor, $assignment)) {
            return Response::denyAsNotFound();
        }

        return $actor->hasPermission(PermissionSlug::EvidenceUpload) ? Response::allow() : Response::deny('You are not allowed to upload cleanup evidence.');
    }

    public function manage(User $actor): bool
    {
        return $actor->hasPermission(PermissionSlug::CleanupsManage);
    }

    private function isCurrentCollector(User $actor, CleanupAssignment $assignment): bool
    {
        return $assignment->isAssignedTo($actor)
            && $assignment->status->isActive()
            && $actor->isActive()
            && $actor->hasPermission(PermissionSlug::WasteReportsHandle);
    }
}
