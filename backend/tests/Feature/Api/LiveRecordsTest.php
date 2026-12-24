<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Events\RecordChanged;
use App\Models\Collection;
use App\Models\User;
use App\Models\WasteReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** Live pages: pickups, waste reports, cleanups and collectors push `record.changed` (topic + id only). */
class LiveRecordsTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private function channels(RecordChanged $e): array
    {
        return array_map(fn ($c) => $c->name, $e->broadcastOn());
    }

    public function test_a_pickup_change_reaches_staff_the_resident_and_the_assigned_collector_with_ids_only(): void
    {
        Notification::fake();
        $this->setUpCollections();
        $admin = $this->userWithRole(RoleSlug::Admin);
        $collector = $this->collectorProfile();
        $request = $this->booked();

        Event::fake([RecordChanged::class]);
        $this->withTokenFor($admin)->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id])->assertOk();

        Event::assertDispatched(RecordChanged::class, function (RecordChanged $e) use ($request, $collector) {
            $channels = $this->channels($e);

            return $e->topic === 'pickups' && $e->id === $request->id
                && in_array('private-live.pickups', $channels, true)
                && in_array('private-users.'.$this->resident->id, $channels, true)
                && in_array('private-users.'.$collector->user_id, $channels, true)
                && $e->broadcastWith() === ['topic' => 'pickups', 'id' => $request->id]
                && $e->broadcastAs() === 'record.changed';
        });
        $this->assertNotNull(Collection::where('collection_request_id', $request->id)->first());
    }

    public function test_a_waste_report_change_reaches_staff_and_its_reporter(): void
    {
        $reporter = $this->userWithRole(RoleSlug::Resident);
        $report = WasteReport::factory()->for($reporter)->create();
        Event::fake([RecordChanged::class]);

        $report->forceFill(['status' => 'under_review'])->save();

        Event::assertDispatched(RecordChanged::class, fn (RecordChanged $e) => $e->topic === 'waste-reports' && $e->id === $report->id
            && $this->channels($e) === ['private-live.waste-reports', 'private-users.'.$reporter->id]);
    }

    public function test_only_the_right_staff_can_join_each_live_channel(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's',
            'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $join = function (User $user, string $topic) {
            $this->forgetAuthenticatedUser();
            Sanctum::actingAs($user);

            return $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-live.{$topic}"]);
        };
        $admin = $this->userWithRole(RoleSlug::Admin);
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $resident = $this->userWithRole(RoleSlug::Resident);

        foreach (['pickups', 'waste-reports', 'cleanups', 'collectors'] as $topic) {
            $join($admin, $topic)->assertOk();
            $join($agent, $topic)->assertForbidden();
            $join($resident, $topic)->assertForbidden();
        }
    }
}
