<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Enums\SmartBinStatus;
use App\Models\SmartBin;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Smart bins (STEP 14). Staff with smart-bins.manage see and change every bin. A collector
 * (smart-bins.update-level) sees bins in use, records levels, marks them emptied and reports
 * problems; archived and inactive bins answer 404 for them.
 *
 * STEP 15: residents (smart-bins.report) see public bins in use (not household bins) with public
 * fields only, and report them. Anything else answers 404.
 */
class SmartBinPolicy
{
    public function view(User $actor, SmartBin $bin): Response
    {
        if ($actor->hasPermission(PermissionSlug::SmartBinsManage)) {
            return Response::allow();
        }

        return $actor->hasPermission(PermissionSlug::SmartBinsUpdateLevel) && ! $bin->trashed() && $bin->status !== SmartBinStatus::Inactive
            ? Response::allow() : Response::denyAsNotFound();
    }

    /** Add a level, mark emptied, report a problem. */
    public function updateLevel(User $actor, SmartBin $bin): Response
    {
        return $this->view($actor, $bin)->allowed() && ($actor->hasPermission(PermissionSlug::SmartBinsUpdateLevel) || $actor->hasPermission(PermissionSlug::SmartBinsManage))
            ? Response::allow() : Response::denyAsNotFound();
    }

    /** STEP 15: a resident opening or reporting a public bin. */
    public function viewPublic(User $actor, SmartBin $bin): Response
    {
        return $actor->hasPermission(PermissionSlug::SmartBinsReport) && ! $bin->trashed()
            && $bin->status?->inService() && $bin->bin_type?->value !== 'household'
            ? Response::allow() : Response::denyAsNotFound();
    }
}
