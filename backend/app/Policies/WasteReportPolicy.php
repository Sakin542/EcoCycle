<?php

namespace App\Policies;

use App\Enums\PermissionSlug;
use App\Models\User;
use App\Models\WasteReport;
use Illuminate\Auth\Access\Response;

/**
 * Reporters see and change only their own reports; staff with waste-reports.manage
 * see all of them through the /admin routes. Other people's reports answer 404 so
 * report ids can't be probed (no IDOR).
 */
class WasteReportPolicy
{
    public function view(User $actor, WasteReport $report): Response
    {
        return $actor->id === $report->user_id || $this->manage($actor) ? Response::allow() : Response::denyAsNotFound();
    }

    /** Edit, withdraw and change photos: the reporter only. Whether it is still editable is checked by the service (409). */
    public function update(User $actor, WasteReport $report): Response
    {
        return $actor->id === $report->user_id ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $actor, WasteReport $report): Response
    {
        return $this->update($actor, $report);
    }

    public function manage(User $actor): bool
    {
        return $actor->hasPermission(PermissionSlug::WasteReportsManage);
    }
}
