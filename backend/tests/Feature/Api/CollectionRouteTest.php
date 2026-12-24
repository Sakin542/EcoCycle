<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\RoleSlug;
use App\Enums\RouteStatus;
use App\Events\PickupTrackingChanged;
use App\Events\RouteChanged;
use App\Models\Address;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\CollectionRoute;
use App\Models\CollectionRouteStop;
use App\Models\Collector;
use App\Models\RouteLivePosition;
use App\Models\RouteTemplate;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\CollectionAgentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/**
 * STEP 13: collection routes. Clock: Monday 4 January 2027, 09:00 Asia/Dhaka; the pickups
 * are on Tuesday 5 January, Morning (08:00–10:00). Dhanmondi is around 23.746, 90.374.
 */
class CollectionRouteTest extends TestCase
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

    // ------------------------------------------------------------- helpers

    private function as(User $user): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($user);
    }

    /** A scheduled Tuesday-morning pickup at a point (null = location missing). */
    private function pickup(?float $lat = 23.7461, ?float $lng = 90.3742, array $attrs = [], ?User $resident = null): CollectionRequest
    {
        $resident ??= $this->resident;
        $address = Address::factory()->for($resident)->create(['district' => $attrs['district'] ?? 'Dhaka', 'area' => $attrs['area'] ?? 'Dhanmondi', 'latitude' => $lat, 'longitude' => $lng, 'is_default' => false]);
        unset($attrs['district'], $attrs['area']);
        $request = new CollectionRequest([
            'address_id' => $address->id, 'requested_date' => '2027-01-05', 'request_type' => 'recyclable',
            'waste_category_id' => $this->category->id, 'estimated_quantity' => 6, 'quantity_unit' => 'kg', 'notes' => 'Gate 2',
        ]);
        $request->user()->associate($resident);
        $request->forceFill(['pickup_time_slot_id' => $this->slot()->id, 'status' => CollectionRequestStatus::Scheduled, 'scheduled_at' => now()] + $attrs)->save();
        $this->forgetAuthenticatedUser();

        return $request;
    }

    /** @param list<CollectionRequest> $pickups */
    private function createRoute(array $pickups, array $fields = []): TestResponse
    {
        return $this->as($this->admin)->postJson('/api/v1/admin/collection-routes', $fields + [
            'name' => 'Dhanmondi morning',
            'service_date' => '2027-01-05',
            'pickup_time_slot_id' => $this->slot()->id,
            'start_label' => 'Depot', 'start_latitude' => 23.7400, 'start_longitude' => 90.3700,
            'collection_request_ids' => array_map(fn ($p) => $p->id, $pickups),
        ]);
    }

    /** @param list<CollectionRequest> $pickups */
    private function assignedRoute(array $pickups, array $fields = []): CollectionRoute
    {
        $id = $this->createRoute($pickups, $fields)->assertCreated()->json('data.id');
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id])->assertOk();

        return CollectionRoute::findOrFail($id);
    }

    private function pickupDay(string $time = '08:00'): void
    {
        Carbon::setTestNow(Carbon::parse("2027-01-05 {$time}", 'Asia/Dhaka'));
    }

    /** @return list<CollectionRouteStop> */
    private function stops(CollectionRoute $route): array
    {
        return $route->stops()->get()->all();
    }

    private function position(CollectionRoute $route, array $overrides = [], ?User $as = null): TestResponse
    {
        return $this->as($as ?? $this->collector->user)->postJson("/api/v1/collector/routes/{$route->id}/position", $overrides + [
            'latitude' => 23.7420, 'longitude' => 90.3720, 'accuracy' => 15, 'recorded_at' => now()->toIso8601String(), 'consent' => true,
        ]);
    }

    private function stopAction(CollectionRoute $route, CollectionRouteStop $stop, string $action, array $fields = []): TestResponse
    {
        return $this->as($this->collector->user)->post("/api/v1/collector/routes/{$route->id}/stops/{$stop->id}", ['action' => $action] + $fields, ['Accept' => 'application/json']);
    }

    // --------------------------------------------------------------- tests

    public function test_only_staff_with_routes_manage_can_plan_routes(): void
    {
        foreach ([$this->resident, $this->collector->user] as $user) {
            $this->as($user)->getJson('/api/v1/admin/collection-routes')->assertForbidden();
            $this->as($user)->getJson('/api/v1/admin/collection-routes/unrouted?date=2027-01-05')->assertForbidden();
        }
        $this->as($this->resident)->getJson('/api/v1/collector/routes')->assertForbidden();
        $this->as($this->admin)->getJson('/api/v1/admin/collection-routes')->assertOk();
    }

    public function test_staff_build_a_route_and_pickups_without_a_location_go_last(): void
    {
        $a = $this->pickup(23.7461, 90.3742);
        $missing = $this->pickup(null, null);
        $b = $this->pickup(23.7500, 90.3800);
        $elsewhere = $this->pickup(22.36, 91.82, ['district' => 'Chattogram', 'area' => 'Panchlaish']);

        $ids = collect($this->as($this->admin)->getJson('/api/v1/admin/collection-routes/unrouted?date=2027-01-05&area=Dhanmondi')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$a->id, $missing->id, $b->id], $ids->all());

        $data = $this->createRoute([$missing, $a, $b])->assertCreated()->json('data');
        $this->assertSame('draft', $data['status']);
        $this->assertSame([$a->id, $b->id, $missing->id], array_column(array_column($data['stops'], 'pickup'), 'id'));
        $this->assertTrue($data['stops'][2]['location_missing']);
        $this->assertNull($data['stops'][2]['planned_arrival_at']);
        $this->assertNull($data['stops'][2]['navigate_url']);
        $this->assertSame('https://www.google.com/maps/dir/?api=1&destination=23.7461000,90.3742000', $data['stops'][0]['navigate_url']);
        $this->assertStringContainsString('not real roads', $data['estimate_note']);

        // Arrival times: from the slot start (08:00), travel + 6 service minutes per stop.
        $first = Carbon::parse($data['stops'][0]['planned_arrival_at'])->setTimezone('Asia/Dhaka');
        $second = Carbon::parse($data['stops'][1]['planned_arrival_at'])->setTimezone('Asia/Dhaka');
        $this->assertTrue($first->between(Carbon::parse('2027-01-05 08:00', 'Asia/Dhaka'), Carbon::parse('2027-01-05 08:05', 'Asia/Dhaka')), $first);
        $this->assertGreaterThanOrEqual(6, $first->diffInMinutes($second));
        $this->assertGreaterThan(0, $data['planned_distance_km']);

        // The routed pickups are no longer offered; the one in another district never was.
        $left = collect($this->as($this->admin)->getJson('/api/v1/admin/collection-routes/unrouted?date=2027-01-05')->json('data'))->pluck('id')->all();
        $this->assertSame([$elsewhere->id], $left);
    }

    public function test_arrivals_outside_the_slot_or_operating_hours_are_warned_about(): void
    {
        $a = $this->pickup(23.7461, 90.3742);
        $far = $this->pickup(23.8100, 90.4200); // ~10 km on: well past 10:00 at 20 km/h
        $id = $this->createRoute([$a, $far], ['planned_start_at' => '2027-01-05T09:40:00+06:00'])->assertCreated()->json('data.id');

        $preview = $this->as($this->admin)->getJson("/api/v1/admin/collection-routes/{$id}/optimize")->assertOk()->json('data');
        $this->assertTrue($preview['estimate']);
        $warnings = collect($preview['stops'])->firstWhere('id', CollectionRouteStop::where('collection_request_id', $far->id)->value('id'))['warnings'];
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('outside the pickup slot 08:00–10:00', $warnings[0]);
    }

    public function test_a_pickup_can_be_on_only_one_active_route(): void
    {
        $p = $this->pickup();
        $this->createRoute([$p])->assertCreated();

        // A second staff member tries to add the same pickup.
        $other = $this->userWithRole(RoleSlug::Admin);
        $this->forgetAuthenticatedUser();
        $this->as($other)->postJson('/api/v1/admin/collection-routes', ['service_date' => '2027-01-05', 'collection_request_ids' => [$p->id]])
            ->assertUnprocessable()->assertJsonValidationErrors("collection_request_ids.{$p->id}");
        $this->assertSame(1, CollectionRoute::count());

        // The database refuses it too, even if two saves race past the check.
        $route = CollectionRoute::create(['name' => 'Race', 'service_date' => '2027-01-05']);
        $this->expectException(UniqueConstraintViolationException::class);
        (new CollectionRouteStop(['position' => 1]))->forceFill(['collection_route_id' => $route->id, 'collection_request_id' => $p->id, 'active_request_id' => $p->id])->save();
    }

    public function test_assignment_is_all_or_nothing_and_vehicle_capacity_still_applies(): void
    {
        $small = Vehicle::factory()->create(['vehicle_type' => 'van', 'capacity' => 10]);
        $a = $this->pickup(23.7461, 90.3742);
        $b = $this->pickup(23.7500, 90.3800);
        $id = $this->createRoute([$a, $b])->assertCreated()->json('data.id');

        // 6 kg + 6 kg does not fit a 10 kg van: the second pickup fails, so nothing changes.
        $res = $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $small->id])
            ->assertUnprocessable();
        $stopB = CollectionRouteStop::where('collection_request_id', $b->id)->value('id');
        $this->assertStringContainsString($b->request_code, $res->json("errors.stops\\.{$stopB}.0") ?? $res->json('errors')["stops.{$stopB}"][0]);
        $this->assertStringContainsString('can carry 10 kg', $res->json('errors')["stops.{$stopB}"][0]);
        $this->assertSame(0, Collection::count());
        $this->assertSame(CollectionRequestStatus::Scheduled, $a->fresh()->status);
        $this->assertSame(RouteStatus::Draft, CollectionRoute::find($id)->status);
        Notification::assertNothingSent();

        // With the truck every pickup is assigned through the normal assignment service.
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id])
            ->assertOk()->assertJsonPath('data.status', 'assigned');
        $this->assertSame(2, Collection::where('collector_id', $this->collector->id)->where('vehicle_id', $this->vehicle->id)->count());
        $this->assertSame(CollectionRequestStatus::Assigned, $a->fresh()->status);
        $this->assertSame(0, CollectionRouteStop::whereNull('collection_id')->count());
        $this->assertTrue($this->collector->user->appNotifications()->where('data->event', 'route_assigned')->exists());
    }

    public function test_collector_limits_still_apply_to_routes(): void
    {
        config(['ecocycle.collection.collector_max_per_slot' => 1]);
        $id = $this->createRoute([$this->pickup(), $this->pickup(23.75, 90.38)])->assertCreated()->json('data.id');

        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $this->vehicle->id])
            ->assertUnprocessable()->assertJsonValidationErrors('stops');
        $this->assertSame(0, Collection::count());
    }

    public function test_optimize_shows_before_and_after_and_staff_accept_it(): void
    {
        // Along a line north of the depot, given in a zig-zag order.
        $far = $this->pickup(23.7700, 90.3700);
        $near = $this->pickup(23.7500, 90.3700);
        $mid = $this->pickup(23.7600, 90.3700);
        $route = CollectionRoute::find($this->createRoute([$far, $near, $mid])->assertCreated()->json('data.id'));
        $before = (float) $route->planned_distance_km;

        $p = $this->as($this->admin)->getJson("/api/v1/admin/collection-routes/{$route->id}/optimize")->assertOk()->json('data');
        $this->assertTrue($p['improved']);
        $this->assertLessThan($p['before']['distance_km'], $p['after']['distance_km']);
        $order = CollectionRouteStop::whereIn('collection_request_id', [$near->id, $mid->id, $far->id])->get()->keyBy('collection_request_id');
        $this->assertSame([$order[$near->id]->id, $order[$mid->id]->id, $order[$far->id]->id], $p['stop_ids']);
        // A preview saves nothing.
        $this->assertSame($before, (float) $route->fresh()->planned_distance_km);

        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$route->id}/reorder", ['stop_ids' => $p['stop_ids']])->assertOk();
        $this->assertEqualsWithDelta($p['after']['distance_km'], (float) $route->fresh()->planned_distance_km, 0.01);
        $this->assertLessThan($before, (float) $route->fresh()->planned_distance_km);

        // Optimising the already optimal order changes nothing.
        $again = $this->as($this->admin)->getJson("/api/v1/admin/collection-routes/{$route->id}/optimize")->json('data');
        $this->assertFalse($again['improved']);
        $this->assertSame($p['stop_ids'], $again['stop_ids']);
    }

    public function test_a_collector_sees_only_their_own_assigned_routes(): void
    {
        $route = $this->assignedRoute([$this->pickup()]);
        $draft = CollectionRoute::find($this->createRoute([$this->pickup(23.75, 90.38)], ['collector_id' => $this->collector->id])->json('data.id'));
        $other = $this->collectorProfile();

        $this->as($this->collector->user)->getJson("/api/v1/collector/routes/{$route->id}")->assertOk();
        $this->as($this->collector->user)->getJson("/api/v1/collector/routes/{$draft->id}")->assertNotFound(); // a draft is not theirs yet
        $this->as($other->user)->getJson("/api/v1/collector/routes/{$route->id}")->assertNotFound();
        $this->as($other->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertNotFound();
        $this->pickupDay();
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();
        $this->position($route, [], $other->user)->assertNotFound();

        $this->assertSame([$route->id], collect($this->as($this->collector->user)->getJson('/api/v1/collector/routes?scope=today')->json('data'))->pluck('id')->all());
        $this->assertSame([], $this->as($other->user)->getJson('/api/v1/collector/routes?scope=today')->json('data'));
    }

    public function test_the_route_uses_the_existing_pickup_flow_and_finishing_needs_reasons(): void
    {
        [$a, $b, $c] = [$this->pickup(23.7461, 90.3742), $this->pickup(23.7500, 90.3800), $this->pickup(23.7550, 90.3850)];
        $route = $this->assignedRoute([$a, $b, $c]);
        [$sa, $sb, $sc] = $this->stops($route);

        // Not before the service day.
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertUnprocessable();
        $this->pickupDay('08:00');
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');
        // The first stop's run is on the way, and its resident was told (the existing STEP 10 notice).
        $this->assertSame(CollectionStatus::EnRoute, Collection::find($sa->collection_id)->collection_status);
        $this->assertSame(1, $this->resident->appNotifications()->where('data->event', 'collector_on_the_way')->where('data->collection_request_id', $a->id)->count());

        $this->stopAction($route, $sa, 'arrived')->assertOk()->assertJsonPath('data.stops.0.status', 'arrived');
        // Collected needs the STEP 11 proof: weight + photo.
        $this->stopAction($route, $sa, 'collected', ['actual_weight' => 5.5])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->stopAction($route, $sa, 'collected', ['actual_weight' => 5.5, 'photo' => UploadedFile::fake()->image('p.jpg', 640, 480), 'latitude' => 23.7461, 'longitude' => 90.3742])
            ->assertOk()->assertJsonPath('data.stops.0.status', 'done');
        $runA = Collection::find($sa->collection_id);
        $this->assertSame(CollectionStatus::Collected, $runA->collection_status);
        $this->assertSame('pending', $runA->verification_status->value);
        $this->assertSame(CollectionRequestStatus::Completed, $a->fresh()->status);
        // … and the next stop is on the way.
        $this->assertSame(CollectionStatus::EnRoute, Collection::find($sb->collection_id)->collection_status);

        // Skip needs a reason; it is recorded as a missed pickup.
        $this->stopAction($route, $sb, 'skip')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->stopAction($route, $sb, 'skip', ['reason' => 'Gate locked, no answer'])->assertOk()->assertJsonPath('data.stops.1.status', 'skipped');
        $this->assertSame(CollectionStatus::Missed, Collection::find($sb->collection_id)->collection_status);
        $this->assertSame('Gate locked, no answer', $sb->fresh()->skip_reason);

        // Finish is blocked while a stop is open, unless it gets a reason.
        $this->as($this->collector->user)->postJson("/api/v1/collector/routes/{$route->id}/finish")->assertUnprocessable()->assertJsonValidationErrors("reasons.{$sc->id}");
        $this->as($this->collector->user)->postJson("/api/v1/collector/routes/{$route->id}/finish", ['reasons' => [$sc->id => 'Vehicle full']])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('skipped', $sc->fresh()->status->value);
        $this->assertSame(CollectionRequestStatus::Missed, $c->fresh()->status);
        $this->assertSame(0, CollectionRouteStop::whereNotNull('active_request_id')->count());
    }

    public function test_only_pending_stops_move_on_a_route_in_progress(): void
    {
        $route = $this->assignedRoute([$this->pickup(23.7461, 90.3742), $this->pickup(23.7500, 90.3800), $this->pickup(23.7550, 90.3850)]);
        [$a, $b, $c] = $this->stops($route);
        $this->pickupDay();
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();
        $this->stopAction($route, $a, 'arrived')->assertOk();

        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$route->id}/reorder", ['stop_ids' => [$b->id, $a->id, $c->id]])->assertUnprocessable();
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$route->id}/reorder", ['stop_ids' => [$a->id, $c->id, $b->id]])->assertOk();
        $this->assertSame([$a->id, $c->id, $b->id], $route->stops()->pluck('id')->all());
        // Other changes are refused once the route has started.
        $this->as($this->admin)->putJson("/api/v1/admin/collection-routes/{$route->id}", ['name' => 'New'])->assertStatus(409);
    }

    public function test_cancelled_rescheduled_or_reassigned_pickups_leave_the_route_and_staff_are_told(): void
    {
        [$a, $b, $c] = [$this->pickup(23.7461, 90.3742), $this->pickup(23.7500, 90.3800), $this->pickup(23.7550, 90.3850)];
        $route = $this->assignedRoute([$a, $b, $c]);

        // The resident cancels one.
        $this->as($this->resident)->deleteJson("/api/v1/collection-requests/{$a->id}", ['reason' => 'Not needed'])->assertOk();
        // Staff move another to Wednesday (the collector follows, but it is no longer this route's day).
        $this->as($this->admin)->patchJson("/api/v1/admin/collections/{$b->id}/reschedule", ['requested_date' => '2027-01-06', 'pickup_time_slot_id' => $this->slot()->id])->assertOk();
        // And the third is given to another collector.
        $other = $this->collectorProfile();
        $this->as($this->admin)->patchJson("/api/v1/admin/collections/{$c->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => Vehicle::factory()->create(['vehicle_type' => 'truck'])->id])->assertOk();

        $this->assertSame(0, $route->stops()->count());
        $notes = $this->admin->appNotifications()->where('data->event', 'route_stop_removed')->pluck('message');
        $this->assertCount(3, $notes);
        $this->assertStringContainsString('cancelled', $notes->implode(' '));
        $this->assertStringContainsString('rescheduled', $notes->implode(' '));
        $this->assertStringContainsString('another collector', $notes->implode(' '));
        // They can go on another route now.
        $this->createRoute([$c])->assertCreated();
    }

    public function test_position_rules_and_the_position_is_deleted_when_sharing_ends(): void
    {
        $route = $this->assignedRoute([$this->pickup()]);
        $this->pickupDay('08:00');
        $this->position($route)->assertStatus(409); // not started

        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();
        $this->position($route, ['consent' => false])->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->position($route, ['recorded_at' => now()->subMinutes(10)->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('recorded_at');
        $this->position($route, ['accuracy' => 900])->assertUnprocessable()->assertJsonValidationErrors('accuracy');
        $this->position($route, ['latitude' => 28.61, 'longitude' => 77.21])->assertUnprocessable()->assertJsonValidationErrors('latitude'); // New Delhi
        $this->assertSame(0, RouteLivePosition::count());

        $this->position($route)->assertOk()->assertJsonPath('data.stored', true);
        $this->assertNotNull($route->fresh()->location_consent_at);
        // Only the latest position, never a history, and at most one per 20 s.
        Carbon::setTestNow(now()->addSeconds(5));
        $this->position($route, ['latitude' => 23.7430])->assertOk()->assertJsonPath('data.stored', false);
        Carbon::setTestNow(now()->addSeconds(25));
        $this->position($route, ['latitude' => 23.7440])->assertOk()->assertJsonPath('data.stored', true);
        $this->assertSame(1, RouteLivePosition::count());
        $this->assertEqualsWithDelta(23.744, (float) RouteLivePosition::first()->latitude, 1e-6);

        // Staff see it on the live map.
        $live = $this->as($this->admin)->getJson("/api/v1/admin/collection-routes/{$route->id}/live")->assertOk()->json('data');
        $this->assertFalse($live['live_position']['stale']);
        Carbon::setTestNow(now()->addMinutes(4));
        $this->assertTrue($this->as($this->admin)->getJson("/api/v1/admin/collection-routes/{$route->id}/live")->json('data.live_position.stale'));

        // Stop: the row is deleted.
        $this->as($this->collector->user)->deleteJson("/api/v1/collector/routes/{$route->id}/position")->assertOk();
        $this->assertSame(0, RouteLivePosition::count());
        $this->assertNull($route->fresh()->location_consent_at);

        // Finish: deleted again after sharing was turned back on.
        $this->position($route)->assertOk();
        $stop = $route->stops()->first();
        $this->as($this->collector->user)->postJson("/api/v1/collector/routes/{$route->id}/finish", ['reasons' => [$stop->id => 'Road closed']])->assertOk();
        $this->assertSame(0, RouteLivePosition::count());
        $this->position($route)->assertStatus(409);
    }

    public function test_old_positions_are_pruned(): void
    {
        $route = CollectionRoute::create(['name' => 'Old', 'service_date' => '2027-01-04']);
        (new RouteLivePosition(['latitude' => 23.75, 'longitude' => 90.37, 'recorded_at' => now()->subHours(3)]))->forceFill(['collection_route_id' => $route->id])->save();
        $fresh = CollectionRoute::create(['name' => 'New', 'service_date' => '2027-01-04']);
        (new RouteLivePosition(['latitude' => 23.75, 'longitude' => 90.37, 'recorded_at' => now()->subMinutes(10)]))->forceFill(['collection_route_id' => $fresh->id])->save();

        $this->artisan('ecocycle:prune-route-positions')->assertSuccessful();
        $this->assertSame([$fresh->id], RouteLivePosition::pluck('collection_route_id')->all());
    }

    public function test_residents_see_only_their_own_pickup_and_never_the_position_or_route(): void
    {
        $neighbour = $this->userWithRole(RoleSlug::Resident);
        $theirs = $this->pickup(23.7461, 90.3742, [], $neighbour);
        $mine = $this->pickup(23.7500, 90.3800);
        $route = $this->assignedRoute([$theirs, $mine]);

        $this->as($this->resident)->getJson("/api/v1/collection-requests/{$theirs->id}/tracking")->assertNotFound();
        $planned = $this->as($this->resident)->getJson("/api/v1/collection-requests/{$mine->id}/tracking")->assertOk()->json('data');
        $this->assertSame('planned', $planned['status']);
        $this->assertSame(1, $planned['stops_before']);

        $this->pickupDay('08:00');
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();
        $this->position($route, ['latitude' => 23.7455, 'longitude' => 90.3740])->assertOk();

        $res = $this->as($this->resident)->getJson("/api/v1/collection-requests/{$mine->id}/tracking")->assertOk();
        $data = $res->json('data');
        $this->assertSame('on_the_way', $data['status']);
        $this->assertSame(1, $data['stops_before']);
        $this->assertFalse($data['location_stale']);
        $this->assertNotNull($data['eta_from']);
        $this->assertTrue(Carbon::parse($data['eta_to'])->gt(Carbon::parse($data['eta_from'])));
        // No coordinates, no route, no other addresses.
        $body = $res->getContent();
        foreach (['latitude', 'longitude', '23.745', '90.374', 'stops"', 'route_code', $theirs->request_code] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        // An old position: "not updated recently", times from the plan.
        Carbon::setTestNow(now()->addMinutes(5));
        $this->assertTrue($this->as($this->resident)->getJson("/api/v1/collection-requests/{$mine->id}/tracking")->json('data.location_stale'));
    }

    public function test_the_resident_is_told_once_when_the_collector_is_about_15_minutes_away(): void
    {
        $p = $this->pickup(23.7461, 90.3742);
        $route = $this->assignedRoute([$p]);
        $this->pickupDay('08:00');
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();

        // ~20 km away: too far for the notice.
        $this->position($route, ['latitude' => 23.92, 'longitude' => 90.37])->assertOk();
        $this->assertSame(0, $this->resident->appNotifications()->where('data->event', 'collector_nearby')->count());

        foreach ([25, 50, 75] as $seconds) {
            Carbon::setTestNow(Carbon::parse('2027-01-05 08:00', 'Asia/Dhaka')->addSeconds($seconds));
            $this->position($route, ['latitude' => 23.7480, 'longitude' => 90.3750])->assertOk();
        }
        $this->assertSame(1, $this->resident->appNotifications()->where('data->event', 'collector_nearby')->count());
        $this->assertSame(1, $this->resident->appNotifications()->where('data->event', 'collector_on_the_way')->count());
        $this->assertNotNull($route->stops()->first()->notified_near_at);
    }

    public function test_on_time_rate_counts_only_measured_stops(): void
    {
        $route = CollectionRoute::create(['name' => 'Done', 'service_date' => '2027-01-05']);
        $route->forceFill(['status' => RouteStatus::Completed, 'collector_id' => $this->collector->id])->save();
        // Slot 08:00–10:00 Dhaka, tolerance 10 minutes.
        foreach (['09:00' => 'on time', '10:08' => 'on time (tolerance)', '10:30' => 'late', '07:30' => 'early', null => 'not measured'] as $time => $label) {
            $p = $this->pickup();
            (new CollectionRouteStop(['position' => 1]))->forceFill([
                'collection_route_id' => $route->id, 'collection_request_id' => $p->id, 'status' => $time ? 'done' : 'skipped',
                'arrived_at' => $time ? Carbon::parse("2027-01-05 {$time}", 'Asia/Dhaka')->utc() : null,
            ])->save();
        }
        $this->forgetAuthenticatedUser();

        $s = $this->as($this->admin)->getJson('/api/v1/admin/collection-routes/statistics?from=2027-01-01&to=2027-01-31')->assertOk()->json('data');
        $this->assertSame(['stops' => 5, 'measured' => 4, 'on_time' => 2, 'early' => 1, 'late' => 1, 'not_measured' => 1, 'on_time_rate' => 50], $s['totals']);
        $this->assertSame($this->collector->id, $s['by_collector'][0]['id']);
        $this->assertSame('Dhaka · Dhanmondi', $s['by_area'][0]['label']);
        $this->assertSame(0, $this->as($this->admin)->getJson('/api/v1/admin/collection-routes/statistics?from=2027-02-01&to=2027-02-28')->json('data.totals.stops'));
    }

    public function test_a_template_makes_one_draft_route_per_date_and_editing_it_leaves_old_routes(): void
    {
        $a = $this->pickup(23.7461, 90.3742);
        $b = $this->pickup(23.7500, 90.3800);
        $this->pickup(22.36, 91.82, ['district' => 'Chattogram', 'area' => 'Panchlaish']);

        $id = $this->as($this->admin)->postJson('/api/v1/admin/collection-routes/templates', [
            'name' => 'Dhanmondi weekday mornings', 'weekdays' => [2, 3], 'pickup_time_slot_id' => $this->slot()->id,
            'preferred_collector_id' => $this->collector->id, 'preferred_vehicle_id' => $this->vehicle->id,
            'start_label' => 'Depot', 'start_latitude' => 23.74, 'start_longitude' => 90.37,
            'areas' => [['district' => 'Dhaka', 'area' => 'Dhanmondi']],
        ])->assertCreated()->json('data.id');

        $this->as($this->admin)->postJson("/api/v1/admin/collection-routes/templates/{$id}/generate", ['date' => '2027-01-04'])->assertUnprocessable(); // Monday
        $made = $this->as($this->admin)->postJson("/api/v1/admin/collection-routes/templates/{$id}/generate", ['date' => '2027-01-05'])->assertCreated()->json('data');
        $this->assertTrue($made['created']);
        $this->assertSame('draft', $made['status']);
        $this->assertSame($this->collector->id, $made['collector']['id']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column(array_column($made['stops'], 'pickup'), 'id'));

        $again = $this->as($this->admin)->postJson("/api/v1/admin/collection-routes/templates/{$id}/generate", ['date' => '2027-01-05'])->assertOk()->json('data');
        $this->assertFalse($again['created']);
        $this->assertSame($made['id'], $again['id']);
        $this->assertSame(1, CollectionRoute::count());

        $this->as($this->admin)->putJson("/api/v1/admin/collection-routes/templates/{$id}", ['name' => 'Renamed', 'start_latitude' => 23.80, 'start_longitude' => 90.40])->assertOk();
        $route = CollectionRoute::find($made['id']);
        $this->assertSame('Dhanmondi weekday mornings', $route->name);
        $this->assertEqualsWithDelta(23.74, (float) $route->start_latitude, 1e-6);
        $this->assertSame('Renamed', RouteTemplate::find($id)->name);
    }

    public function test_staff_cancel_a_route_and_its_pickups_are_free_again(): void
    {
        $p = $this->pickup();
        $route = $this->assignedRoute([$p]);
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$route->id}/cancel")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as($this->admin)->patchJson("/api/v1/admin/collection-routes/{$route->id}/cancel", ['reason' => 'Truck broke down'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        // The pickup keeps its collector, and can be routed again.
        $this->assertSame(CollectionRequestStatus::Assigned, $p->fresh()->status);
        $this->assertSame([$p->id], collect($this->as($this->admin)->getJson('/api/v1/admin/collection-routes/unrouted?date=2027-01-05')->json('data'))->pluck('id')->all());
        $this->assertTrue($this->collector->user->appNotifications()->where('data->event', 'route_cancelled')->exists());
    }

    public function test_the_existing_single_assignment_still_works_beside_routes(): void
    {
        // Sanity: CollectionAssignmentService::assign() is unchanged for single pickups.
        app(CollectionAgentService::class)->assignVehicle($this->collector, $this->vehicle);
        $p = $this->pickup();
        $this->as($this->admin)->patchJson("/api/v1/admin/collections/{$p->id}/assign", ['collector_id' => $this->collector->id])->assertOk();
        $this->assertSame($this->vehicle->id, Collection::where('collection_request_id', $p->id)->value('vehicle_id'));
    }

    public function test_routes_are_pushed_live_to_staff_and_the_collector_and_residents_only_get_a_refresh(): void
    {
        $neighbour = $this->userWithRole(RoleSlug::Resident);
        $mine = $this->pickup(23.7461, 90.3742);
        $theirs = $this->pickup(23.7500, 90.3800, [], $neighbour);
        $route = $this->assignedRoute([$mine, $theirs]);
        $this->pickupDay('08:00');
        $this->as($this->collector->user)->patchJson("/api/v1/collector/routes/{$route->id}/start")->assertOk();

        Event::fake([RouteChanged::class, PickupTrackingChanged::class]);
        $this->position($route, ['latitude' => 23.7450, 'longitude' => 90.3730])->assertOk();

        // One push for the route, to staff and the route's collector, with the position.
        Event::assertDispatchedTimes(RouteChanged::class, 1);
        Event::assertDispatched(RouteChanged::class, function (RouteChanged $e) use ($route) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $e->routeId === $route->id && $e->parts === ['route', 'position']
                && $channels === ['private-collection-routes', 'private-users.'.$this->collector->user_id]
                && abs($e->broadcastWith()['live_position']['latitude'] - 23.745) < 1e-6
                && $e->broadcastAs() === 'route.changed';
        });
        // Each resident: only "refresh my tracking", with no coordinates or route.
        Event::assertDispatched(PickupTrackingChanged::class, fn (PickupTrackingChanged $e) => $e->residentUserId === $this->resident->id && $e->collectionRequestId === $mine->id);
        Event::assertDispatched(PickupTrackingChanged::class, fn (PickupTrackingChanged $e) => $e->residentUserId === $neighbour->id
            && $e->broadcastWith() === ['collection_request_id' => $theirs->id] && $e->broadcastOn()->name === 'private-users.'.$neighbour->id);

        // A rejected position pushes nothing.
        Event::fake([RouteChanged::class, PickupTrackingChanged::class]);
        $this->position($route, ['latitude' => 28.6, 'longitude' => 77.2])->assertUnprocessable();
        Event::assertNotDispatched(RouteChanged::class);
    }

    public function test_only_route_managers_can_join_the_live_routes_channel(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's',
            'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        $body = ['socket_id' => '1234.5678', 'channel_name' => 'private-collection-routes'];

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/broadcasting/auth', $body)->assertOk();
        foreach ([$this->collector->user, $this->resident] as $user) {
            $this->forgetAuthenticatedUser();
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/broadcasting/auth', $body)->assertForbidden();
        }
    }
}
