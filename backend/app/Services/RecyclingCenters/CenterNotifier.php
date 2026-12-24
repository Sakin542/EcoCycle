<?php

namespace App\Services\RecyclingCenters;

use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Models\Notification;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterReview;
use App\Models\User;

/**
 * In-app messages about recycling centers (STEP 17): to admins (recycling-centers.manage) and to
 * the center's manager. Each message is sent once per person and key (applied, verified, …).
 * Messages arrive live on users.{id} through the existing notification channel.
 */
class CenterNotifier
{
    public function applied(RecyclingCenter $c): void
    {
        $this->admins("New center to verify: {$c->name}", "{$c->name} ({$c->district}) applied to join EcoCycle.", "/admin/recycling-centers?center={$c->id}", "center:{$c->id}:applied");
    }

    public function decided(RecyclingCenter $c, bool $verified): void
    {
        $this->send($c->manager, $verified ? "{$c->name} is verified" : "{$c->name} was not verified",
            $verified ? 'Your center is now visible to residents.' : "Reason: {$c->rejection_reason}", '/manage/recycling-center', "center:{$c->id}:decided:".($verified ? 'yes' : 'no').':'.now()->timestamp);
    }

    public function changesRequested(RecyclingCenter $c): void
    {
        $this->admins("Changes to approve: {$c->name}", 'The manager changed details that need approval ('.implode(', ', array_keys($c->pending_changes ?? [])).').', "/admin/recycling-centers?center={$c->id}", "center:{$c->id}:changes:".$c->pending_changes_at?->timestamp);
    }

    public function changesDecided(RecyclingCenter $c, bool $approved, ?string $note): void
    {
        $this->send($c->manager, $approved ? "Changes to {$c->name} approved" : "Changes to {$c->name} not approved", $note ?? ($approved ? 'They are live now.' : ''), '/manage/recycling-center', "center:{$c->id}:changes-decided:".now()->timestamp);
    }

    public function materialsPending(RecyclingCenter $c): void
    {
        $this->admins("Materials to approve: {$c->name}", 'Hazardous, e-waste or medical materials wait for approval before residents see them.', "/admin/recycling-centers?center={$c->id}", "center:{$c->id}:materials:".now()->format('YmdH'));
    }

    public function reviewReported(RecyclingCenterReview $r): void
    {
        $this->admins('A review was reported', 'A center manager reported a review. Check it on the moderation list.', '/admin/recycling-centers?tab=reviews', "review:{$r->id}:reported");
    }

    public function storageFull(RecyclingCenter $c): void
    {
        $this->send($c->manager, "{$c->name}: storage is full", 'Storage is at 100 %. Consider setting the status to "Full" until waste is processed.', '/manage/recycling-center', "center:{$c->id}:storage-full:".now()->toDateString());
    }

    /** @return int how many centers were warned */
    public function licenseWarnings(): int
    {
        $days = (int) config('ecocycle.recycling_centers.license_warning_days');
        $n = 0;
        RecyclingCenter::query()->where('verification_status', 'verified')->whereNotNull('license_expires_on')
            ->whereDate('license_expires_on', '<=', now(config('ecocycle.recycling_centers.timezone'))->addDays($days)->toDateString())
            ->where(fn ($q) => $q->whereNull('license_warned_for')->orWhereColumn('license_warned_for', '!=', 'license_expires_on'))
            ->each(function (RecyclingCenter $c) use (&$n) {
                $expired = $c->license_expires_on->isPast();
                $this->admins(($expired ? 'License expired: ' : 'License expires soon: ').$c->name, 'License '.($c->license_number ?: '').' '.($expired ? 'expired on ' : 'expires on ').$c->license_expires_on->format('j M Y').'.', "/admin/recycling-centers?center={$c->id}", "center:{$c->id}:license:".$c->license_expires_on->toDateString());
                $c->forceFill(['license_warned_for' => $c->license_expires_on])->saveQuietly();
                $n++;
            });

        return $n;
    }

    // ---------------------------------------------------------------- helpers

    private function admins(string $title, string $message, string $path, string $key): void
    {
        User::query()->where('status', UserStatus::Active->value)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', PermissionSlug::RecyclingCentersManage->value))
            ->get()->each(fn (User $u) => $this->send($u, $title, $message, $path, $key));
    }

    private function send(?User $user, string $title, string $message, string $path, string $key): void
    {
        if (! $user || ! $user->isActive() || Notification::query()->where('user_id', $user->id)->where('data->dedupe_key', $key)->exists()) {
            return;
        }
        $user->appNotifications()->create(['title' => mb_substr($title, 0, 255), 'message' => $message, 'type' => NotificationType::System, 'data' => ['event' => 'recycling_center', 'dedupe_key' => $key, 'path' => $path]]);
    }
}
