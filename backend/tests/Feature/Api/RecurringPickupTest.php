<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\RecurringGenerationStatus;
use App\Enums\RecurringScheduleStatus;
use App\Enums\RoleSlug;
use App\Models\CollectionRequest;
use App\Models\RecurringPickupGeneration;
use App\Models\RecurringPickupSchedule;
use App\Notifications\WorkflowUpdateNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 10: recurring pickup schedules and idempotent request generation. Today is Monday 4 Jan 2027. */
class RecurringPickupTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpCollections();
    }

    private function schedule(array $overrides = []): RecurringPickupSchedule
    {
        $id = $this->withTokenFor($this->resident)->postJson('/api/v1/recurring-pickups', $overrides + [
            'address_id' => $this->address->id,
            'waste_category_id' => $this->category->id,
            'recurrence_type' => 'weekly',
            'preferred_weekday' => 3, // Wednesday
            'preferred_time_slot_id' => $this->slot()->id,
            'start_date' => '2027-01-04',
            'estimated_quantity' => 4,
        ])->assertCreated()->json('data.id');
        $this->forgetAuthenticatedUser();

        return RecurringPickupSchedule::findOrFail($id);
    }

    private function generate(string $today = '2027-01-04'): void
    {
        $this->artisan('ecocycle:generate-recurring-pickups', ['--date' => $today, '--sync' => true])->assertSuccessful();
    }

    public function test_resident_can_create_view_and_edit_recurring_schedules(): void
    {
        $schedule = $this->schedule();
        $this->assertSame('2027-01-06', $schedule->next_scheduled_at->toDateString());

        $this->withTokenFor($this->resident);
        $this->getJson('/api/v1/recurring-pickups')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.recurrence_label', 'Every week');
        $this->putJson("/api/v1/recurring-pickups/{$schedule->id}", ['recurrence_type' => 'monthly', 'preferred_day_of_month' => 15])
            ->assertOk()->assertJsonPath('data.next_scheduled_at', '2027-01-15');
        $this->putJson("/api/v1/recurring-pickups/{$schedule->id}", ['recurrence_type' => 'biweekly'])->assertUnprocessable()->assertJsonValidationErrors('preferred_weekday');
        $this->postJson('/api/v1/recurring-pickups', ['recurrence_type' => 'weekly'])->assertUnprocessable();

        // Others can't see it.
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident))->getJson("/api/v1/recurring-pickups/{$schedule->id}")->assertNotFound();
    }

    public function test_due_occurrences_generate_approved_requests_and_the_resident_is_told(): void
    {
        $schedule = $this->schedule();
        $this->generate();

        $request = CollectionRequest::sole();
        $this->assertSame('2027-01-06', $request->requested_date->toDateString());
        $this->assertSame(CollectionRequestStatus::Approved, $request->status);
        $this->assertSame($schedule->id, $request->recurring_pickup_schedule_id);
        $this->assertSame('2027-01-13', $schedule->fresh()->next_scheduled_at->toDateString());
        $this->assertDatabaseHas('recurring_pickup_generations', ['recurring_pickup_schedule_id' => $schedule->id, 'scheduled_for' => '2027-01-06', 'generation_status' => 'generated']);
        Notification::assertSentTo($this->resident, WorkflowUpdateNotification::class, fn ($n) => $n->event === 'recurring_pickup_upcoming');
    }

    public function test_duplicate_requests_are_not_generated(): void
    {
        config(['ecocycle.recurring_pickups.on_unavailable' => 'skip']);
        $schedule = $this->schedule(['recurrence_type' => 'daily', 'preferred_weekday' => null]);

        $this->generate();
        $this->generate();
        $schedule->forceFill(['next_scheduled_at' => '2027-01-05'])->save(); // as if a run had not advanced it
        $this->generate();

        // Today's morning slot has started (skipped), then Tue 5 … Thu 7 (3 days ahead).
        $dates = CollectionRequest::orderBy('requested_date')->pluck('requested_date')->map->toDateString()->all();
        $this->assertSame(['2027-01-05', '2027-01-06', '2027-01-07'], $dates);
        $this->assertSame(4, RecurringPickupGeneration::count()); // + today, recorded as skipped
        $this->assertSame(RecurringGenerationStatus::Skipped, RecurringPickupGeneration::where('scheduled_for', '2027-01-04')->value('generation_status'));
    }

    public function test_resident_can_pause_and_resume_and_paused_schedules_do_not_generate(): void
    {
        $schedule = $this->schedule();
        $this->withTokenFor($this->resident);

        $this->patchJson("/api/v1/recurring-pickups/{$schedule->id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->patchJson("/api/v1/recurring-pickups/{$schedule->id}/pause")->assertUnprocessable();
        $this->generate();
        $this->assertSame(0, CollectionRequest::count());

        // Resuming a week later picks up from that day; the missed Wednesday is not booked late.
        Carbon::setTestNow(Carbon::parse('2027-01-11 09:00', 'Asia/Dhaka'));
        $this->patchJson("/api/v1/recurring-pickups/{$schedule->id}/resume")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.next_scheduled_at', '2027-01-13');
        $this->generate('2027-01-11');
        $this->assertSame(['2027-01-13'], CollectionRequest::pluck('requested_date')->map->toDateString()->all());
    }

    public function test_cancelled_schedules_do_not_generate_requests(): void
    {
        $schedule = $this->schedule();
        $this->withTokenFor($this->resident)->deleteJson("/api/v1/recurring-pickups/{$schedule->id}")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->patchJson("/api/v1/recurring-pickups/{$schedule->id}/resume")->assertUnprocessable();

        $this->generate();
        $this->assertSame(0, CollectionRequest::count());
        $this->assertDatabaseHas('recurring_pickup_schedules', ['id' => $schedule->id]); // kept
    }

    public function test_schedule_end_dates_are_respected(): void
    {
        $schedule = $this->schedule(['recurrence_type' => 'daily', 'preferred_weekday' => null, 'start_date' => '2027-01-05', 'end_date' => '2027-01-06']);

        $this->generate();
        $this->generate('2027-01-05');
        $this->generate('2027-01-09');

        $this->assertSame(['2027-01-05', '2027-01-06'], CollectionRequest::orderBy('requested_date')->pluck('requested_date')->map->toDateString()->all());
        $this->assertSame(RecurringScheduleStatus::Ended, $schedule->fresh()->status);
        $this->assertNull($schedule->fresh()->next_scheduled_at);
    }

    public function test_holidays_and_full_slots_are_handled_by_the_configured_rules(): void
    {
        config(['ecocycle.collection.holidays' => ['2027-01-06']]);
        $schedule = $this->schedule();
        $this->generate();
        $this->assertSame(0, CollectionRequest::count());
        $this->assertSame('Holiday: no collections on this date.', RecurringPickupGeneration::sole()->error_message);

        // Full preferred slot: the next free slot that day is booked instead ('next_slot').
        config(['ecocycle.collection.holidays' => []]);
        $this->slot()->update(['capacity' => 0]);
        $schedule->forceFill(['next_scheduled_at' => '2027-01-13'])->save();
        $this->generate('2027-01-11');
        $this->assertSame('Late morning', CollectionRequest::sole()->timeSlot->name);

        // With 'skip' the occurrence is recorded for review instead.
        config(['ecocycle.recurring_pickups.on_unavailable' => 'skip']);
        $this->generate('2027-01-18');
        $skipped = RecurringPickupGeneration::where('scheduled_for', '2027-01-20')->sole();
        $this->assertSame(RecurringGenerationStatus::Skipped, $skipped->generation_status);
        $this->assertStringContainsString('fully booked', $skipped->error_message);
        $this->assertSame(1, CollectionRequest::count());
    }
}
