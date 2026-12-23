<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Models\Collection;
use App\Models\Collector;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\WasteReport;
use App\Services\CollectionAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 12: odometer rules, collector logs, documents and one availability answer everywhere. */
class VehicleLogsAndAvailabilityTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $admin;

    private Collector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local', ['serve' => true]);
        $this->setUpCollections(); // Monday 2027-01-04 09:00 Dhaka
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = $this->collectorProfile();
    }

    private function asAdmin(): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($this->admin);
    }

    private function asCollector(?Collector $c = null): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor(($c ?? $this->collector)->user);
    }

    private function vehicle(array $attributes = []): Vehicle
    {
        $vehicle = Vehicle::factory()->create($attributes + ['vehicle_type' => 'van', 'capacity' => 1500, 'energy_type' => 'diesel']);
        $this->forgetAuthenticatedUser();

        return $vehicle;
    }

    private function fuel(Vehicle $v, string $at, float $km, array $extra = []): TestResponse
    {
        return $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/fuel-logs", $extra + ['filled_at' => Carbon::parse($at, 'Asia/Dhaka')->toIso8601String(), 'quantity' => 10, 'unit_price' => 112.5, 'odometer_km' => $km]);
    }

    public function test_odometer_must_fit_between_neighbours_and_voiding_recalculates(): void
    {
        $v = $this->vehicle();
        $this->fuel($v, '2027-01-01 09:00', 1000)->assertCreated()->assertJsonPath('data.total_cost', 1125)->assertJsonPath('data.unit', 'litre');
        $this->fuel($v, '2027-01-03 09:00', 1200)->assertCreated();
        // Lower than an earlier reading.
        $this->fuel($v, '2027-01-04 08:00', 1100)->assertUnprocessable()->assertJsonValidationErrors('odometer_km');
        // Saved late (between the two): must fit between them, not only below the latest.
        $this->fuel($v, '2027-01-02 09:00', 1300)->assertUnprocessable()->assertJsonValidationErrors('odometer_km');
        $late = $this->fuel($v, '2027-01-02 09:00', 1100)->assertCreated()->json('data.id');
        $this->assertSame(1200.0, (float) $v->refresh()->odometer_km);

        // A trip that ends below a later reading is fine; above it is not.
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/usage-logs", ['started_at' => '2027-01-03T04:00:00Z', 'ended_at' => '2027-01-03T06:00:00Z', 'start_odometer_km' => 1200, 'end_odometer_km' => 1250])
            ->assertCreated();
        $this->assertSame(1250.0, (float) $v->refresh()->odometer_km);
        $this->fuel($v, '2027-01-03 18:00', 1240)->assertUnprocessable();

        // Voiding recalculates the odometer from what is left.
        $trip = $v->usageLogs()->first();
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$v->id}/usage-logs/{$trip->id}/void", ['reason' => 'Wrong vehicle'])->assertOk()->assertJsonPath('data.voided', true);
        $this->assertSame(1200.0, (float) $v->refresh()->odometer_km);
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$v->id}/fuel-logs/{$late}/void", ['reason' => 'x'])->assertUnprocessable();
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$v->id}/fuel-logs/{$late}/void", ['reason' => 'Duplicate receipt'])->assertOk();
        $this->assertSame(3, $v->fuelLogs()->count()); // never deleted
    }

    public function test_full_tank_efficiency_and_manual_vehicles(): void
    {
        $v = $this->vehicle();
        $this->fuel($v, '2027-01-01 09:00', 1000, ['is_full_tank' => true, 'quantity' => 40])->assertCreated();
        $this->fuel($v, '2027-01-02 09:00', 1100, ['is_full_tank' => false, 'quantity' => 10])->assertCreated();
        $this->fuel($v, '2027-01-03 09:00', 1300, ['is_full_tank' => true, 'quantity' => 30])->assertCreated();
        $logs = $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$v->id}/fuel-logs")->assertOk()->json('data');
        // 300 km on the 40 litres bought after the first full tank.
        $this->assertSame(7.5, $logs[0]['km_per_unit']);
        $this->assertNull($logs[2]['km_per_unit']);

        $rickshaw = $this->vehicle(['vehicle_type' => 'rickshaw_van', 'energy_type' => 'manual', 'capacity' => 300]);
        $this->fuel($rickshaw, '2027-01-03 09:00', 10)->assertUnprocessable()->assertJsonValidationErrors('vehicle');
        // No odometer needed for a manual vehicle's trip.
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$rickshaw->id}/usage-logs", ['started_at' => '2027-01-03T04:00:00Z', 'ended_at' => '2027-01-03T06:00:00Z', 'purpose' => 'collection'])->assertCreated();
        // A motor vehicle needs it.
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/usage-logs", ['started_at' => '2027-01-03T04:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('start_odometer_km');
    }

    public function test_collectors_log_only_their_current_vehicle_and_correct_for_24_hours(): void
    {
        $mine = $this->vehicle();
        $other = $this->vehicle();
        app(CollectionAgentService::class)->assignVehicle($this->collector, $mine);
        $this->forgetAuthenticatedUser();

        $id = $this->asCollector()->postJson('/api/v1/collector/vehicle/fuel-logs', ['quantity' => 20, 'unit_price' => 110, 'odometer_km' => 500, 'is_full_tank' => true])
            ->assertCreated()->assertJsonPath('data.total_cost', 2200)->json('data.id');
        $trip = $this->asCollector()->postJson('/api/v1/collector/vehicle/trips', ['start_odometer_km' => 500, 'purpose' => 'collection'])->assertCreated()->json('data.id');
        $this->asCollector()->postJson('/api/v1/collector/vehicle/trips', ['start_odometer_km' => 500])->assertStatus(409); // one open trip
        $this->asCollector()->patchJson("/api/v1/collector/vehicle/trips/{$trip}/end", ['end_odometer_km' => 480])->assertUnprocessable();
        $this->asCollector()->patchJson("/api/v1/collector/vehicle/trips/{$trip}/end", ['end_odometer_km' => 540])->assertOk()->assertJsonPath('data.distance_km', 40);

        // Correct own entry within 24 h; total recalculated on the server.
        $this->asCollector()->patchJson("/api/v1/collector/vehicle/fuel-logs/{$id}", ['quantity' => 21, 'total_cost' => 1])->assertUnprocessable();
        $this->asCollector()->patchJson("/api/v1/collector/vehicle/fuel-logs/{$id}", ['quantity' => 21])->assertOk()->assertJsonPath('data.total_cost', 2310);
        Carbon::setTestNow(now()->addHours(25));
        $this->asCollector()->patchJson("/api/v1/collector/vehicle/fuel-logs/{$id}", ['quantity' => 22])->assertStatus(409);

        // Another collector cannot touch it; nobody logs for a vehicle that is not theirs.
        $stranger = $this->collectorProfile();
        $this->asCollector($stranger)->patchJson("/api/v1/collector/vehicle/fuel-logs/{$id}", ['quantity' => 1])->assertNotFound();
        $this->asCollector($stranger)->postJson('/api/v1/collector/vehicle/fuel-logs', ['quantity' => 1, 'unit_price' => 1, 'odometer_km' => 600])->assertNotFound();
        app(CollectionAgentService::class)->assignVehicle($stranger, $other);
        $this->asCollector($stranger)->getJson('/api/v1/collector/vehicle')->assertOk()->assertJsonPath('data.vehicle.id', $other->id);
        $this->asCollector($stranger)->getJson('/api/v1/collector/vehicle/logs')->assertOk()->assertJsonCount(0, 'data.fuel');
    }

    public function test_document_states_and_the_expired_document_switch(): void
    {
        $v = $this->vehicle();
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$v->id}/documents")->assertOk()
            ->assertJsonPath('data.summary.overall', 'missing')->assertJsonPath('data.summary.blocking', false);

        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/documents", ['type' => 'registration', 'starts_on' => '2026-01-01'])->assertCreated()->assertJsonPath('data.state', 'valid'); // no expiry
        $ins = $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/documents", ['type' => 'insurance', 'starts_on' => '2026-01-01', 'expires_on' => '2027-01-01', 'cost' => 12000])
            ->assertCreated()->assertJsonPath('data.state', 'expired')->json('data.id');
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$v->id}/documents")->assertJsonPath('data.summary.overall', 'expired')->assertJsonPath('data.summary.blocking', true);

        // Blocks a NEW assignment...
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/assign", ['collector_id' => $this->collector->id])->assertUnprocessable()
            ->assertJsonPath('errors.vehicle_id.0', 'Insurance expired on 2027-01-01.');
        // ...unless switched off.
        config(['ecocycle.vehicles.block_expired_documents' => false]);
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/assign", ['collector_id' => $this->collector->id])->assertOk();
        config(['ecocycle.vehicles.block_expired_documents' => true]);

        // Renewal is a new row; the old one stays as history.
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/documents/{$ins}/renew", ['starts_on' => '2027-01-02', 'expires_on' => '2027-01-20'])->assertCreated()
            ->assertJsonPath('data.type', 'insurance')->assertJsonPath('data.state', 'expiring_soon');
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$v->id}/documents/{$ins}/renew", ['expires_on' => '2028-01-01'])->assertStatus(409);
        $this->assertSame(2, VehicleDocument::where('vehicle_id', $v->id)->where('type', 'insurance')->count());
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$v->id}/documents")->assertJsonPath('data.summary.overall', 'expiring_soon');
    }

    public function test_pickup_assignment_uses_the_same_availability_answer(): void
    {
        $van = $this->vehicle();
        VehicleDocument::forceCreate(['vehicle_id' => $van->id, 'type' => 'insurance', 'expires_on' => '2027-01-01', 'cost' => 0]);
        $this->forgetAuthenticatedUser();
        $request = $this->booked();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $van->id])
            ->assertUnprocessable()->assertJsonPath('errors.vehicle_id.0', 'Insurance expired on 2027-01-01.');

        $row = collect($this->asAdmin()->getJson('/api/v1/admin/collection-scheduling/options?date=2027-01-05&pickup_time_slot_id='.$this->slot()->id)->json('data.vehicles'))->firstWhere('id', $van->id);
        $this->assertFalse($row['available']);
        $this->assertSame('Insurance expired on 2027-01-01.', $row['unavailable_reason']);
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$van->id}/availability?date=2027-01-05&pickup_time_slot_id=".$this->slot()->id)
            ->assertJsonPath('data.available', false)->assertJsonPath('data.reasons.0', 'Insurance expired on 2027-01-01.');

        // A missing document is only a warning: a vehicle with no papers still works.
        $plain = $this->vehicle();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $this->collector->id, 'vehicle_id' => $plain->id])->assertOk();
        // Another collector cannot take the same vehicle in the same slot.
        $other = $this->collectorProfile();
        $second = $this->booked(['estimated_quantity' => 2]);
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$second->id}/schedule")->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$second->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $plain->id])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        // Existing assignments stay when a document expires later; reassigning the collector keeps the vehicle.
        VehicleDocument::forceCreate(['vehicle_id' => $plain->id, 'type' => 'registration', 'expires_on' => '2027-01-02', 'cost' => 0]);
        $this->forgetAuthenticatedUser();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $other->id])->assertOk();
        $this->assertSame($plain->id, Collection::where('collection_request_id', $request->id)->value('vehicle_id'));
    }

    public function test_cleanup_assignment_uses_the_same_availability_answer(): void
    {
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $report = WasteReport::factory()->approved()->for($this->userWithRole(RoleSlug::Resident))->create();
        $second = WasteReport::factory()->approved()->for($this->userWithRole(RoleSlug::Resident))->create();
        $broken = $this->vehicle(['current_status' => 'maintenance']);
        $truck = $this->vehicle(['vehicle_type' => 'truck']);

        $this->asAdmin()->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $agent->id, 'vehicle_id' => $broken->id])
            ->assertUnprocessable()->assertJsonPath('errors.vehicle_id.0', "{$broken->vehicle_code} is in maintenance.");
        $at = Carbon::parse('2027-01-05 10:00', 'Asia/Dhaka')->toIso8601String();
        $this->asAdmin()->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $report->id, 'collector_id' => $agent->id, 'vehicle_id' => $truck->id, 'scheduled_at' => $at])->assertCreated();

        // Another collector, overlapping time: blocked with the reason; the options say so too.
        $otherAgent = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->asAdmin()->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $second->id, 'collector_id' => $otherAgent->id, 'vehicle_id' => $truck->id,
            'scheduled_at' => Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka')->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $row = collect($this->asAdmin()->getJson('/api/v1/admin/cleanup-assignments/options?scheduled_at='.urlencode(Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka')->toIso8601String()))->json('data.vehicles'))->firstWhere('id', $truck->id);
        $this->assertFalse($row['available']);
        $this->assertStringContainsString('cleanup', $row['unavailable_reason']);
        // Later that day it is free again.
        $this->asAdmin()->postJson('/api/v1/admin/cleanup-assignments', ['waste_report_id' => $second->id, 'collector_id' => $otherAgent->id, 'vehicle_id' => $truck->id,
            'scheduled_at' => Carbon::parse('2027-01-05 15:00', 'Asia/Dhaka')->toIso8601String()])->assertCreated();
    }
}
