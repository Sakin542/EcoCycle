<?php

namespace App\Policies;

use App\Models\RecurringPickupSchedule;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** A recurring schedule belongs to its resident only; anyone else gets 404 (STEP 10). */
class RecurringPickupSchedulePolicy
{
    public function view(User $actor, RecurringPickupSchedule $schedule): Response
    {
        return $actor->id === $schedule->user_id ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $actor, RecurringPickupSchedule $schedule): Response
    {
        return $this->view($actor, $schedule);
    }

    public function delete(User $actor, RecurringPickupSchedule $schedule): Response
    {
        return $this->view($actor, $schedule);
    }
}
