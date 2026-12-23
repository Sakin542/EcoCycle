<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\MissedPickupStatus;
use App\Enums\RoleSlug;
use App\Models\AuditLog;
use App\Models\CollectionRequest;
use App\Models\MissedPickupReport;
use App\Models\User;
use App\Notifications\WorkflowUpdateNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 10: missed pickup reports and collection history. */
class MissedPickupAndHistoryTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->setUpCollections();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
    }

    /** A pickup booked for Tuesday morning, scheduled and assigned; then the clock moves past the slot. */
    private function missedScenario(): CollectionRequest
    {
        $request = $this->booked();
        $collector = $this->collectorProfile();
        $this->withTokenFor($this->admin);
        $this->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $collector->id])->assertOk();
        $this->forgetAuthenticatedUser();

        return $request->refresh();
    }

    private function report(CollectionRequest $request, array $overrides = [], ?User $as = null)
    {
        return $this->withTokenFor($as ?? $this->resident)->post('/api/v1/missed-pickups', $overrides + [
            'collection_request_id' => $request->id,
            'reason' => 'collector_no_show',
            'description' => 'Waited all morning, nobody came.',
        ], ['Accept' => 'application/json']);
    }

    public function test_resident_can_report_a_missed_pickup_once_the_slot_has_ended(): void
    {
        $request = $this->missedScenario();

        // Not before the slot ends: a pickup is never "missed" just because it is today.
        $this->report($request)->assertUnprocessable()->assertJsonValidationErrors('collection_request_id');
        $this->forgetAuthenticatedUser();

        Carbon::setTestNow(Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka'));
        $this->withoutToken()->getJson('/api/v1/missed-pickups/eligible')->assertUnauthorized();
        $this->withTokenFor($this->resident)->getJson('/api/v1/missed-pickups/eligible')->assertOk()->assertJsonPath('data.0.id', $request->id);
        $this->forgetAuthenticatedUser();

        $this->report($request, ['image' => UploadedFile::fake()->image('gate.jpg', 640, 480)])->assertCreated()
            ->assertJsonPath('data.status', 'reported')->assertJsonPath('data.reason_label', 'Collector did not arrive');
        $report = MissedPickupReport::sole();
        Storage::disk('local')->assertExists($report->image_path);
        // The request is not marked missed until staff confirm it.
        $this->assertSame(CollectionRequestStatus::Assigned, $request->fresh()->status);

        // One active report per pickup.
        $this->forgetAuthenticatedUser();
        $this->report($request)->assertUnprocessable()->assertJsonValidationErrors('collection_request_id');
        $this->assertSame(1, MissedPickupReport::count());
    }

    public function test_reports_for_someone_elses_collection_are_rejected(): void
    {
        $request = $this->missedScenario();
        Carbon::setTestNow(Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka'));
        $stranger = $this->userWithRole(RoleSlug::Resident);

        $this->report($request, as: $stranger)->assertUnprocessable()->assertJsonValidationErrors('collection_request_id');
        $this->assertSame(0, MissedPickupReport::count());
    }

    public function test_admin_reviews_reschedules_and_the_resolution_history_is_kept(): void
    {
        $request = $this->missedScenario();
        Carbon::setTestNow(Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka'));
        $id = $this->report($request)->assertCreated()->json('data.id');
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin);

        $this->getJson('/api/v1/admin/missed-pickups?status=reported')->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.resident.name', $this->resident->name);
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/review", ['status' => 'under_review'])->assertOk()->assertJsonPath('data.status', 'under_review');
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/review", ['status' => 'confirmed', 'review_notes' => 'GPS shows the van did not stop'])->assertOk();
        $this->assertSame(CollectionRequestStatus::Missed, $request->fresh()->status);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'pickup_missed');

        $other = $this->collectorProfile();
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/resolve", ['action' => 'reschedule'])->assertUnprocessable()->assertJsonValidationErrors(['requested_date', 'resolution_notes']);
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/resolve", [
            'action' => 'reschedule', 'requested_date' => '2027-01-06', 'pickup_time_slot_id' => $this->slot()->id,
            'collector_id' => $other->id, 'resolution_notes' => 'New pickup with another collector, apologies.',
        ])->assertOk()->assertJsonPath('data.status', 'rescheduled');

        $request->refresh();
        $this->assertSame('2027-01-06', $request->requested_date->toDateString());
        $this->assertSame(CollectionRequestStatus::Assigned, $request->status);
        $this->assertSame(2, $request->collections()->count()); // the missed run is kept, a new run was created
        $this->assertSame('missed', $request->collections()->oldest('id')->first()->collection_status->value);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'missed_pickup_resolved');

        // History: every review step is kept in the audit log and the request's status history.
        $statuses = AuditLog::where('entity_type', (new MissedPickupReport)->getMorphClass())->where('entity_id', $id)->get()
            ->map(fn ($log) => $log->new_values['status'] ?? null)->filter()->values()->all();
        $this->assertSame(['reported', 'under_review', 'confirmed', 'rescheduled'], $statuses);
        $this->assertGreaterThanOrEqual(4, $request->statusHistory()->where('event', 'missed_report')->count());
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/review", ['status' => 'confirmed'])->assertUnprocessable(); // closed

        // The resident sees the outcome.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->resident)->getJson("/api/v1/missed-pickups/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'rescheduled')->assertJsonPath('data.resolution_notes', 'New pickup with another collector, apologies.');
    }

    public function test_rejecting_a_report_needs_a_reason(): void
    {
        $request = $this->missedScenario();
        Carbon::setTestNow(Carbon::parse('2027-01-05 11:00', 'Asia/Dhaka'));
        $id = $this->report($request)->json('data.id');
        $this->forgetAuthenticatedUser();

        $this->withTokenFor($this->admin);
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/review", ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        $this->patchJson("/api/v1/admin/missed-pickups/{$id}/review", ['status' => 'rejected', 'review_notes' => 'Collected at 09:40, photo on file'])->assertOk();
        $this->assertSame(MissedPickupStatus::Rejected, MissedPickupReport::find($id)->status);
        $this->assertSame(CollectionRequestStatus::Assigned, $request->fresh()->status);
    }

    public function test_residents_see_only_their_own_history_with_filters_and_pagination(): void
    {
        $mine = $this->booked();
        $this->booked(['pickup_time_slot_id' => $this->slot('Afternoon')->id, 'request_type' => 'organic']);
        $other = $this->userWithRole(RoleSlug::Resident);
        $theirs = CollectionRequest::factory()->create(['user_id' => $other->id]);

        $this->withTokenFor($this->resident);
        $this->getJson('/api/v1/collection-history')->assertOk()->assertJsonPath('meta.pagination.total', 2)->assertJsonMissing(['id' => $theirs->id]);
        $this->getJson('/api/v1/collection-history?request_type=organic')->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/v1/collection-history?waste_category_id={$this->category->id}&from=2027-01-05&to=2027-01-05&area=Dhanmondi")->assertJsonPath('meta.pagination.total', 2);
        $this->getJson('/api/v1/collection-history?status=completed')->assertJsonPath('meta.pagination.total', 0);
        $this->getJson('/api/v1/collection-history?per_page=1&page=2')->assertJsonPath('meta.pagination.current_page', 2)->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/collections/{$mine->id}")->assertOk()
            ->assertJsonPath('data.status_history.0.new_status', 'pending')
            ->assertJsonPath('data.status_history.0.changed_by_label', 'You')
            ->assertJsonStructure(['data' => ['collections', 'missed_pickup_reports', 'notifications']]);
        $this->getJson("/api/v1/collections/{$theirs->id}")->assertNotFound();
    }

    public function test_admin_sees_all_records_and_status_history_is_recorded(): void
    {
        $request = $this->missedScenario();
        CollectionRequest::factory()->create();

        $this->withTokenFor($this->admin);
        $response = $this->getJson('/api/v1/admin/collection-history')->assertOk()->assertJsonPath('meta.pagination.total', 2)->assertJsonStructure(['meta' => ['summary' => ['by_status', 'collected_kg']]]);
        $this->getJson("/api/v1/admin/collection-history?search={$request->request_code}")->assertJsonPath('meta.pagination.total', 1);
        $this->getJson("/api/v1/admin/collection-requests/{$request->id}")->assertOk()
            ->assertJsonPath('data.status_history.1.changed_by.id', $this->admin->id);
        $this->assertSame(['pending', 'approved', 'scheduled', 'assigned'], $request->statusHistory()->where('event', 'status')->pluck('new_status')->all());

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->resident)->getJson('/api/v1/admin/collection-history')->assertForbidden();
        $this->assertNotNull($response);
    }
}
