<?php

namespace App\Services\SmartBins\Alerts;

use App\Enums\BinAlertStatus;
use App\Enums\BinAlertType;
use App\Enums\BinTaskStatus;
use App\Enums\NotificationType;
use App\Enums\PermissionSlug;
use App\Enums\RouteStatus;
use App\Enums\UserStatus;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\SmartBinAlert;
use App\Models\SmartBinAlertDelivery;
use App\Models\SmartBinAlertPreference;
use App\Models\SmartBinCollectionTask;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinProblemReporter;
use App\Models\User;
use App\Notifications\BinAlertMailNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who hears about smart bin alerts, and how (STEP 16). Every message goes through claim(): a
 * UNIQUE row (user, dedupe key, channel) in smart_bin_alert_deliveries, so each alert reaches
 * each person once, whatever retries or parallel requests happen. (WorkflowNotifier only
 * prevents repeats for 10 minutes and only knows waste reports and collection requests.)
 *
 * - Staff with smart-bins.manage: in-app per their preferences (almost full off by default;
 *   overflow can't be switched off), overflow email at once, the rest in the 08:00 summary.
 * - More than burst_count alerts within burst_minutes: one combined message instead of many.
 * - Overflow not acknowledged after 2 h and 6 h: one reminder each, then stop.
 * - The collector of the bin's task or route hears about an overflow.
 * - Residents who reported a bin get one message when it is emptied or fixed.
 * - quietly(): nothing is sent (the seeder runs on every container start).
 */
class BinAlertNotifier
{
    private static bool $muted = false;

    /** @var Collection<int, User>|null */
    private ?Collection $staff = null;

    public static function quietly(callable $work): mixed
    {
        $was = self::$muted;
        self::$muted = true;
        try {
            return $work();
        } finally {
            self::$muted = $was;
        }
    }

    // ---------------------------------------------------------------- events

    public function opened(SmartBinAlert $alert): void
    {
        if (self::$muted) {
            return;
        }
        $alert->loadMissing('smartBin');
        $c = config('ecocycle.bin_alerts');
        $now = now();
        foreach ($this->staff() as $user) {
            $p = $this->preferences($user)[$alert->type->value];
            $email = $alert->type === BinAlertType::Overflow && $p['email'];
            if (! $p['in_app'] && ! $email) {
                continue;
            }
            // Many alerts at once: one combined message per 10-minute window.
            $types = collect($this->preferences($user))->filter(fn ($x) => $x['in_app'])->keys()->all();
            $recent = SmartBinAlert::query()->where('opened_at', '>=', $now->copy()->subMinutes((int) $c['burst_minutes']))->whereIn('type', $types ?: ['overflow'])->count();
            if ($recent > (int) $c['burst_count']) {
                $bucket = 'burst:'.intdiv($now->getTimestamp(), (int) $c['burst_minutes'] * 60);
                if ($p['in_app'] && $this->claim($user, $bucket, 'in_app', null, 'burst')) {
                    $this->inApp($user, "{$recent} bin alerts in the last {$c['burst_minutes']} minutes", 'Many bins need attention at once. Open the alerts page to see them all.', NotificationType::Alert, ['path' => '/admin/smart-bin-alerts', 'event' => 'bin_alerts_burst']);
                }
                if ($email && $this->claim($user, $bucket, 'email', null, 'burst')) {
                    $user->notify(new BinAlertMailNotification("{$recent} bin alerts at once", 'Many bins need attention', "{$recent} bin alerts opened in the last {$c['burst_minutes']} minutes, including at least one overflow.", 'Alerts', ['Latest' => $alert->title]));
                }

                continue;
            }
            $key = "alert:{$alert->id}:opened";
            if ($p['in_app'] && $this->claim($user, $key, 'in_app', $alert->id, 'opened')) {
                $this->inApp($user, $this->icon($alert).' '.$alert->title, (string) $alert->details, NotificationType::Alert, $this->data($alert, 'bin_alert_opened'));
            }
            if ($email && $this->claim($user, $key, 'email', $alert->id, 'opened')) {
                $user->notify($this->mail($alert, "Overflow: {$alert->smartBin->bin_code}", "{$alert->smartBin->bin_code} is overflowing", 'a bin is overflowing and needs emptying.'));
            }
        }

        if ($alert->type === BinAlertType::Overflow) {
            foreach ($this->collectors($alert) as $user) {
                if ($this->claim($user, "alert:{$alert->id}:collector", 'in_app', $alert->id, 'collector')) {
                    $this->inApp($user, "⚠ {$alert->smartBin->bin_code} is overflowing", "A bin on your task or route is overflowing. {$alert->smartBin->locationText()}", NotificationType::Alert, ['path' => '/collector/bin-tasks', 'event' => 'bin_overflow_collector', 'smart_bin_id' => $alert->smart_bin_id]);
                }
            }
        }
    }

    /** Overflow not acknowledged: one reminder at each threshold (2 h, 6 h), then nothing. */
    public function reminders(?Carbon $now = null): int
    {
        if (self::$muted) {
            return 0;
        }
        $now ??= now();
        $hours = collect(config('ecocycle.bin_alerts.overflow_reminder_hours'))->map(fn ($h) => (int) $h)->sort()->values();
        $sent = 0;
        SmartBinAlert::query()->with('smartBin')->where('type', BinAlertType::Overflow->value)->where('status', BinAlertStatus::Open->value)
            ->where('opened_at', '<=', $now->copy()->subHours($hours->first()))
            ->each(function (SmartBinAlert $alert) use ($hours, $now, &$sent) {
                $due = $hours->filter(fn ($h) => $alert->opened_at->lte($now->copy()->subHours($h)));
                $top = $due->max();
                foreach ($this->staff() as $user) {
                    // Earlier thresholds that were missed are marked done without sending.
                    foreach ($due->filter(fn ($h) => $h < $top) as $h) {
                        $this->claim($user, "alert:{$alert->id}:reminder:{$h}", 'in_app', $alert->id, 'reminder');
                    }
                    $key = "alert:{$alert->id}:reminder:{$top}";
                    if ($this->claim($user, $key, 'in_app', $alert->id, 'reminder')) {
                        $sent++;
                        $this->inApp($user, "⚠ Still overflowing after {$top} h: {$alert->smartBin->bin_code}", "Nobody has acknowledged this overflow yet. {$alert->details}", NotificationType::Alert, $this->data($alert, 'bin_alert_reminder'));
                        if ($this->preferences($user)['overflow']['email'] && $this->claim($user, $key, 'email', $alert->id, 'reminder')) {
                            $user->notify($this->mail($alert, "Reminder: {$alert->smartBin->bin_code} still overflowing", "Still overflowing after {$top} hours", 'nobody has acknowledged this overflow yet.'));
                        }
                    }
                }
            });

        return $sent;
    }

    /** One email a day (08:00) with full, damaged and "no recent update" alerts; none when empty. */
    public function dailySummary(?Carbon $day = null): int
    {
        if (self::$muted) {
            return 0;
        }
        $day ??= now(config('ecocycle.collection.timezone'));
        $types = [BinAlertType::Full, BinAlertType::Damaged, BinAlertType::NoRecentUpdate];
        $alerts = SmartBinAlert::query()->with('smartBin')->unresolved()->whereIn('type', array_map(fn ($t) => $t->value, $types))
            ->orderByDesc('severity')->orderBy('opened_at')->get();
        if ($alerts->isEmpty()) {
            return 0;
        }
        $sent = 0;
        foreach ($this->staff() as $user) {
            $p = $this->preferences($user);
            $mine = $alerts->filter(fn ($a) => $p[$a->type->value]['email']);
            if ($mine->isEmpty() || ! $this->claim($user, 'summary:'.$day->toDateString(), 'email', null, 'summary')) {
                continue;
            }
            $rows = $mine->take(40)->mapWithKeys(fn ($a) => ["{$a->smartBin->bin_code} · {$a->type->label()}" => $a->title.' (since '.$a->opened_at->setTimezone(config('ecocycle.collection.timezone'))->format('j M H:i').')'])->all();
            if ($mine->count() > 40) {
                $rows['…'] = ($mine->count() - 40).' more on the alerts page';
            }
            $user->notify(new BinAlertMailNotification(
                'Bin alerts today: '.$mine->count(), 'Bins that need attention', "here are the bin alerts still open this morning ({$mine->count()}).",
                'Open alerts · '.$day->format('j M Y'), $rows,
            ));
            $sent++;
        }

        return $sent;
    }

    /** Residents who reported this problem hear once that the bin was emptied or fixed. */
    public function residentsFixed(SmartBinProblemReport $report): void
    {
        if (self::$muted) {
            return;
        }
        $report->loadMissing('smartBin');
        $emptied = in_array($report->type->value, ['full', 'overflowing'], true);
        $users = User::query()->whereIn('id', SmartBinProblemReporter::query()->where('problem_report_id', $report->id)->select('user_id'))
            ->where('status', UserStatus::Active->value)->get();
        foreach ($users as $user) {
            if ($this->claim($user, "bin-report:{$report->id}:fixed", 'in_app', null, 'resident')) {
                $this->inApp($user, $emptied ? 'The bin you reported was emptied' : 'The bin you reported was fixed',
                    "Thank you for reporting {$report->smartBin->bin_code} ({$report->smartBin->locationText()}).", NotificationType::Report,
                    ['path' => '/dashboard/bin-reports', 'event' => 'bin_report_fixed']);
            }
        }
    }

    /** The collector of a task (assigned) hears about it once per assignment. */
    public function taskAssigned(SmartBinCollectionTask $task): void
    {
        if (self::$muted || ! $task->collector_id) {
            return;
        }
        $task->loadMissing('smartBin');
        $user = Collector::query()->with('user')->find($task->collector_id)?->user;
        if ($user && $user->isActive() && $this->claim($user, "task:{$task->id}:assigned:{$task->collector_id}", 'in_app', null, 'collector')) {
            $this->inApp($user, "Bin task {$task->task_code}: empty {$task->smartBin->bin_code}", 'Due '.$task->due_at->setTimezone(config('ecocycle.collection.timezone'))->format('j M H:i').". {$task->smartBin->locationText()}", NotificationType::Pickup, ['path' => '/collector/bin-tasks', 'event' => 'bin_task_assigned']);
        }
    }

    // ---------------------------------------------------------------- preferences

    /**
     * Per type: in_app and email (config defaults where not chosen). Overflow in-app is always on.
     *
     * @return array<string, array{in_app: bool, email: bool}>
     */
    public function preferences(User $user): array
    {
        $saved = SmartBinAlertPreference::query()->where('user_id', $user->id)->get()->keyBy(fn ($p) => $p->alert_type->value);
        $out = [];
        foreach (config('ecocycle.bin_alerts.defaults') as $type => $d) {
            $p = $saved->get($type);
            $out[$type] = ['in_app' => (bool) ($p?->in_app ?? $d['in_app']), 'email' => (bool) ($p?->email ?? $d['email'])];
        }
        $out['overflow']['in_app'] = true;

        return $out;
    }

    /** @param array<string, array{in_app?: bool, email?: bool}> $choices */
    public function savePreferences(User $user, array $choices): array
    {
        foreach ($choices as $type => $c) {
            if (! in_array($type, BinAlertType::values(), true)) {
                continue;
            }
            $current = $this->preferences($user)[$type];
            $row = SmartBinAlertPreference::query()->where('user_id', $user->id)->where('alert_type', $type)->first() ?? new SmartBinAlertPreference(['alert_type' => $type]);
            $row->forceFill([
                'user_id' => $user->id,
                'in_app' => $type === 'overflow' ? true : (bool) ($c['in_app'] ?? $current['in_app']),
                'email' => (bool) ($c['email'] ?? $current['email']),
            ])->save();
        }

        return $this->preferences($user);
    }

    // ---------------------------------------------------------------- helpers

    /** Records the message; false when it was already sent (UNIQUE row). */
    public function claim(User $user, string $key, string $channel, ?int $alertId, string $kind): bool
    {
        return SmartBinAlertDelivery::query()->insertOrIgnore([
            'user_id' => $user->id, 'alert_id' => $alertId, 'kind' => $kind, 'channel' => $channel, 'dedupe_key' => $key, 'created_at' => now(),
        ]) === 1;
    }

    /** @return Collection<int, User> */
    private function staff(): Collection
    {
        return $this->staff ??= User::query()->where('status', UserStatus::Active->value)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', PermissionSlug::SmartBinsManage->value))
            ->orderBy('id')->get();
    }

    /** Users of the collectors with this bin on an active task or an active route. @return Collection<int, User> */
    private function collectors(SmartBinAlert $alert): Collection
    {
        $fromTask = SmartBinCollectionTask::query()->where('smart_bin_id', $alert->smart_bin_id)->whereIn('status', BinTaskStatus::activeValues())->whereNotNull('collector_id')->pluck('collector_id');
        $fromRoute = CollectionRouteStop::query()->where('smart_bin_id', $alert->smart_bin_id)->whereNotNull('active_bin_task_id')
            ->whereHas('route', fn ($r) => $r->whereIn('status', [RouteStatus::Assigned->value, RouteStatus::InProgress->value]))
            ->with('route:id,collector_id')->get()->pluck('route.collector_id');
        $ids = $fromTask->concat($fromRoute)->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : User::query()->whereIn('id', Collector::query()->whereKey($ids)->select('user_id'))->where('status', UserStatus::Active->value)->get();
    }

    /** @param array<string, mixed> $data */
    private function inApp(User $user, string $title, string $message, NotificationType $type, array $data): void
    {
        $user->appNotifications()->create(['title' => mb_substr($title, 0, 255), 'message' => $message, 'type' => $type, 'data' => $data]);
    }

    /** @return array<string, mixed> */
    private function data(SmartBinAlert $alert, string $event): array
    {
        return [
            'event' => $event, 'subject' => 'smart_bin_alert', 'smart_bin_alert_id' => $alert->id, 'smart_bin_id' => $alert->smart_bin_id,
            'alert_type' => $alert->type->value, 'severity' => $alert->severity->value, 'path' => '/admin/smart-bin-alerts',
        ];
    }

    private function mail(SmartBinAlert $alert, string $subject, string $headline, string $intro): BinAlertMailNotification
    {
        $bin = $alert->smartBin;

        return new BinAlertMailNotification($subject, $headline, $intro, "Bin · {$bin->bin_code}", array_filter([
            'Alert' => "{$alert->severity->label()}: {$alert->title}",
            'Since' => $alert->opened_at->setTimezone(config('ecocycle.collection.timezone'))->format('j M Y, H:i'),
            'Where' => $bin->locationText(),
            'Details' => (string) $alert->details,
        ]));
    }

    private function icon(SmartBinAlert $alert): string
    {
        return match ($alert->severity->value) {
            'critical' => '⚠',
            'warning' => '!',
            default => 'ℹ',
        };
    }
}
