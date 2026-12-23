<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Events\VehicleChanged;
use App\Models\Collector;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** STEP 12: every vehicle change is pushed live; only staff join the vehicles channel. */
class VehicleRealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_is_pushed_once_to_staff_and_to_the_collector(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);
        $collector = Collector::factory()->create();
        $van = Vehicle::factory()->create(['vehicle_type' => 'van', 'capacity' => 1500]);
        $this->forgetAuthenticatedUser();
        Event::fake([VehicleChanged::class]);

        $this->withTokenFor($admin)->postJson("/api/v1/admin/vehicles/{$van->id}/assign", ['collector_id' => $collector->id])->assertOk();

        // One event for the vehicle, even though several rows changed in the request.
        Event::assertDispatchedTimes(VehicleChanged::class, 1);
        Event::assertDispatched(VehicleChanged::class, function (VehicleChanged $e) use ($van, $collector) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $e->vehicleId === $van->id
                && in_array('assignment', $e->parts, true)
                && in_array('private-vehicles', $channels, true)
                && in_array('private-users.'.$collector->user_id, $channels, true)
                && ! array_key_exists('cost', $e->broadcastWith());
        });
    }

    public function test_only_staff_can_join_the_vehicles_channel(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's',
            'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        $body = ['socket_id' => '1234.5678', 'channel_name' => 'private-vehicles'];

        Sanctum::actingAs($this->userWithRole(RoleSlug::Admin));
        $this->postJson('/api/v1/broadcasting/auth', $body)->assertOk();
        $this->forgetAuthenticatedUser();
        Sanctum::actingAs($this->userWithRole(RoleSlug::CollectionAgent));
        $this->postJson('/api/v1/broadcasting/auth', $body)->assertForbidden();
    }
}
