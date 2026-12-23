<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\CollectionAssignmentStatus;
use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\RoleSlug;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\PickupAssignedNotification;
use App\Notifications\WorkflowUpdateNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 10: approval, scheduling, rescheduling, assignment and the collector's progress. */
class CollectionSchedulingTest extends TestCase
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

    private function scheduled(array $overrides = []): CollectionRequest
    {
        $request = $this->booked($overrides);
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->forgetAuthenticatedUser();

        return $request->refresh();
    }

    public function test_admin_can_approve_reject_and_schedule_requests(): void
    {
        $a = $this->booked();
        $b = $this->booked();
        $this->withTokenFor($this->admin);

        $this->getJson('/api/v1/admin/collection-requests?status=pending')->assertOk()->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonStructure(['data' => [['resident' => ['name', 'email'], 'staff_next_statuses']]]);

        $this->patchJson("/api/v1/admin/collection-requests/{$a->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by.id', $this->admin->id);
        $this->patchJson("/api/v1/admin/collection-requests/{$b->id}/reject")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->patchJson("/api/v1/admin/collection-requests/{$b->id}/reject", ['reason' => 'We do not collect at this address yet.'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->patchJson("/api/v1/admin/collection-requests/{$b->id}/approve")->assertUnprocessable();

        $this->patchJson("/api/v1/admin/collections/{$a->id}/schedule")->assertOk()->assertJsonPath('data.status', 'scheduled');
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_approved');
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_rejected' && $n->reason === 'We do not collect at this address yet.');
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'pickup_scheduled');

        $this->getJson('/api/v1/admin/collection-scheduling/stats')->assertOk()->assertJsonPath('data.scheduled', 1)->assertJsonPath('data.upcoming', 1);
        $this->getJson('/api/v1/admin/collection-scheduling/calendar?from=2027-01-04&to=2027-01-10')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slot.start', '08:00');

        // Status history keeps each step with who made it.
        $this->assertSame(['pending', 'approved', 'scheduled'], $a->statusHistory()->where('event', 'status')->pluck('new_status')->all());
        $this->assertSame(2, $a->statusHistory()->where('changed_by', $this->admin->id)->count());
    }

    public function test_admin_can_reschedule_within_capacity_and_the_resident_is_told(): void
    {
        $request = $this->scheduled();
        $this->slot('Afternoon')->update(['capacity' => 1]);
        $this->booked(['pickup_time_slot_id' => $this->slot('Afternoon')->id]); // fills it
        $this->withTokenFor($this->admin);
        $url = "/api/v1/admin/collections/{$request->id}/reschedule";

        $this->patchJson($url, ['requested_date' => '2027-01-05'])->assertUnprocessable()->assertJsonValidationErrors('pickup_time_slot_id');
        $this->patchJson($url, ['requested_date' => '2027-01-05', 'pickup_time_slot_id' => $this->slot('Afternoon')->id])->assertUnprocessable()->assertJsonValidationErrors('scheduled_date');
        $this->patchJson($url, ['requested_date' => '2027-01-05', 'pickup_time_slot_id' => $this->slot()->id])->assertUnprocessable();

        $this->patchJson($url, ['requested_date' => '2027-01-06', 'pickup_time_slot_id' => $this->slot('Evening')->id, 'reason' => 'Road closed on Tuesday'])
            ->assertOk()->assertJsonPath('data.requested_date', '2027-01-06')->assertJsonPath('data.time_slot.name', 'Evening')->assertJsonPath('data.reschedule_count', 1);
        $this->assertDatabaseHas('collection_status_histories', ['collection_request_id' => $request->id, 'event' => 'rescheduled']);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'pickup_rescheduled');

        // Only eligible requests: a cancelled one can't be rescheduled.
        $cancelled = $this->booked();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin);
        $this->patchJson("/api/v1/admin/collections/{$cancelled->id}/status", ['status' => 'cancelled'])->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->patchJson("/api/v1/admin/collections/{$cancelled->id}/status", ['status' => 'cancelled', 'notes' => 'Duplicate booking'])->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$cancelled->id}/reschedule", ['requested_date' => '2027-01-06', 'pickup_time_slot_id' => $this->slot()->id])->assertUnprocessable();
    }

    public function test_collectors_are_assigned_with_conflict_and_capacity_checks(): void
    {
        config(['ecocycle.collection.collector_max_per_slot' => 1]);
        $collector = $this->collectorProfile();
        $first = $this->scheduled();
        $second = $this->scheduled();
        $this->withTokenFor($this->admin);

        $this->getJson('/api/v1/admin/collection-scheduling/options?date=2027-01-05&pickup_time_slot_id='.$this->slot()->id)->assertOk()
            ->assertJsonFragment(['id' => $collector->id, 'slot_load' => 0, 'available' => true]);

        $this->patchJson("/api/v1/admin/collections/{$first->id}/assign", ['collector_id' => $collector->id])
            ->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.collection.collector.id', $collector->id);
        // The collector is full for that slot.
        $this->patchJson("/api/v1/admin/collections/{$second->id}/assign", ['collector_id' => $collector->id])->assertUnprocessable()->assertJsonValidationErrors('collector_id');

        // Unavailable collectors are refused.
        $onLeave = $this->collectorProfile(['availability_status' => 'on_leave']);
        $unverified = $this->collectorProfile(['verification_status' => 'pending']);
        foreach ([$onLeave, $unverified] as $c) {
            $this->patchJson("/api/v1/admin/collections/{$second->id}/assign", ['collector_id' => $c->id])->assertUnprocessable()->assertJsonValidationErrors('collector_id');
        }

        // A vehicle can't be out with two collectors in the same slot.
        $van = Vehicle::factory()->create(['vehicle_type' => 'van', 'capacity' => 1500]);
        $other = $this->collectorProfile();
        $this->patchJson("/api/v1/admin/collections/{$first->id}/assign", ['collector_id' => $collector->id, 'vehicle_id' => $van->id])->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$second->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $van->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');

        // Vehicles in maintenance, or not suited to the request type, are refused.
        $broken = Vehicle::factory()->create(['current_status' => 'maintenance']);
        $this->patchJson("/api/v1/admin/collections/{$second->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $broken->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->forgetAuthenticatedUser();
        $bulk = $this->scheduled(['request_type' => 'bulk', 'estimated_quantity' => 400]);
        $this->withTokenFor($this->admin);
        $cart = Vehicle::factory()->create(['vehicle_type' => 'electric_cart', 'capacity' => 200]);
        $this->patchJson("/api/v1/admin/collections/{$bulk->id}/assign", ['collector_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id'); // bulk needs a vehicle
        $this->patchJson("/api/v1/admin/collections/{$bulk->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $cart->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $small = Vehicle::factory()->create(['vehicle_type' => 'pickup', 'capacity' => 300]);
        $this->patchJson("/api/v1/admin/collections/{$bulk->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $small->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id'); // 400 kg > 300
        $truck = Vehicle::factory()->create(['vehicle_type' => 'truck', 'capacity' => 5000]);
        $this->patchJson("/api/v1/admin/collections/{$bulk->id}/assign", ['collector_id' => $other->id, 'vehicle_id' => $truck->id])->assertOk();

        Notification::assertSentTo($collector->user, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_assigned');
        // STEP 11: the resident's email is the pickup-assigned template; the in-app note stays.
        Notification::assertSentTo($this->resident, PickupAssignedNotification::class);
        $this->assertTrue($this->resident->appNotifications()->where('data->event', 'collector_assigned')->exists());
    }

    public function test_reassignment_keeps_the_assignment_history(): void
    {
        $request = $this->scheduled();
        [$alice, $bob] = [$this->collectorProfile(), $this->collectorProfile()];
        $this->withTokenFor($this->admin);

        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $alice->id])->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $alice->id])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $bob->id, 'notes' => 'Closer'])->assertOk()
            ->assertJsonPath('data.collection.collector.id', $bob->id)->assertJsonCount(2, 'data.collections.0.assignments');

        $run = Collection::where('collection_request_id', $request->id)->sole();
        $this->assertSame([CollectionAssignmentStatus::Reassigned, CollectionAssignmentStatus::Active], $run->assignments()->pluck('assignment_status')->all());
        $this->assertDatabaseHas('collection_status_histories', ['collection_request_id' => $request->id, 'event' => 'assignment']);
        Notification::assertSentTo($alice->user, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_reassigned');
        Notification::assertSentTo($bob->user, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_reassigned_to_you');
    }

    public function test_collectors_update_progress_and_residents_cannot_complete_their_own_pickup(): void
    {
        $request = $this->scheduled();
        $collector = $this->collectorProfile();
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id])->assertOk();
        $this->forgetAuthenticatedUser();
        $run = Collection::where('collection_request_id', $request->id)->sole();
        $url = "/api/v1/collector/collections/{$run->id}/status";

        // The resident can't move their own pickup, through either API.
        $this->withTokenFor($this->resident);
        $this->patchJson($url, ['status' => 'collected', 'actual_weight' => 5])->assertForbidden();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/status", ['status' => 'completed'])->assertForbidden();
        $this->forgetAuthenticatedUser();
        // Nor can another collector.
        $this->withTokenFor($this->collectorProfile()->user)->patchJson($url, ['status' => 'en_route'])->assertNotFound();
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($collector->user);
        $this->getJson('/api/v1/collector/collections?scope=upcoming')->assertOk()->assertJsonPath('data.0.id', $run->id)
            ->assertJsonPath('data.0.request.special_instructions', 'Ring the bell twice.')
            ->assertJsonMissingPath('data.0.request.resident.email');
        $this->patchJson($url, ['status' => 'collected', 'actual_weight' => 5])->assertUnprocessable()->assertJsonValidationErrors('status'); // can't skip steps
        // STEP 11: not before the planned day (the pickup is tomorrow, Tuesday 5 January).
        $this->patchJson($url, ['status' => 'en_route'])->assertUnprocessable()->assertJsonValidationErrors('status');
        Carbon::setTestNow(Carbon::parse('2027-01-05 08:15', 'Asia/Dhaka'));
        $this->patchJson($url, ['status' => 'en_route'])->assertOk()->assertJsonPath('data.status', 'en_route');
        $this->assertSame(CollectionRequestStatus::InProgress, $request->fresh()->status);
        // "On the way" is in-app only: no email for a short-notice update.
        $this->assertTrue($this->resident->appNotifications()->where('data->event', 'collector_on_the_way')->exists());
        $this->patchJson($url, ['status' => 'arrived'])->assertOk();
        $this->patchJson($url, ['status' => 'collecting'])->assertOk();
        // STEP 11: collecting needs the weight and a proof photo, through .../complete.
        $this->patchJson($url, ['status' => 'collected'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->post("/api/v1/collector/collections/{$run->id}/complete", ['notes' => 'Three bags'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['actual_weight', 'photo']);
        $this->post("/api/v1/collector/collections/{$run->id}/complete", ['actual_weight' => 5.5, 'notes' => 'Three bags', 'photo' => UploadedFile::fake()->image('bags.jpg', 640, 480)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.actual_weight', 5.5)->assertJsonPath('data.proof_check.status', 'pending');

        $run->refresh();
        $this->assertNotNull($run->en_route_at);
        $this->assertNotNull($run->arrived_at);
        $this->assertNotNull($run->completed_at);
        $this->assertSame(CollectionStatus::Collected, $run->collection_status);
        $this->assertSame(CollectionRequestStatus::Completed, $request->fresh()->status);
        $this->assertSame(['assigned', 'en_route', 'arrived', 'collected'], $run->trackingEvents()->pluck('status')->map->value->all());
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'collection_completed');
        $this->assertTrue($request->statusHistory()->where('changed_by', $collector->user_id)->where('new_status', 'collected')->exists());
    }

    public function test_a_collector_can_report_a_partial_or_failed_collection(): void
    {
        $request = $this->scheduled();
        $collector = $this->collectorProfile();
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id])->assertOk();
        $this->forgetAuthenticatedUser();
        $run = Collection::where('collection_request_id', $request->id)->sole();

        $this->withTokenFor($collector->user);
        $this->patchJson("/api/v1/collector/collections/{$run->id}/status", ['status' => 'missed'])->assertUnprocessable()->assertJsonValidationErrors('failure_reason');
        $this->patchJson("/api/v1/collector/collections/{$run->id}/status", ['status' => 'missed', 'failure_reason' => 'Gate locked, nobody home'])->assertOk();
        $this->assertSame(CollectionRequestStatus::Missed, $request->fresh()->status);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'pickup_missed');
    }

    public function test_non_staff_cannot_reach_scheduling(): void
    {
        $request = $this->booked();
        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager] as $role) {
            $this->withTokenFor($this->userWithRole($role));
            $this->getJson('/api/v1/admin/collection-requests')->assertForbidden();
            $this->patchJson("/api/v1/admin/collection-requests/{$request->id}/approve")->assertForbidden();
            $this->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertForbidden();
            $this->postJson('/api/v1/admin/pickup-time-slots', ['name' => 'X'])->assertForbidden();
            $this->forgetAuthenticatedUser();
        }
        $this->assertSame(CollectionRequestStatus::Pending, $request->fresh()->status);
    }

    public function test_admin_can_configure_time_slots(): void
    {
        $this->withTokenFor($this->admin);
        $this->postJson('/api/v1/admin/pickup-time-slots', ['name' => 'Night', 'start_time' => '21:00', 'end_time' => '23:00', 'capacity' => 5, 'operating_days' => [1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['start_time', 'end_time']); // outside operating hours
        $id = $this->postJson('/api/v1/admin/pickup-time-slots', ['name' => 'Early', 'start_time' => '07:00', 'end_time' => '08:00', 'capacity' => 5, 'operating_days' => [1, 2], 'service_districts' => ['Dhaka']])
            ->assertCreated()->assertJsonPath('data.window', '07:00–08:00')->json('data.id');
        $this->putJson("/api/v1/admin/pickup-time-slots/{$id}", ['end_time' => '06:30'])->assertUnprocessable();
        $this->putJson("/api/v1/admin/pickup-time-slots/{$id}", ['is_active' => false, 'capacity' => 3])->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson('/api/v1/admin/pickup-time-slots')->assertOk()->assertJsonCount(6, 'data');
    }
}
