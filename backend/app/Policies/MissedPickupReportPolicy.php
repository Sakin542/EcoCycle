<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\MissedPickupReport;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** The reporting resident and pickup staff may see a report; others get 404 (STEP 10). */
class MissedPickupReportPolicy
{
    public function view(User $actor, MissedPickupReport $report): Response
    {
        return $actor->id === $report->user_id || $actor->hasPermission(PermissionSlug::PickupsManage) ? Response::allow() : Response::denyAsNotFound();
    }
}
