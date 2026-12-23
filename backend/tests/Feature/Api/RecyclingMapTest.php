<?php

namespace Tests\Feature\Api;

use App\Enums\RecordStatus;
use App\Enums\RoleSlug;
use App\Enums\SmartBinStatus;
use App\Events\SmartBinUpdated;
use App\Models\RecyclingCenter;
use App\Models\SmartBin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The live recycling map on the dashboard. */
class RecyclingMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_open_centres_and_bins_nearest_first(): void
    {
        $near = RecyclingCenter::factory()->create(['name' => 'Near Centre', 'latitude' => 23.7465, 'longitude' => 90.3760]);
        $far = RecyclingCenter::factory()->create(['name' => 'Far Centre', 'latitude' => 22.3263, 'longitude' => 91.8123]);
        RecyclingCenter::factory()->create(['status' => RecordStatus::Inactive]);
        $bin = SmartBin::factory()->create(['latitude' => 23.7512, 'longitude' => 90.3801, 'current_fill_percentage' => 40]);
        SmartBin::factory()->create(['status' => SmartBinStatus::Maintenance]);
        Sanctum::actingAs($this->userWithRole(RoleSlug::Resident));

        $data = $this->getJson('/api/v1/map/points?lat=23.7461&lng=90.3742')->assertOk()->json('data');

        $this->assertSame(['center-'.$near->id, 'bin-'.$bin->id, 'center-'.$far->id], array_column($data, 'id'));
        $this->assertSame('center', $data[0]['type']);
        $this->assertLessThan(1, $data[0]['distance_km']);
        $this->assertGreaterThan(150, $data[2]['distance_km']);
        $this->assertSame(40, $data[1]['fill_percentage']);

        // Without a position there are no distances.
        $this->assertArrayNotHasKey('distance_km', $this->getJson('/api/v1/map/points')->assertOk()->json('data.0'));
    }

    public function test_it_needs_a_signed_in_user_and_a_valid_position(): void
    {
        $this->getJson('/api/v1/map/points')->assertUnauthorized();

        Sanctum::actingAs($this->userWithRole(RoleSlug::Resident));
        $this->getJson('/api/v1/map/points?lat=200&lng=90')->assertUnprocessable()->assertJsonValidationErrors('lat');
        $this->getJson('/api/v1/map/points?lat=23.7')->assertUnprocessable()->assertJsonValidationErrors('lng');
    }

    public function test_a_new_bin_reading_moves_the_bin_on_every_open_map(): void
    {
        Event::fake([SmartBinUpdated::class]);
        $bin = SmartBin::factory()->create(['current_fill_percentage' => 50]);

        $bin->recordReading(100);

        Event::assertDispatched(SmartBinUpdated::class, fn (SmartBinUpdated $e) => $e->broadcastOn()->name === 'recycling-map'
            && $e->broadcastAs() === 'bin.updated'
            && $e->broadcastWith()['id'] === 'bin-'.$bin->id
            && $e->broadcastWith()['fill_percentage'] === 100
            && $e->broadcastWith()['status'] === 'full');
    }
}
