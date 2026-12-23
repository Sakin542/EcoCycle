<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\RoleSlug;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\Collection;
use App\Models\Collector;
use App\Models\CollectorVehicleAssignment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Services\CollectionAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 12: registration, access, assignment, maintenance, archive and retire. */
class VehicleManagementTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local', ['serve' => true]);
        $this->setUpCollections();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    private function asAdmin(): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($this->admin);
    }

    private function vehicle(array $attributes = []): Vehicle
    {
        $vehicle = Vehicle::factory()->create($attributes + ['vehicle_type' => 'van', 'capacity' => 1500, 'energy_type' => 'diesel']);
        $this->forgetAuthenticatedUser();

        return $vehicle;
    }

    public function test_each_role_gets_only_its_vehicle_access(): void
    {
        $vehicle = $this->vehicle();
        foreach ([RoleSlug::Resident, RoleSlug::RecyclingCenterManager, RoleSlug::CollectionAgent] as $role) {
            $this->forgetAuthenticatedUser();
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/vehicles')->assertForbidden();
            $this->getJson("/api/v1/admin/vehicles/{$vehicle->id}")->assertForbidden();
            $this->getJson('/api/v1/admin/vehicles/cost-report')->assertForbidden();
            $this->postJson('/api/v1/admin/vehicles', ['registration_number' => 'X 1', 'vehicle_type' => 'van', 'capacity' => 10])->assertForbidden();
        }
        foreach ([RoleSlug::Resident, RoleSlug::RecyclingCenterManager] as $role) {
            $this->forgetAuthenticatedUser();
            $this->withTokenFor($this->userWithRole($role))->getJson('/api/v1/collector/vehicle')->assertForbidden();
        }
        $this->asAdmin()->getJson('/api/v1/admin/vehicles')->assertOk();
        $this->asAdmin()->getJson('/api/v1/admin/vehicles/cost-report')->assertOk();
        $this->asAdmin()->getJson('/api/v1/admin/vehicles/summary')->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_registration_generates_codes_and_refuses_duplicates_even_archived(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => '  dhaka metro-ta  11-9999 ', 'vehicle_type' => 'truck', 'capacity' => 5000, 'energy_type' => 'diesel'])
            ->assertCreated()->assertJsonPath('data.vehicle_code', 'VEH-0001')->assertJsonPath('data.registration_number', 'DHAKA METRO-TA 11-9999')->assertJsonPath('data.status', 'available');
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'CTG 1', 'vehicle_type' => 'van', 'capacity' => 1500])
            ->assertCreated()->assertJsonPath('data.vehicle_code', 'VEH-0002');

        // Same plate, different case and spaces.
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'Dhaka Metro-TA 11-9999', 'vehicle_type' => 'van', 'capacity' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('registration_number');
        // Archived vehicles keep their code and plate.
        Vehicle::where('vehicle_code', 'VEH-0002')->first()->delete();
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'ctg 1', 'vehicle_type' => 'van', 'capacity' => 10])
            ->assertUnprocessable()->assertJsonPath('errors.registration_number.0', 'This registration number is already used by VEH-0002 (archived).');
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['vehicle_code' => 'veh-0002', 'registration_number' => 'NEW 2', 'vehicle_type' => 'van', 'capacity' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_code');
        // The next generated code skips the archived one.
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'NEW 3', 'vehicle_type' => 'van', 'capacity' => 10])
            ->assertCreated()->assertJsonPath('data.vehicle_code', 'VEH-0003');

        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'ZERO', 'vehicle_type' => 'van', 'capacity' => 0])->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->asAdmin()->postJson('/api/v1/admin/vehicles', ['registration_number' => 'S', 'vehicle_type' => 'van', 'capacity' => 5, 'current_status' => 'retired'])->assertUnprocessable();
    }

    public function test_lowering_capacity_warns_about_overloaded_future_slots(): void
    {
        $collector = $this->collectorProfile();
        $van = $this->vehicle(['capacity' => 1500]);
        app(CollectionAgentService::class)->assignVehicle($collector, $van);
        $this->forgetAuthenticatedUser();
        $request = $this->booked(['estimated_quantity' => 40]);
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id, 'vehicle_id' => $van->id])->assertOk();

        $this->asAdmin()->putJson("/api/v1/admin/vehicles/{$van->id}", ['capacity' => 30])->assertOk()
            ->assertJsonPath('data.capacity_kg', 30)
            ->assertJsonCount(1, 'data.warnings');
        $this->asAdmin()->putJson("/api/v1/admin/vehicles/{$van->id}", ['capacity' => 25])->assertOk()->assertJsonCount(1, 'data.warnings');
    }

    public function test_archive_and_retire_are_blocked_by_active_work_and_list_it(): void
    {
        $collector = $this->collectorProfile();
        $van = $this->vehicle();
        $request = $this->booked();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id, 'vehicle_id' => $van->id])->assertOk();

        $msg = $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/archive")->assertUnprocessable()->json('errors.vehicle.0');
        $this->assertStringContainsString($request->request_code, $msg);
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/retire", ['reason' => 'Engine worn out'])->assertUnprocessable();

        $free = $this->vehicle();
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$free->id}/archive")->assertOk();
        $this->assertSoftDeleted($free);
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$free->id}")->assertOk()->assertJsonPath('data.archived', true);
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$free->id}/restore")->assertOk()->assertJsonPath('data.archived', false);
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$free->id}/retire", ['reason' => 'Sold to a scrap dealer'])->assertOk()->assertJsonPath('data.status', 'retired');
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$free->id}/assign", ['collector_id' => $collector->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    }

    public function test_assigning_replacing_and_releasing_keep_history(): void
    {
        $first = $this->collectorProfile();
        $second = $this->collectorProfile();
        $van = $this->vehicle();

        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/assign", ['collector_id' => $first->id, 'notes' => 'Monday shift'])->assertOk()
            ->assertJsonPath('data.current_collector.id', $first->id)->assertJsonPath('data.status', 'in_service');
        // Same vehicle to someone else: staff must confirm, and see who has it.
        $r = $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/assign", ['collector_id' => $second->id])->assertStatus(409);
        $r->assertJsonPath('requires_confirmation', true)->assertJsonPath('details.current_collector.id', $first->id);
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/assign", ['collector_id' => $second->id, 'confirm' => true])->assertOk()
            ->assertJsonPath('data.current_collector.id', $second->id);
        // One current collector per vehicle, one current vehicle per collector.
        $this->assertSame(1, CollectorVehicleAssignment::whereNull('released_at')->where('vehicle_id', $van->id)->count());

        $truck = $this->vehicle(['vehicle_type' => 'truck']);
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$truck->id}/assign", ['collector_id' => $second->id])->assertStatus(409)
            ->assertJsonPath('details.collector_current_vehicle.id', $van->id);
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$truck->id}/assign", ['collector_id' => $second->id, 'confirm' => true])->assertOk();
        $this->assertSame(0, CollectorVehicleAssignment::whereNull('released_at')->where('vehicle_id', $van->id)->count());
        $this->assertSame('available', $van->refresh()->current_status->value);

        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$truck->id}/release", ['notes' => 'End of shift'])->assertOk()->assertJsonPath('data.current_collector', null);
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$truck->id}/release")->assertStatus(409);
        $history = $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$van->id}/assignments")->assertOk()->json('data');
        $this->assertCount(2, $history);
        $this->assertNotNull($history[0]['released_at']);
    }

    public function test_two_staff_cannot_hand_out_the_same_vehicle_at_once(): void
    {
        // Two hand-overs that both saw an empty vehicle: the second, run after the first
        // committed, sees the first collector under its lock and needs confirmation.
        $a = $this->collectorProfile();
        $b = $this->collectorProfile();
        $van = $this->vehicle();
        app(CollectionAgentService::class)->handOver($van, $a);
        try {
            app(CollectionAgentService::class)->handOver($van, $b);
            $this->fail('The second hand-over should need confirmation.');
        } catch (ConfirmationRequiredException $e) {
            $this->assertSame($a->id, $e->details['current_collector']['id']);
        }
        $this->assertSame(1, CollectorVehicleAssignment::whereNull('released_at')->where('vehicle_id', $van->id)->count());
    }

    public function test_only_verified_active_collectors_and_usable_vehicles_can_be_assigned(): void
    {
        $pending = $this->collectorProfile(['verification_status' => 'pending']);
        $van = $this->vehicle();
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/assign", ['collector_id' => $pending->id])->assertUnprocessable()->assertJsonValidationErrors('collector_id');

        $ok = $this->collectorProfile();
        $broken = $this->vehicle(['current_status' => 'maintenance']);
        $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$broken->id}/assign", ['collector_id' => $ok->id])->assertUnprocessable()
            ->assertJsonPath('errors.vehicle_id.0', "{$broken->vehicle_code} is in maintenance.");
    }

    public function test_maintenance_start_confirm_one_at_a_time_and_complete(): void
    {
        $collector = $this->collectorProfile();
        $van = $this->vehicle();
        app(CollectionAgentService::class)->assignVehicle($collector, $van);
        $this->forgetAuthenticatedUser();
        $request = $this->booked();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->asAdmin()->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id, 'vehicle_id' => $van->id])->assertOk();

        $job = $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/maintenance", ['type' => 'service', 'title' => 'Oil change'])->assertCreated()->json('data.id');
        $second = $this->asAdmin()->postJson("/api/v1/admin/vehicles/{$van->id}/maintenance", ['type' => 'repair', 'title' => 'Door'])->assertCreated()->json('data.id');

        // Upcoming pickup: shown, and must be confirmed.
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$job}/start")->assertStatus(409)
            ->assertJsonPath('details.upcoming_work.0.label', "Pickup {$request->request_code}");
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$job}/start", ['confirm' => true])->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->assertSame('maintenance', $van->refresh()->current_status->value);
        // The pickup keeps its vehicle: nothing is reassigned silently.
        $this->assertSame($van->id, Collection::where('collection_request_id', $request->id)->value('vehicle_id'));
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$second}/start", ['confirm' => true])->assertStatus(409);

        // Not available in any dropdown while in maintenance.
        $options = $this->asAdmin()->getJson('/api/v1/admin/collection-scheduling/options?date=2027-01-05&pickup_time_slot_id='.$this->slot()->id)->json('data.vehicles');
        $row = collect($options)->firstWhere('id', $van->id);
        $this->assertFalse($row['available']);
        $this->assertSame("{$van->vehicle_code} is in maintenance.", $row['unavailable_reason']);

        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$job}/complete", [])->assertUnprocessable()->assertJsonValidationErrors('cost');
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$job}/complete", ['cost' => 0, 'next_due_on' => '2027-03-01', 'next_due_km' => 50000])->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.cost', 0);
        // Back in service: it still has a collector.
        $this->assertSame('in_service', $van->refresh()->current_status->value);
        $this->asAdmin()->getJson("/api/v1/admin/vehicles/{$van->id}")->assertJsonPath('data.next_service.due_on', '2027-03-01');
        $this->asAdmin()->patchJson("/api/v1/admin/vehicles/{$van->id}/maintenance/{$second}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, VehicleMaintenanceRecord::where('status', 'in_progress')->count());
    }

    public function test_a_collector_sees_only_their_own_vehicle(): void
    {
        $collector = $this->collectorProfile();
        $van = $this->vehicle();
        $other = $this->vehicle();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($collector->user)->getJson('/api/v1/collector/vehicle')->assertOk()->assertJsonPath('data.vehicle', null);

        app(CollectionAgentService::class)->assignVehicle($collector, $van);
        $this->forgetAuthenticatedUser();
        $data = $this->withTokenFor($collector->user)->getJson('/api/v1/collector/vehicle')->assertOk()->json('data.vehicle');
        $this->assertSame($van->id, $data['id']);
        $this->assertArrayNotHasKey('notes', $data);
        $this->assertArrayNotHasKey('purchase_date', $data);
        // Never another vehicle's records.
        $this->withTokenFor($collector->user)->getJson("/api/v1/admin/vehicles/{$other->id}/fuel-logs")->assertForbidden();
    }
}
