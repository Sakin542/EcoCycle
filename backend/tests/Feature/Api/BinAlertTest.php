<?php

namespace Tests\Feature\Api;

use App\Enums\BinReadingSource;
use App\Enums\CollectionRequestStatus;
use App\Enums\RoleSlug;
use App\Enums\SmartBinStatus;
use App\Events\BinOverflowDetected;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\Collector;
use App\Models\Notification as AppNotification;
use App\Models\SmartBin;
use App\Models\SmartBinAlert;
use App\Models\SmartBinAlertDelivery;
use App\Models\SmartBinCollectionTask;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinReading;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\BinAlertMailNotification;
use App\Services\CollectionAssignmentService;
use App\Services\SmartBins\Alerts\BinAlertNotifier;
use App\Services\SmartBins\Alerts\BinAlertService;
use App\Services\SmartBins\BinReportService;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Services\SmartBins\SmartBinMaintenanceService;
use App\Services\SmartBins\SmartBinReadingService;
use App\Services\SmartBins\SmartBinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 16: smart bin alerts, notifications and bin collection tasks. Clock: Mon 4 Jan 2027, 09:00 Dhaka. */
class BinAlertTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $admin;

    private Collector $collector;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Http::fake();
        Storage::fake('local', ['serve' => true]);
        $this->setUpCollections();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = $this->collectorProfile();
        $this->vehicle = Vehicle::factory()->create(['vehicle_type' => 'truck', 'capacity' => 5000]);
        $this->forgetAuthenticatedUser();
    }

    // ------------------------------------------------------------------ helpers

    private function as(User $user): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($user);
    }

    private function bin(array $attrs = []): SmartBin
    {
        $bin = SmartBin::factory()->create($attrs + [
            'latitude' => 23.7465, 'longitude' => 90.3760, 'area' => 'Dhanmondi', 'bin_type' => 'street', 'capacity' => 240,
            'current_fill_percentage' => 0, 'last_reading_at' => null, 'status' => SmartBinStatus::Active,
        ]);
        $this->forgetAuthenticatedUser();

        return $bin;
    }

    private function read(SmartBin $bin, int $level, ?Carbon $at = null, BinReadingSource $source = BinReadingSource::Manual): void
    {
        app(SmartBinReadingService::class)->record($bin, $this->admin, $level, $at ?? now(), null, $source);
    }

    /** Unresolved alert types of a bin. @return list<string> */
    private function open(SmartBin $bin): array
    {
        return SmartBinAlert::query()->where('smart_bin_id', $bin->id)->unresolved()->orderBy('id')->pluck('type')->map(fn ($t) => $t->value)->all();
    }

    private function inApp(User $user): int
    {
        return AppNotification::query()->where('user_id', $user->id)->count();
    }

    /** A scheduled Tuesday-morning pickup of $kg. */
    private function scheduledPickup(float $kg): CollectionRequest
    {
        $address = Address::factory()->for($this->resident)->create(['district' => 'Dhaka', 'area' => 'Dhanmondi', 'latitude' => 23.746, 'longitude' => 90.374, 'is_default' => false]);
        $request = new CollectionRequest(['address_id' => $address->id, 'requested_date' => '2027-01-05', 'request_type' => 'recyclable', 'waste_category_id' => $this->category->id, 'estimated_quantity' => $kg, 'quantity_unit' => 'kg']);
        $request->user()->associate($this->resident);
        $request->forceFill(['pickup_time_slot_id' => $this->slot()->id, 'status' => CollectionRequestStatus::Scheduled, 'scheduled_at' => now()])->save();
        $this->forgetAuthenticatedUser();

        return $request;
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('bin.jpg', 300, 200);
    }

    // ------------------------------------------------------------------ alerts

    public function test_every_limit_the_five_point_rule_and_one_level_alert_at_a_time(): void
    {
        $bin = $this->bin();
        $steps = [
            [79, []], [80, ['almost_full']], [94, ['almost_full']], [95, ['full']], [99, ['full']],
            [92, ['full']],            // 95 − 5 = 90: still full
            [89, ['almost_full']],     // below 90: full ends, almost full is true again
            [76, ['almost_full']],     // 80 − 5 = 75: still almost full
            [74, []],
            [100, ['overflow']],
        ];
        foreach ($steps as $i => [$level, $expected]) {
            $this->read($bin, $level, now()->subMinutes(30 - $i));
            $this->assertSame($expected, $this->open($bin), "at {$level}%");
            $this->assertLessThanOrEqual(1, SmartBinAlert::query()->where('smart_bin_id', $bin->id)->unresolved()->whereIn('type', ['almost_full', 'full', 'overflow'])->count());
        }
        $this->assertSame('Replaced by a higher alert.', SmartBinAlert::where('type', 'almost_full')->orderBy('id')->first()->resolution_note);
        $this->assertSame('critical', SmartBinAlert::where('type', 'overflow')->first()->severity->value);
        $this->assertSame('info', SmartBinAlert::where('type', 'almost_full')->first()->severity->value);

        // Emptied: everything resolves automatically (resolved_by empty = automatic).
        app(SmartBinReadingService::class)->markEmptied($bin, $this->admin);
        $this->assertSame([], $this->open($bin));
        $overflow = SmartBinAlert::where('type', 'overflow')->firstOrFail();
        $this->assertSame('Bin emptied.', $overflow->resolution_note);
        $this->assertNull($overflow->resolved_by);
        $this->assertFalse(SmartBinOverflowEvent::query()->whereNotNull('open_bin_id')->exists());
    }

    public function test_status_full_maintenance_inactive_and_archived_bins(): void
    {
        $bin = $this->bin();
        $this->read($bin, 96);
        $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/problem-reports", ['type' => 'damaged'])->assertCreated();
        $this->assertSame(['full', 'damaged'], $this->open($bin));

        // Maintenance: only "damaged" stays.
        $job = app(SmartBinMaintenanceService::class)->schedule($bin->refresh(), $this->admin, ['type' => 'repair']);
        app(SmartBinMaintenanceService::class)->start($job);
        $this->assertSame(['damaged'], $this->open($bin));
        $this->assertSame('Maintenance started.', SmartBinAlert::where('type', 'full')->firstOrFail()->resolution_note);

        // Inactive: nothing at all; archived: nothing either.
        $other = $this->bin();
        $this->read($other, 97);
        app(SmartBinService::class)->setStatus($other->refresh(), SmartBinStatus::Inactive);
        $this->assertSame([], $this->open($other));
        $third = $this->bin();
        $this->read($third, 85);
        app(SmartBinService::class)->archive($third->refresh());
        $this->assertSame([], $this->open($third));
        $this->artisan('ecocycle:check-bin-alerts')->assertSuccessful();
        $this->assertSame([], $this->open($other));
        $this->assertSame([], $this->open($third));
    }

    public function test_resident_reports_open_an_alert_only_once_confirmed_and_estimates_never_do(): void
    {
        $bin = $this->bin();
        $resident = $this->userWithRole(RoleSlug::Resident);
        $this->as($resident)->post("/api/v1/bins/{$bin->id}/reports", ['type' => 'lid_broken'], ['Accept' => 'application/json'])->assertCreated();
        $this->as($resident)->post("/api/v1/bins/{$bin->id}/reports", ['type' => 'full', 'photo' => $this->photo()], ['Accept' => 'application/json'])->assertCreated();
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame([], $this->open($bin)); // neither the damage nor "full" is confirmed

        $report = SmartBinProblemReport::where('type', 'lid_broken')->firstOrFail();
        app(BinReportService::class)->confirm($report, $this->admin, null, 'Seen it');
        $this->assertSame(['damaged'], $this->open($bin));
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/problem-reports/{$report->id}/status", ['status' => 'resolved', 'resolution_note' => 'Lid replaced'])->assertOk();
        $this->assertSame([], $this->open($bin));
        $this->assertSame('Problem resolved.', SmartBinAlert::where('type', 'damaged')->firstOrFail()->resolution_note);

        // A steady filler with a high estimate but a real level of 30 %: no level alert.
        $filler = $this->bin();
        $start = now()->subHours(60);
        for ($p = 0; $p < 4; $p++) {
            $t = $start->copy()->addHours(13 * $p);
            $this->read($filler, 0, $t, BinReadingSource::Emptied);
            $this->read($filler, 60, $t->copy()->addHours(12));
        }
        $this->read($filler, 0, $start->copy()->addHours(52), BinReadingSource::Emptied);
        $this->read($filler, 30, $start->copy()->addHours(58));
        Carbon::setTestNow(now()->addHours(12)); // the estimate is now about 100 %
        app(FillEstimateService::class)->refreshAll();
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertNotContains('full', $this->open($filler));
        $this->assertNotContains('almost_full', $this->open($filler));
    }

    public function test_no_recent_update_the_command_twice_and_two_events_at_once(): void
    {
        $stale = $this->bin();
        $this->read($stale, 20, now()->subDays(3));
        $this->assertSame(['no_recent_update'], $this->open($stale)); // the reading itself checks it

        $this->artisan('ecocycle:check-bin-alerts')->assertSuccessful();
        $before = [SmartBinAlert::count(), SmartBinAlertDelivery::count(), AppNotification::count()];
        $this->artisan('ecocycle:check-bin-alerts')->assertSuccessful();
        $this->assertSame($before, [SmartBinAlert::count(), SmartBinAlertDelivery::count(), AppNotification::count()]);

        // A new reading clears it.
        $this->read($stale, 25);
        $this->assertSame([], $this->open($stale));
        $this->assertStringStartsWith('New reading at', SmartBinAlert::firstOrFail()->resolution_note);

        // Two events for the same overflow at once: one alert, one message per person.
        $bin = $this->bin();
        $this->read($bin, 100);
        $event = SmartBinOverflowEvent::query()->where('smart_bin_id', $bin->id)->firstOrFail();
        BinOverflowDetected::dispatch($bin, $event);
        BinOverflowDetected::dispatch($bin, $event);
        app(BinAlertService::class)->evaluate($bin->id);
        $this->assertSame(1, SmartBinAlert::where('smart_bin_id', $bin->id)->where('type', 'overflow')->count());
        $this->assertSame(1, SmartBinAlertDelivery::where('user_id', $this->admin->id)->where('dedupe_key', 'like', '%:opened')->where('channel', 'in_app')
            ->whereIn('alert_id', SmartBinAlert::where('smart_bin_id', $bin->id)->pluck('id'))->count());
    }

    public function test_resolving_by_hand_needs_a_note_while_the_cause_exists_and_does_not_reopen(): void
    {
        $bin = $this->bin();
        $this->read($bin, 96);
        $alert = SmartBinAlert::where('type', 'full')->firstOrFail();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bin-alerts/{$alert->id}/resolve")->assertUnprocessable()->assertJsonValidationErrors('resolution_note');
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bin-alerts/{$alert->id}/resolve", ['resolution_note' => 'Truck on its way'])->assertOk()->assertJsonPath('data.resolved_by', $this->admin->name);

        $this->read($bin, 97);
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame([], $this->open($bin)); // cause still there: stays resolved

        $this->read($bin, 40); // cause ended
        $this->read($bin, 96); // and came back
        $this->assertSame(['full'], $this->open($bin));
    }

    // ------------------------------------------------------------------ notifications

    public function test_each_notification_is_sent_once_with_preferences(): void
    {
        $second = $this->userWithRole(RoleSlug::Admin);
        // The second admin turns "full" in-app off and tries to turn overflow in-app off (locked).
        $this->as($second)->putJson('/api/v1/admin/smart-bin-alerts/preferences', ['preferences' => ['full' => ['in_app' => false], 'overflow' => ['in_app' => false, 'email' => false]]])
            ->assertOk()->assertJsonPath('data.2.type', 'overflow')->assertJsonPath('data.2.in_app', true)->assertJsonPath('data.2.email', false);

        $bin = $this->bin();
        $this->read($bin, 85); // almost full: alerts page only, no message
        $this->assertSame([0, 0], [$this->inApp($this->admin), $this->inApp($second)]);
        $this->read($bin, 96); // full: in-app for the first admin only; no email yet (daily summary)
        $this->assertSame([1, 0], [$this->inApp($this->admin), $this->inApp($second)]);
        Notification::assertNothingSent();
        $this->read($bin, 100); // overflow: in-app for both, email at once for the first only
        $this->assertSame([2, 1], [$this->inApp($this->admin), $this->inApp($second)]);
        Notification::assertSentToTimes($this->admin, BinAlertMailNotification::class, 1);
        Notification::assertNotSentTo($second, BinAlertMailNotification::class);

        // Again and again: nothing new.
        $this->artisan('ecocycle:check-bin-alerts');
        app(BinAlertService::class)->evaluate($bin->id);
        $this->assertSame([2, 1], [$this->inApp($this->admin), $this->inApp($second)]);
        Notification::assertSentToTimes($this->admin, BinAlertMailNotification::class, 1);

        // Quietly (the seeder): nothing at all.
        $quiet = $this->bin();
        BinAlertNotifier::quietly(fn () => $this->read($quiet, 100));
        $this->assertSame(['overflow'], $this->open($quiet));
        $this->assertSame([2, 1], [$this->inApp($this->admin), $this->inApp($second)]);
    }

    public function test_overflow_reminders_twice_then_stop_and_not_when_acknowledged(): void
    {
        $bin = $this->bin();
        $this->read($bin, 100);
        $acked = $this->bin();
        $this->read($acked, 100);
        $this->as($this->admin)->patchJson('/api/v1/admin/smart-bin-alerts/'.SmartBinAlert::where('smart_bin_id', $acked->id)->value('id').'/acknowledge')->assertOk();
        $base = $this->inApp($this->admin);

        $reminders = fn () => AppNotification::query()->where('user_id', $this->admin->id)->where('title', 'like', '%Still overflowing%')->count();
        Carbon::setTestNow(now()->addMinutes(119));
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame(0, $reminders());
        Carbon::setTestNow(now()->addMinutes(2)); // 2 h
        $this->artisan('ecocycle:check-bin-alerts');
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame(1, $reminders());
        Carbon::setTestNow(now()->addHours(4)); // 6 h
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame(2, $reminders());
        Carbon::setTestNow(now()->addHours(10)); // 16 h: stopped
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame(2, $reminders());
        $this->assertSame($base + 2, $this->inApp($this->admin)); // nothing for the acknowledged one
    }

    public function test_many_alerts_at_once_become_one_combined_message(): void
    {
        foreach (range(1, 8) as $i) {
            $this->read($this->bin(), 96);
        }
        $titles = AppNotification::query()->where('user_id', $this->admin->id)->pluck('title');
        $this->assertCount(6, $titles); // five single alerts, then one combined message
        $this->assertStringContainsString('bin alerts in the last 10 minutes', $titles->last());
        $this->assertSame(8, SmartBinAlert::where('type', 'full')->count());
    }

    public function test_daily_summary_once_and_never_empty(): void
    {
        $this->artisan('ecocycle:send-bin-alert-summary')->expectsOutputToContain('Sent 0');
        Notification::assertNothingSent();

        $this->read($this->bin(), 96);
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bins/'.$this->bin()->id.'/problem-reports', ['type' => 'blocked'])->assertCreated();
        Carbon::setTestNow(Carbon::parse('2027-01-05 08:00', 'Asia/Dhaka'));
        $this->artisan('ecocycle:send-bin-alert-summary');
        $this->artisan('ecocycle:send-bin-alert-summary');
        Notification::assertSentToTimes($this->admin, BinAlertMailNotification::class, 1);
        Notification::assertSentTo($this->admin, BinAlertMailNotification::class, fn ($n) => count($n->rows) === 2 && str_contains($n->subject, '2'));
    }

    public function test_residents_hear_once_when_their_bin_is_emptied_and_collectors_about_overflows(): void
    {
        $bin = $this->bin();
        $resident = $this->userWithRole(RoleSlug::Resident);
        $this->as($resident)->post("/api/v1/bins/{$bin->id}/reports", ['type' => 'full', 'photo' => $this->photo()], ['Accept' => 'application/json'])->assertCreated();
        app(BinReportService::class)->confirm(SmartBinProblemReport::firstOrFail(), $this->admin, 96, null);

        // The collector of the task hears about the overflow, once.
        $task = SmartBinCollectionTask::firstOrFail();
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/approve")->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", ['collector_id' => $this->collector->id, 'planned_date' => '2027-01-04'])->assertOk();
        $collectorUser = $this->collector->user;
        $assigned = $this->inApp($collectorUser);
        $this->read($bin, 100);
        $this->artisan('ecocycle:check-bin-alerts');
        $this->assertSame($assigned + 1, $this->inApp($collectorUser));

        $this->assertSame(0, $this->inApp($resident));
        app(SmartBinReadingService::class)->markEmptied($bin->refresh(), $this->admin);
        app(SmartBinReadingService::class)->markEmptied($bin->refresh(), $this->admin);
        $this->assertSame(1, $this->inApp($resident));
        $this->assertSame('The bin you reported was emptied', AppNotification::where('user_id', $resident->id)->value('title'));
    }

    // ------------------------------------------------------------------ tasks

    public function test_tasks_one_per_bin_raised_priority_both_modes_and_emptied_early(): void
    {
        $bin = $this->bin();
        $this->read($bin, 96);
        $task = SmartBinCollectionTask::firstOrFail();
        $this->assertSame(['pending', 'high', true], [$task->status->value, $task->priority->value, $task->created_automatically]);
        $this->assertTrue($task->due_at->equalTo(now()->addHours(24)));
        $this->assertEqualsWithDelta(240 * 0.96 * 0.25, $task->estimated_load_kg, 0.01);

        $this->read($bin, 100);
        $task->refresh();
        $this->assertSame(1, SmartBinCollectionTask::count());
        $this->assertSame('urgent', $task->priority->value);
        $this->assertTrue($task->due_at->equalTo(now()->addHours(6)));
        $this->as($this->admin)->postJson('/api/v1/admin/bin-collection-tasks', ['smart_bin_id' => $bin->id, 'reason' => 'By hand'])->assertStatus(409);

        // Emptied before it started: cancelled with the reason.
        app(SmartBinReadingService::class)->markEmptied($bin->refresh(), $this->admin);
        $task->refresh();
        $this->assertSame('cancelled', $task->status->value);
        $this->assertNull($task->active_bin_id);
        $this->assertSame('The bin was emptied before the task started.', $task->cancellation_reason);

        // Automatic mode: ready to plan at once.
        config(['ecocycle.bin_alerts.tasks.mode' => 'automatic']);
        $other = $this->bin();
        $this->read($other, 97);
        $this->assertSame('approved', SmartBinCollectionTask::where('smart_bin_id', $other->id)->value('status')->value);
        $this->as($this->admin)->getJson('/api/v1/admin/bin-collection-tasks')->assertOk()->assertJsonPath('meta.mode', 'automatic');

        // By hand.
        $third = $this->bin();
        $this->as($this->admin)->postJson('/api/v1/admin/bin-collection-tasks', ['smart_bin_id' => $third->id, 'reason' => 'Market day', 'priority' => 'normal'])
            ->assertCreated()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.created_automatically', false);
    }

    public function test_capacity_counts_pickups_and_bins_together(): void
    {
        $small = Vehicle::factory()->create(['vehicle_type' => 'truck', 'capacity' => 100]);
        // A pickup of 60 kg on that vehicle on Tuesday morning.
        $request = $this->scheduledPickup(60);
        $this->as($this->admin)->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $small->id])->assertOk();

        $bin = $this->bin(['capacity' => 660]); // 660 L × 96 % × 0.25 kg/L ≈ 158 kg
        config(['ecocycle.bin_alerts.tasks.mode' => 'automatic']);
        $this->read($bin, 96);
        $task = SmartBinCollectionTask::firstOrFail();
        $plan = ['collector_id' => $this->collector->id, 'vehicle_id' => $small->id, 'planned_date' => '2027-01-05', 'pickup_time_slot_id' => $this->slot()->id];
        $message = $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", $plan)
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id')->json('errors.vehicle_id.0');
        $this->assertStringContainsString('an estimate', $message);
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", ['vehicle_id' => $this->vehicle->id] + $plan)->assertOk()->assertJsonPath('data.status', 'planned');

        // And the other way round: the bin's load counts when a pickup is put on that vehicle.
        $this->assertEqualsWithDelta(158.4, app(CollectionAssignmentService::class)->vehicleLoadKg($this->vehicle->id, Carbon::parse('2027-01-05'), $this->slot()->id), 0.5);
        $heavy = $this->scheduledPickup(4900); // 4900 + 158 > 5000 kg
        $this->as($this->admin)->patchJson("/api/v1/admin/collections/{$heavy->id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    }

    public function test_complete_fail_plan_again_and_route_stops(): void
    {
        config(['ecocycle.bin_alerts.tasks.mode' => 'automatic']);
        $bin = $this->bin();
        $this->read($bin, 100);
        $task = SmartBinCollectionTask::firstOrFail();
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id, 'planned_date' => '2027-01-04'])->assertOk();

        // Failed: the reason is kept, the alert stays open, staff plan it again.
        $this->as($this->collector->user)->postJson("/api/v1/collector/bin-tasks/{$task->id}/fail")->assertUnprocessable();
        $this->as($this->collector->user)->postJson("/api/v1/collector/bin-tasks/{$task->id}/fail", ['reason' => 'Gate locked'])->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertSame(['overflow'], $this->open($bin));
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", ['collector_id' => $this->collector->id, 'planned_date' => '2027-01-04'])->assertOk();

        // Completed: the bin is saved as emptied, the overflow and the alert close.
        $this->as($this->collector->user)->postJson("/api/v1/collector/bin-tasks/{$task->id}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->as($this->collector->user)->post("/api/v1/collector/bin-tasks/{$task->id}/complete", ['collected_weight' => 52.5], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->as($this->collector->user)->post("/api/v1/collector/bin-tasks/{$task->id}/complete", ['collected_weight' => 52.5, 'photo' => $this->photo()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $reading = SmartBinReading::latest('id')->firstOrFail();
        $this->assertSame(BinReadingSource::Emptied, $reading->source);
        $this->assertSame($this->collector->user_id, $reading->recorded_by);
        $this->assertSame([], $this->open($bin));
        $this->assertFalse(SmartBinOverflowEvent::query()->whereNotNull('open_bin_id')->exists());
        $this->assertSame($reading->id, $task->refresh()->reading_id);

        // A route with a bin stop: assigning plans the task; emptying at the stop completes it.
        $this->read($bin, 100);
        $routeTask = SmartBinCollectionTask::query()->whereNotNull('active_bin_id')->firstOrFail();
        $routeId = $this->as($this->admin)->postJson('/api/v1/admin/collection-routes', ['name' => 'Bins', 'service_date' => '2027-01-04', 'start_label' => 'Depot', 'start_latitude' => 23.74, 'start_longitude' => 90.37])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/bin-collection-tasks/{$routeTask->id}/route", ['route_id' => $routeId])->assertOk()->assertJsonPath('data.route.id', $routeId);
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$routeId}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id])->assertOk();
        $this->assertSame([$this->collector->id, 'planned'], [$routeTask->refresh()->collector_id, $routeTask->status->value]);
        $detail = $this->as($this->collector->user)->getJson("/api/v1/collector/routes/{$routeId}")->assertOk()->json('data');
        $stop = collect($detail['stops'])->firstWhere('stop_type', 'bin');
        $this->assertSame($bin->bin_code, $stop['bin']['bin_code']);
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$routeId}/start")->assertOk();
        $this->as($this->collector->user)->post("/api/v1/collector/routes/{$routeId}/stops/{$stop['id']}", ['action' => 'collected', 'photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('completed', $routeTask->refresh()->status->value);
        $this->assertSame('done', CollectionRoute::findOrFail($routeId)->stops()->first()->status->value);
        $this->assertSame([], $this->open($bin));
    }

    public function test_cancelling_a_route_gives_the_bin_task_back(): void
    {
        config(['ecocycle.bin_alerts.tasks.mode' => 'automatic']);
        $bin = $this->bin();
        $this->read($bin, 96);
        $task = SmartBinCollectionTask::firstOrFail();
        $routeId = $this->as($this->admin)->postJson('/api/v1/admin/collection-routes', ['name' => 'Bins', 'service_date' => '2027-01-05'])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/bin-collection-tasks/{$task->id}/route", ['route_id' => $routeId])->assertOk();
        $this->as($this->admin)->postJson("/api/v1/admin/bin-collection-tasks/{$task->id}/route", ['route_id' => $routeId])->assertStatus(409);
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$routeId}/cancel", ['reason' => 'Rain'])->assertOk();
        $task->refresh();
        $this->assertSame(['approved', null, null], [$task->status->value, $task->route_stop_id, $task->planned_date]);
    }

    // ------------------------------------------------------------------ access

    public function test_permissions(): void
    {
        $bin = $this->bin();
        $this->read($bin, 100);
        $task = SmartBinCollectionTask::firstOrFail();
        $resident = $this->userWithRole(RoleSlug::Resident);
        $other = $this->collectorProfile();

        foreach (['/api/v1/admin/smart-bin-alerts', '/api/v1/admin/smart-bin-alerts/summary', '/api/v1/admin/bin-collection-tasks'] as $url) {
            $this->as($resident)->getJson($url)->assertForbidden();
            $this->as($this->collector->user)->getJson($url)->assertForbidden();
            $this->as($this->admin)->getJson($url)->assertOk();
        }
        $this->as($resident)->getJson('/api/v1/collector/bin-tasks')->assertForbidden();
        $this->as($this->collector->user)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/approve")->assertForbidden();

        // Collectors: only their own tasks.
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/approve")->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/bin-collection-tasks/{$task->id}/assign", ['collector_id' => $this->collector->id, 'planned_date' => '2027-01-04'])->assertOk();
        $this->as($other->user)->getJson('/api/v1/collector/bin-tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->as($other->user)->postJson("/api/v1/collector/bin-tasks/{$task->id}/start")->assertNotFound();
        $this->as($this->collector->user)->getJson('/api/v1/collector/bin-tasks')->assertOk()->assertJsonCount(1, 'data');

        // The list: most severe first, with summary counts.
        $this->read($this->bin(), 85);
        $list = $this->as($this->admin)->getJson('/api/v1/admin/smart-bin-alerts')->assertOk()->json('data');
        $this->assertSame(['critical', 'info'], array_column($list, 'severity'));
        $this->as($this->admin)->getJson('/api/v1/admin/smart-bin-alerts/summary')->assertOk()->assertJsonPath('data.unresolved', 2)->assertJsonPath('data.by_severity.critical', 1);
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bin-alerts/acknowledge', ['alert_ids' => array_column($list, 'id')])->assertOk()->assertJsonPath('data.acknowledged', 2);
    }
}
