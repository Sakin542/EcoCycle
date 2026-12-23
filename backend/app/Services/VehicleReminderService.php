<?php

namespace App\Services;

use App\Enums\PermissionSlug;
use App\Enums\UserStatus;
use App\Enums\VehicleStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentReminder;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Registration and insurance (and other document) expiry reminders.
 *
 * Stages: before_30, before_14, before_7, before_1 (config), due (the expiry day and the
 * following days of the first week), then overdue_1, overdue_2, ... every 7 days while
 * expired. Only the CURRENT stage is sent: if the command did not run for some days, the
 * missed earlier stages are skipped. Each (document, recipient, stage) is sent once,
 * guarded by a unique key, so running the command twice never sends twice.
 *
 * Recipients: active users with vehicles.manage (in-app always, email from
 * email_from_days before expiry), and the vehicle's collector (in-app, from
 * collector_from_days before). Archived and retired vehicles, archived or renewed
 * documents and documents without an expiry date are skipped.
 */
class VehicleReminderService
{
    public function __construct(
        private readonly VehicleDocumentService $documents,
        private readonly VehicleNotifier $notifier,
    ) {}

    /** @return array{documents: int, sent: int} */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= $this->documents->today();
        $managers = $this->managers();
        $docCount = $sent = 0;

        Vehicle::query()->where('current_status', '!=', VehicleStatus::Retired->value)
            ->with(['documents', 'currentAssignment.collector.user'])->orderBy('id')
            ->chunkById(100, function ($vehicles) use ($today, $managers, &$docCount, &$sent) {
                foreach ($vehicles as $vehicle) {
                    foreach ($this->documents->current($vehicle) as $doc) {
                        $stage = $this->stage($doc, $today);
                        if (! $stage) {
                            continue;
                        }
                        $docCount++;
                        $sent += $this->remind($vehicle, $doc, $stage, $today, $managers);
                    }
                }
            });

        return ['documents' => $docCount, 'sent' => $sent];
    }

    /** The current reminder stage for a document today, or null. */
    public function stage(VehicleDocument $doc, CarbonImmutable $today): ?string
    {
        if (! $doc->expires_on || $doc->archived_at || $doc->renewed_by_id) {
            return null;
        }
        $daysLeft = (int) $today->diffInDays(CarbonImmutable::parse($doc->expires_on->toDateString(), $today->getTimezone()), false);
        $before = collect(config('ecocycle.vehicles.reminder_days_before'))->sort()->values();
        if ($daysLeft > $before->max()) {
            return null;
        }
        if ($daysLeft >= 1) {
            return 'before_'.$before->first(fn ($d) => $d >= $daysLeft);
        }
        $overdue = -$daysLeft;
        $every = (int) config('ecocycle.vehicles.overdue_repeat_days');

        return $overdue < $every ? 'due' : 'overdue_'.intdiv($overdue, $every);
    }

    /** @param Collection<int, User> $managers */
    private function remind(Vehicle $vehicle, VehicleDocument $doc, string $stage, CarbonImmutable $today, Collection $managers): int
    {
        $daysLeft = (int) $today->diffInDays(CarbonImmutable::parse($doc->expires_on->toDateString(), $today->getTimezone()), false);
        $label = $doc->type->label();
        $date = $doc->expires_on->format('j M Y');
        [$headline, $intro] = match (true) {
            $daysLeft > 0 => ["{$label} expires in {$daysLeft} day".($daysLeft === 1 ? '' : 's'), "the {$label} of {$vehicle->vehicle_code} ({$vehicle->registration_number}) expires on {$date}. Renew it to keep the vehicle on the road."],
            $daysLeft === 0 => ["{$label} expires today", "the {$label} of {$vehicle->vehicle_code} ({$vehicle->registration_number}) expires today, {$date}."],
            default => ["{$label} expired", "the {$label} of {$vehicle->vehicle_code} ({$vehicle->registration_number}) expired on {$date}".(config('ecocycle.vehicles.block_expired_documents') ? '. The vehicle cannot be given new jobs until it is renewed.' : '.')],
        };
        $rows = ['Vehicle' => $vehicle->vehicle_code, 'Plate' => $vehicle->registration_number, 'Document' => $label, 'Expires' => $date];
        $sent = 0;

        foreach ($managers as $user) {
            $email = $daysLeft <= (int) config('ecocycle.vehicles.email_from_days');
            $sent += $this->once($doc, $user, $stage, $email, fn () => $this->notifier->send($user, $vehicle, 'vehicle_document_'.($daysLeft < 0 ? 'expired' : 'expiring'),
                $headline, $intro, "/admin/vehicles/{$vehicle->id}", $email, $rows, ['document_id' => $doc->id, 'stage' => $stage]));
        }

        $collectorUser = $vehicle->currentAssignment?->collector?->user;
        if ($collectorUser && $daysLeft <= (int) config('ecocycle.vehicles.collector_from_days') && ! $managers->contains('id', $collectorUser->id)) {
            $sent += $this->once($doc, $collectorUser, $stage, false, fn () => $this->notifier->send($collectorUser, $vehicle, 'vehicle_document_'.($daysLeft < 0 ? 'expired' : 'expiring'),
                $headline, $intro.' Tell your supervisor if you have the new papers.', '/collector/vehicle', false, [], ['document_id' => $doc->id, 'stage' => $stage]));
        }

        return $sent;
    }

    /** Claims the (document, user, stage) key first, then sends: a second run finds the key and stops. */
    private function once(VehicleDocument $doc, User $user, string $stage, bool $email, \Closure $send): int
    {
        try {
            VehicleDocumentReminder::create(['vehicle_document_id' => $doc->id, 'user_id' => $user->id, 'stage' => $stage, 'emailed' => $email, 'sent_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return 0;
        }
        $send();

        return 1;
    }

    /** @return Collection<int, User> */
    private function managers(): Collection
    {
        return User::query()->where('status', UserStatus::Active->value)
            ->whereHas('roles.permissions', fn ($q) => $q->where('slug', PermissionSlug::VehiclesManage->value))
            ->get();
    }
}
