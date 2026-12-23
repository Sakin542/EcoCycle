<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\RoleSlug;
use App\Models\Collection;
use App\Models\Collector;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\PickupAssignedNotification;
use App\Notifications\PickupCompletedNotification;
use App\Services\CollectionAgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/**
 * STEP 11: assigning pickups to collectors, their progress, proof photos and daily
 * statistics. Clock: Monday 4 January 2027, 09:00 Asia/Dhaka; pickups are on Tuesday 5th.
 */
class CollectorPickupTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $admin;

    private Collector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local', ['serve' => true]);
        $this->setUpCollections();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = $this->collectorProfile();
    }

    /** A request for Tuesday morning, scheduled and assigned to $this->collector (or another). */
    private function assigned(?Collector $collector = null, array $overrides = []): Collection
    {
        $request = $this->booked($overrides);
        $this->withTokenFor($this->admin);
        $this->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => ($collector ?? $this->collector)->id])->assertOk();
        $this->forgetAuthenticatedUser();

        return Collection::where('collection_request_id', $request->id)->sole();
    }

    private function move(Collection $run, string $status, array $extra = [], ?User $as = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($as ?? $this->collector->user)->patchJson("/api/v1/collector/collections/{$run->id}/status", ['status' => $status] + $extra);
    }

    private function complete(Collection $run, array $fields = [], ?User $as = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($as ?? $this->collector->user)->post("/api/v1/collector/collections/{$run->id}/complete",
            $fields + ['actual_weight' => 6.4, 'photo' => UploadedFile::fake()->image('proof.jpg', 640, 480), 'latitude' => 23.75, 'longitude' => 90.37],
            ['Accept' => 'application/json']);
    }

    private function pickupDay(string $time = '08:15'): void
    {
        Carbon::setTestNow(Carbon::parse("2027-01-05 {$time}", 'Asia/Dhaka'));
    }

    public function test_only_eligible_collectors_are_offered_and_assigned(): void
    {
        $request = $this->booked();
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collections/{$request->id}/schedule")->assertOk();
        $this->forgetAuthenticatedUser();

        $pending = $this->collectorProfile(['verification_status' => 'pending']);
        $onLeave = $this->collectorProfile(['availability_status' => 'on_leave']);
        $noRole = Collector::factory()->create(['user_id' => $this->userWithRole(RoleSlug::Resident)->id]); // verified, but no collector permission
        $own = Collector::factory()->create(['user_id' => $this->resident->id]);                             // the resident who made the request
        $this->forgetAuthenticatedUser();
        $this->resident->roles()->attach(Role::where('slug', 'collection_agent')->value('id'), ['assigned_at' => now()]);

        $this->withTokenFor($this->admin);
        $ids = collect($this->getJson("/api/v1/admin/collection-scheduling/options?date=2027-01-05&collection_request_id={$request->id}")->assertOk()->json('data.collectors'))->pluck('id')->all();
        $this->assertSame([$this->collector->id], $ids);

        foreach ([$pending, $onLeave, $noRole, $own] as $c) {
            $this->patchJson("/api/v1/admin/collections/{$request->id}/assign", ['collector_id' => $c->id])->assertUnprocessable()->assertJsonValidationErrors('collector_id');
        }
        $this->assertSame(0, Collection::count());
    }

    public function test_a_request_gets_at_most_one_open_pickup_and_reassignment_keeps_history(): void
    {
        $run = $this->assigned();
        $other = $this->collectorProfile();
        $this->withTokenFor($this->admin);

        $this->patchJson("/api/v1/admin/collections/{$run->collection_request_id}/assign", ['collector_id' => $this->collector->id])->assertUnprocessable();
        $this->patchJson("/api/v1/admin/collections/{$run->collection_request_id}/assign", ['collector_id' => $other->id])->assertOk();

        // STEP 10 design: the same run moves to the new collector and the assignment history keeps both.
        $this->assertSame(1, Collection::where('collection_request_id', $run->collection_request_id)->count());
        $this->assertSame($other->id, $run->fresh()->collector_id);
        $this->assertSame(['reassigned', 'active'], $run->assignments()->pluck('assignment_status')->map->value->all());
        $this->assertSame(CollectionRequestStatus::Assigned, $run->collectionRequest->fresh()->status);

        // Notifications: the resident's queued assignment email (once) and in-app notes for both collectors.
        Notification::assertSentToTimes($this->resident, PickupAssignedNotification::class, 1);
        $this->assertTrue($this->collector->user->appNotifications()->where('data->event', 'collection_assigned')->exists());
        $this->assertTrue($other->user->appNotifications()->where('data->event', 'collection_reassigned_to_you')->exists());
    }

    public function test_the_collectors_current_usable_vehicle_is_used_by_default(): void
    {
        $van = Vehicle::factory()->create(['vehicle_type' => 'van', 'current_status' => 'available', 'capacity' => 1500]);
        app(CollectionAgentService::class)->assignVehicle($this->collector, $van);
        $this->assertSame($van->id, $this->assigned()->vehicle_id);

        // A vehicle in maintenance is not used.
        $other = $this->collectorProfile();
        $broken = Vehicle::factory()->create(['vehicle_type' => 'van', 'current_status' => 'maintenance']);
        app(CollectionAgentService::class)->assignVehicle($other, $broken);
        $this->assertNull($this->assigned($other)->vehicle_id);
    }

    public function test_status_changes_follow_the_allowed_flow(): void
    {
        $run = $this->assigned();

        // Not before the planned day, and no skipping ahead.
        $this->move($run, 'en_route')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->pickupDay();
        foreach (['arrived', 'collecting', 'collected', 'delivered'] as $blocked) {
            $this->move($run, $blocked)->assertUnprocessable();
        }
        $this->move($run, 'bogus')->assertUnprocessable();

        $this->move($run, 'en_route')->assertOk()->assertJsonPath('data.status', 'en_route');
        $this->assertSame(CollectionRequestStatus::InProgress, $run->collectionRequest->fresh()->status);
        $this->move($run, 'en_route')->assertUnprocessable();
        $this->move($run, 'delivered')->assertUnprocessable();

        // Straight from on the way to collected, with weight and photo.
        $this->complete($run)->assertOk()->assertJsonPath('data.status', 'collected')->assertJsonPath('data.actual_weight', 6.4);
        $this->assertSame(CollectionRequestStatus::Completed, $run->collectionRequest->fresh()->status);
        $this->move($run, 'missed', ['failure_reason' => 'x'])->assertUnprocessable();

        $this->move($run, 'delivered')->assertOk()->assertJsonPath('data.status', 'delivered');
        $run->refresh();
        $this->assertNotNull($run->delivered_at);
        $this->assertSame(['assigned', 'en_route', 'collected', 'delivered'], $run->trackingEvents()->pluck('status')->map->value->all());
        foreach (['en_route', 'arrived', 'collecting', 'collected', 'delivered', 'missed'] as $blocked) {
            $this->move($run, $blocked, ['failure_reason' => 'x'])->assertUnprocessable();
        }
        // No reward-points email yet.
        Notification::assertNotSentTo($this->resident, PickupCompletedNotification::class);
    }

    public function test_a_failed_pickup_needs_a_reason_and_uses_the_missed_pickup_flow(): void
    {
        $run = $this->assigned();
        $this->move($run, 'missed')->assertUnprocessable()->assertJsonValidationErrors('failure_reason');
        $this->move($run, 'missed', ['failure_reason' => 'Gate locked'])->assertOk()->assertJsonPath('data.status', 'missed');

        $this->assertNotNull($run->fresh()->failed_at);
        $this->assertSame(CollectionRequestStatus::Missed, $run->collectionRequest->fresh()->status);
        $this->assertTrue($this->resident->appNotifications()->where('data->event', 'pickup_missed')->exists());
    }

    public function test_proof_upload_is_validated_checked_by_staff_and_can_be_corrected(): void
    {
        $run = $this->assigned();
        $this->pickupDay();
        $this->move($run, 'en_route')->assertOk();

        // Weight and a real image are required; fakes and oversized files are refused.
        $this->complete($run, ['actual_weight' => null])->assertUnprocessable()->assertJsonValidationErrors('actual_weight');
        $this->complete($run, ['photo' => null])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->complete($run, ['photo' => UploadedFile::fake()->create('fake.jpg', 20, 'text/plain')])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->complete($run, ['photo' => UploadedFile::fake()->image('big.jpg', 800, 600)->size(6000)])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->assertSame(CollectionStatus::EnRoute, $run->fresh()->collection_status);

        $body = $this->complete($run)->assertOk()->assertJsonPath('data.proof_check.status', 'pending')->json('data');
        // A temporary URL (the fake disk marks it with ?expiration=; the real disk adds a signature).
        $this->assertStringContainsString('expiration=', $body['proof_image_url']);
        $first = $run->fresh()->proof_image_path;
        Storage::disk('local')->assertExists($first);
        $this->assertMatchesRegularExpression('#^collection-proof/'.$run->id.'/[0-9a-f-]{36}\.jpg$#', $first);
        $this->assertSame('23.7500000', (string) $run->fresh()->proof_latitude);

        // Admin rejects with a note; the collector sends a corrected proof.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin);
        $url = "/api/v1/admin/collections/{$run->collection_request_id}/verify-proof";
        $this->getJson('/api/v1/admin/collection-requests?proof=pending')->assertJsonPath('meta.pagination.total', 1);
        $this->patchJson($url, ['decision' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->patchJson($url, ['decision' => 'rejected', 'note' => 'Photo is blurry'])->assertOk();
        $this->assertSame('rejected', $run->fresh()->verification_status->value);
        $this->assertTrue($this->collector->user->appNotifications()->where('data->event', 'collection_proof_rejected')->exists());

        $this->complete($run)->assertUnprocessable()->assertJsonValidationErrors('photo'); // the same rejected photo again
        $this->complete($run, ['actual_weight' => 6.1, 'photo' => UploadedFile::fake()->image('retake.jpg', 800, 600)])
            ->assertOk()->assertJsonPath('data.proof_check.status', 'pending')->assertJsonPath('data.actual_weight', 6.1);
        $this->assertNotSame($first, $run->fresh()->proof_image_path);
        Storage::disk('local')->assertExists($first); // the earlier proof is kept
        $this->complete($run)->assertUnprocessable(); // no second resubmission while pending

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin)->patchJson($url, ['decision' => 'verified'])->assertOk();
        $this->assertSame('verified', $run->fresh()->verification_status->value);
        $this->assertSame($this->admin->id, $run->fresh()->verified_by);
        $this->assertTrue($this->collector->user->appNotifications()->where('data->event', 'collection_proof_verified')->exists());
        $this->patchJson($url, ['decision' => 'verified'])->assertUnprocessable(); // nothing pending any more
    }

    public function test_nobody_verifies_their_own_pickup(): void
    {
        // An admin who is also a collector.
        $this->admin->roles()->attach(Role::where('slug', 'collection_agent')->value('id'), ['assigned_at' => now()]);
        $self = Collector::factory()->create(['user_id' => $this->admin->id]);
        $this->forgetAuthenticatedUser();
        $run = $this->assigned($self);
        $this->pickupDay();
        $this->move($run, 'en_route', as: $this->admin)->assertOk();
        $this->complete($run, as: $this->admin)->assertOk();

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->admin)->patchJson("/api/v1/admin/collections/{$run->collection_request_id}/verify-proof", ['decision' => 'verified'])->assertForbidden();
        $this->assertSame('pending', $run->fresh()->verification_status->value);
    }

    public function test_collectors_see_only_their_own_pickups_by_tab(): void
    {
        $today = $this->assigned();
        $other = $this->collectorProfile();
        $theirs = $this->assigned($other, ['pickup_time_slot_id' => $this->slot('Afternoon')->id]);
        $later = $this->assigned(null, ['requested_date' => '2027-01-07']);
        $this->pickupDay();

        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector->user);
        $this->getJson('/api/v1/collector/collections?scope=today')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $today->id)
            ->assertJsonPath('data.0.request.resident.name', $this->resident->name)
            ->assertJsonPath('data.0.can.start', true);
        $this->getJson('/api/v1/collector/collections?scope=upcoming')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $later->id);
        $this->getJson('/api/v1/collector/collections?scope=history')->assertJsonCount(0, 'data');

        // Someone else's pickup does not exist for this collector.
        $this->getJson("/api/v1/collector/collections/{$theirs->id}")->assertNotFound();
        $this->move($theirs, 'en_route')->assertNotFound();
        $this->complete($theirs)->assertNotFound();

        // Overdue open pickups stay under Today; the phone disappears once closed.
        Carbon::setTestNow(Carbon::parse('2027-01-06 09:00', 'Asia/Dhaka'));
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector->user)->getJson('/api/v1/collector/collections?scope=today')->assertJsonPath('data.0.id', $today->id)
            ->assertJsonPath('data.0.request.resident.phone', $this->resident->phone);
        $this->move($today, 'missed', ['failure_reason' => 'Road closed'])->assertOk();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector->user)->getJson('/api/v1/collector/collections?scope=history')->assertJsonPath('data.0.id', $today->id)
            ->assertJsonMissingPath('data.0.request.resident.phone');
    }

    public function test_daily_statistics_use_dhaka_days_around_midnight(): void
    {
        $done = $this->assigned();
        $failed = $this->assigned(null, ['pickup_time_slot_id' => $this->slot('Afternoon')->id]);
        $open = $this->assigned(null, ['pickup_time_slot_id' => $this->slot('Evening')->id]);
        $this->pickupDay();
        $this->move($done, 'en_route')->assertOk();
        $this->complete($done)->assertOk();
        $this->move($failed, 'missed', ['failure_reason' => 'No access'])->assertOk();

        // 00:30 on Tuesday in Dhaka is still Monday 18:30 in UTC: "today" must be Tuesday 5th.
        Carbon::setTestNow(Carbon::parse('2027-01-04 18:30', 'UTC'));
        $this->forgetAuthenticatedUser();
        $mine = $this->withTokenFor($this->collector->user)->getJson('/api/v1/collector/stats')->assertOk()->json('data');
        $this->assertSame('2027-01-05', $mine['date']);
        $this->assertSame(['due' => 3, 'open' => 1, 'completed' => 1, 'failed' => 1, 'weight_kg' => 6.4, 'verified' => 0, 'awaiting_check' => 1, 'completion_rate' => 0.5], $mine['day']);
        $this->assertCount(7, $mine['last_7_days']);
        $this->assertSame('2026-12-30', $mine['last_7_days'][0]['date']);
        $this->assertSame(0, $mine['last_7_days'][5]['due']); // Monday 4th: nothing

        // One minute before Dhaka midnight it is still Monday: no pickups that day.
        Carbon::setTestNow(Carbon::parse('2027-01-04 17:59', 'UTC'));
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->collector->user)->getJson('/api/v1/collector/stats')->assertJsonPath('data.date', '2027-01-04')->assertJsonPath('data.day.due', 0);

        $this->forgetAuthenticatedUser();
        $team = $this->withTokenFor($this->admin)->getJson('/api/v1/admin/collectors/stats?date=2027-01-05')->assertOk()->json('data');
        $this->assertSame(3, $team['totals']['due']);
        $this->assertSame($this->collector->id, $team['collectors'][0]['collector_id']);
        $this->assertSame(0.5, $team['collectors'][0]['completion_rate']);
        $this->getJson('/api/v1/admin/collectors/stats?date=05-01-2027')->assertUnprocessable();
        $this->assertNotNull($open);
    }

    public function test_the_proof_is_checked_automatically_on_upload(): void
    {
        $this->address->update(['latitude' => 23.7465, 'longitude' => 90.3760]);
        config(['services.vision.url' => 'http://vision.test', 'services.vision.token' => 't']);
        // The AI first sees the requested plastic, then (for the second photo) construction waste.
        Http::fake(['vision.test/*' => Http::sequence()
            ->push(['classification' => ['category' => 'plastic', 'confidence' => 0.93], 'detections' => []])
            ->push(['classification' => ['category' => 'construction', 'confidence' => 0.91], 'detections' => []])]);
        $near = $this->assigned();
        $far = $this->assigned(null, ['pickup_time_slot_id' => $this->slot('Afternoon')->id]);
        $this->pickupDay();
        $this->move($near, 'en_route')->assertOk();
        $this->move($far, 'en_route')->assertOk();

        // At the address, and the AI sees the requested waste: passed.
        $checks = $this->complete($near, ['latitude' => 23.7466, 'longitude' => 90.3761])->assertOk()->json('data.proof_check.auto');
        $this->assertSame('passed', $checks['result']);
        $byKey = collect($checks['items'])->keyBy('key');
        $this->assertSame('pass', $byKey['location']['result']);
        $this->assertSame('pass', $byKey['ai']['result']);
        $this->assertSame('pass', $byKey['duplicate']['result']);

        // The same photo can't prove a second pickup.
        $this->complete($far, ['latitude' => 23.7466, 'longitude' => 90.3761])->assertUnprocessable()->assertJsonValidationErrors('photo');

        // 3 km away and the AI sees something else: accepted, but flagged for staff.
        $checks = $this->complete($far, ['latitude' => 23.7735, 'longitude' => 90.3760, 'photo' => UploadedFile::fake()->image('other.jpg', 700, 500)])
            ->assertOk()->json('data.proof_check.auto');
        $this->assertSame('needs_review', $checks['result']);
        $byKey = collect($checks['items'])->keyBy('key');
        $this->assertSame('warn', $byKey['location']['result']);
        $this->assertStringContainsString('3 km', $byKey['location']['message']);
        $this->assertSame('warn', $byKey['ai']['result']);
        $this->assertStringContainsString('Construction', $byKey['ai']['message']);
        $this->assertSame('pending', $far->fresh()->verification_status->value); // staff still decide
    }

    public function test_a_proof_without_location_or_with_an_unclear_photo_needs_review(): void
    {
        config(['services.vision.url' => 'http://vision.test', 'services.vision.token' => 't']);
        Http::fake(['vision.test/*' => Http::response([
            'classification' => ['category' => 'plastic', 'confidence' => 0.41], 'detections' => [],
        ])]);
        $run = $this->assigned();
        $this->pickupDay();
        $this->move($run, 'en_route')->assertOk();

        $checks = $this->complete($run, ['latitude' => null, 'longitude' => null])->assertOk()->json('data.proof_check.auto');
        $byKey = collect($checks['items'])->keyBy('key');
        $this->assertSame('needs_review', $checks['result']);
        $this->assertSame('warn', $byKey['location']['result']);
        $this->assertSame('warn', $byKey['ai']['result']);
        $this->assertStringContainsString('could not clearly recognise', $byKey['ai']['message']);
    }
}
