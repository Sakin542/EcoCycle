<?php

namespace Tests\Feature\Database;

use App\Enums\CollectionRequestStatus;
use App\Enums\TrackingStatus;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\Collector;
use App\Models\RecyclingCenter;
use App\Models\RecyclingTransaction;
use App\Models\Vehicle;
use App\Services\CollectionAgentService;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CollectionFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_requests_get_a_unique_code_and_link_to_user_address_and_collections(): void
    {
        $request = CollectionRequest::factory()->create();
        $collection = Collection::factory()->create(['collection_request_id' => $request->id]);

        $this->assertMatchesRegularExpression('/^CR-\d{8}-[A-Z0-9]{6}$/', $request->request_code);
        $this->assertTrue($request->address->user->is($request->user));
        $this->assertTrue($request->collections->contains($collection));
        $this->assertTrue($collection->collectionRequest->is($request));
        $this->assertNotSame($request->request_code, CollectionRequest::factory()->create()->request_code);
    }

    public function test_status_and_request_code_are_not_mass_assignable(): void
    {
        $request = CollectionRequest::factory()->create();
        $request->update(['notes' => 'Ring the bell']);
        $this->assertSame('Ring the bell', $request->fresh()->notes);

        foreach (['status' => 'completed', 'request_code' => 'HACKED', 'user_id' => 1] as $field => $value) {
            try {
                $request->update([$field => $value]);
                $this->fail("{$field} was mass assignable.");
            } catch (MassAssignmentException) {
                $this->assertNotSame($value, $request->fresh()->{$field} instanceof \BackedEnum ? $request->fresh()->{$field}->value : $request->fresh()->{$field});
            }
        }

        $this->assertSame(CollectionRequestStatus::Pending, $request->fresh()->status);
    }

    public function test_open_scope_excludes_finished_requests(): void
    {
        CollectionRequest::factory()->status(CollectionRequestStatus::Assigned)->create();
        CollectionRequest::factory()->status(CollectionRequestStatus::Completed)->create();
        CollectionRequest::factory()->status(CollectionRequestStatus::Cancelled)->create();

        $this->assertSame(1, CollectionRequest::open()->count());
    }

    public function test_a_collection_links_collector_vehicle_and_an_ordered_journey(): void
    {
        $collection = Collection::factory()->collected()->create();
        $collection->trackingEvents()->create(['status' => TrackingStatus::Collected, 'recorded_at' => now()]);
        $collection->trackingEvents()->create(['status' => TrackingStatus::EnRoute, 'recorded_at' => now()->subHour()]);

        $this->assertInstanceOf(Collector::class, $collection->collector);
        $this->assertInstanceOf(Vehicle::class, $collection->vehicle);
        $this->assertSame(['en_route', 'collected'], $collection->trackingEvents->pluck('status')->map->value->all());
        $this->assertTrue($collection->collector->user->hasRole('collection_agent'));
    }

    public function test_vehicle_assignment_keeps_an_exact_history(): void
    {
        $service = app(CollectionAgentService::class);
        $alice = Collector::factory()->create();
        $bob = Collector::factory()->create();
        [$van, $truck] = Vehicle::factory()->count(2)->create();

        $service->assignVehicle($alice, $van);
        $service->assignVehicle($alice, $truck);   // Alice switches vehicle
        $service->assignVehicle($bob, $truck);     // Truck moves to Bob

        $this->assertNull($alice->currentVehicle());
        $this->assertTrue($bob->currentVehicle()->is($truck));
        $this->assertSame(2, $alice->vehicleAssignments()->count());
        $this->assertSame(0, $alice->vehicleAssignments()->current()->count());
        $this->assertSame(2, $truck->collectors()->count());
    }

    public function test_recycling_transactions_link_centre_collection_and_category(): void
    {
        $center = RecyclingCenter::factory()->create();
        $collection = Collection::factory()->collected()->create();
        $transaction = RecyclingTransaction::factory()->for($center)->create([
            'collection_id' => $collection->id, 'received_weight' => 100, 'recycled_weight' => 92, 'rejected_weight' => 8,
        ]);

        $this->assertTrue($center->recyclingTransactions->contains($transaction));
        $this->assertTrue($transaction->recyclingCenter->is($center));
        $this->assertTrue($transaction->collection->is($collection));
        $this->assertNotNull($transaction->category);
        $this->assertSame(92.0, $transaction->recoveryRate());
        $this->assertTrue($collection->recyclingTransactions->contains($transaction));
    }
}
