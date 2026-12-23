<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Notifications\WorkflowUpdateNotification;
use App\Services\CollectionSchedulingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 10: residents' collection requests and time-slot capacity. */
class CollectionRequestTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpCollections();
    }

    public function test_resident_can_create_a_request_and_track_it(): void
    {
        $item = WasteItem::factory()->for($this->category, 'category')->create();

        $response = $this->book(['waste_item_id' => $item->id, 'status' => 'completed', 'user_id' => 999])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.status_label', 'Pending approval')
            ->assertJsonPath('data.request_type', 'recyclable')
            ->assertJsonPath('data.category.id', $this->category->id)
            ->assertJsonPath('data.item.id', $item->id)
            ->assertJsonPath('data.time_slot.window', '08:00–10:00')
            ->assertJsonPath('data.special_instructions', 'Ring the bell twice.')
            ->assertJsonPath('data.can.cancel', true);

        $request = CollectionRequest::findOrFail($response->json('data.id'));
        $this->assertSame($this->resident->id, $request->user_id);
        $this->assertMatchesRegularExpression('/^CR-\d{8}-[A-Z0-9]{6}$/', $request->request_code);
        $this->assertDatabaseHas('collection_status_histories', ['collection_request_id' => $request->id, 'new_status' => 'pending', 'changed_by' => $this->resident->id]);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_submitted');

        $this->withTokenFor($this->resident);
        $this->getJson('/api/v1/collection-requests')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/v1/collection-requests/{$request->id}")->assertOk()->assertJsonCount(1, 'data.status_history');
    }

    public function test_guests_cannot_create_requests(): void
    {
        $this->postJson('/api/v1/collection-requests', $this->payload())->assertUnauthorized();
        $this->assertSame(0, CollectionRequest::count());
    }

    public function test_a_user_cannot_use_another_users_address(): void
    {
        $other = Address::factory()->create();
        $this->book(['address_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('address_id');
        $this->assertSame(0, CollectionRequest::count());
    }

    public function test_inactive_categories_and_mismatched_items_are_rejected(): void
    {
        $inactive = WasteCategory::factory()->inactive()->create();
        $this->book(['waste_category_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('waste_category_id');

        $foreign = WasteItem::factory()->create(); // belongs to another category
        $this->book(['waste_item_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('waste_item_id');
        $this->assertSame(0, CollectionRequest::count());
    }

    public function test_invalid_dates_are_rejected(): void
    {
        $this->book(['requested_date' => '2027-01-03'])->assertUnprocessable()->assertJsonValidationErrors('requested_date');      // yesterday
        $this->book(['requested_date' => '2027-06-01'])->assertUnprocessable()->assertJsonValidationErrors('requested_date');      // > 60 days
        $this->book(['requested_date' => '05/01/2027'])->assertUnprocessable()->assertJsonValidationErrors('requested_date');      // format
        $this->book(['requested_date' => '2027-01-08'])->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id'); // Friday: closed
        $this->book(['requested_date' => '2027-01-04'])->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id'); // today's morning has started

        config(['ecocycle.collection.holidays' => ['2027-01-05']]);
        $this->book()->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id');
        $this->assertSame(0, CollectionRequest::count());
    }

    public function test_available_time_slots_are_returned(): void
    {
        $this->booked();

        $slots = $this->withTokenFor($this->resident)
            ->getJson("/api/v1/pickup-time-slots/availability?date=2027-01-05&address_id={$this->address->id}")
            ->assertOk()->assertJsonPath('data.timezone', 'Asia/Dhaka')->json('data.slots');

        $this->assertCount(5, $slots);
        $morning = collect($slots)->firstWhere('name', 'Morning');
        $this->assertSame([1, 19, true], [$morning['booked'], $morning['remaining'], $morning['available']]);

        $friday = $this->getJson('/api/v1/pickup-time-slots/availability?date=2027-01-08')->json('data.slots');
        $this->assertFalse(collect($friday)->contains('available', true));
        $this->getJson('/api/v1/pickup-time-slots')->assertOk()->assertJsonCount(5, 'data');
    }

    public function test_inactive_slots_cannot_be_booked(): void
    {
        $this->slot()->update(['is_active' => false]);
        $this->book()->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id');
    }

    public function test_a_slot_serving_other_districts_cannot_be_booked(): void
    {
        $this->slot()->update(['service_districts' => ['Chattogram']]);
        $this->book()->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id');
    }

    public function test_full_slots_cannot_be_overbooked(): void
    {
        $this->slot()->update(['capacity' => 2]);
        $this->booked();
        $this->booked();

        $this->book()->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id');
        $this->assertSame(2, CollectionRequest::count());

        // A cancelled booking frees its place.
        $first = CollectionRequest::first();
        $this->withTokenFor($this->resident)->deleteJson("/api/v1/collection-requests/{$first->id}")->assertOk();
        $this->forgetAuthenticatedUser();
        $this->book()->assertCreated();
    }

    public function test_concurrent_booking_attempts_cannot_both_take_the_last_place(): void
    {
        $this->slot()->update(['capacity' => 1]);
        $scheduling = app(CollectionSchedulingService::class);
        $date = Carbon::parse('2027-01-05', 'Asia/Dhaka');
        $results = [];

        // Two attempts, each in its own transaction: the slot row is locked and the bookings
        // are counted inside the transaction, so the second sees the first and is refused.
        foreach ([1, 2] as $attempt) {
            try {
                DB::transaction(function () use ($scheduling, $date) {
                    $slot = $scheduling->reserve($this->slot()->id, $date, $this->address);
                    $request = new CollectionRequest(['address_id' => $this->address->id, 'requested_date' => '2027-01-05']);
                    $request->user()->associate($this->resident);
                    $request->forceFill(['pickup_time_slot_id' => $slot->id, 'waste_category_id' => $this->category->id])->save();
                });
                $results[] = 'booked';
            } catch (ValidationException) {
                $results[] = 'refused';
            }
        }

        $this->assertSame(['booked', 'refused'], $results);
        $this->assertSame(1, CollectionRequest::holdingSlot()->count());
    }

    public function test_eligible_requests_can_be_updated_and_cancelled(): void
    {
        $request = $this->booked();
        $this->withTokenFor($this->resident);

        $this->putJson("/api/v1/collection-requests/{$request->id}", ['pickup_time_slot_id' => $this->slot('Afternoon')->id, 'estimated_quantity' => 9])
            ->assertOk()->assertJsonPath('data.time_slot.name', 'Afternoon')->assertJsonPath('data.estimated_quantity', 9);
        $this->assertDatabaseHas('collection_status_histories', ['collection_request_id' => $request->id, 'event' => 'rescheduled']);

        $this->deleteJson("/api/v1/collection-requests/{$request->id}", ['reason' => 'Neighbour took it'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can.cancel', false);
        $this->assertNotNull($request->fresh()->cancelled_at);
        $this->assertNull($request->fresh()->deleted_at); // kept, not deleted

        $this->deleteJson("/api/v1/collection-requests/{$request->id}")->assertStatus(409);
        $this->putJson("/api/v1/collection-requests/{$request->id}", ['estimated_quantity' => 2])->assertStatus(409);

        $completed = CollectionRequest::factory()->status(CollectionRequestStatus::Completed)->create(['user_id' => $this->resident->id, 'address_id' => $this->address->id]);
        $this->deleteJson("/api/v1/collection-requests/{$completed->id}")->assertStatus(409);
    }

    public function test_residents_cannot_see_or_change_other_peoples_requests(): void
    {
        $request = $this->booked();
        $other = $this->userWithRole(RoleSlug::Resident);

        $this->withTokenFor($other);
        $this->getJson("/api/v1/collection-requests/{$request->id}")->assertNotFound();
        $this->putJson("/api/v1/collection-requests/{$request->id}", ['estimated_quantity' => 1])->assertNotFound();
        $this->deleteJson("/api/v1/collection-requests/{$request->id}")->assertNotFound();
        $this->getJson("/api/v1/collections/{$request->id}")->assertNotFound();
        $this->assertSame(CollectionRequestStatus::Pending, $request->fresh()->status);

        // Collectors and recycling managers can't create resident requests.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::CollectionAgent))->postJson('/api/v1/collection-requests', $this->payload())->assertForbidden();
    }
}
