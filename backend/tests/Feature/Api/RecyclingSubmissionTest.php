<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionStatus;
use App\Enums\ProcessingStatus;
use App\Enums\Recyclability;
use App\Enums\RoleSlug;
use App\Enums\SubmissionStatus;
use App\Events\RecyclingSubmissionCompleted;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\Notification;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterMaterial;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionHistory;
use App\Models\RecyclingTransaction;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteTransaction;
use App\Services\CollectionSchedulingService;
use App\Services\Recycling\SubmissionReceivingService;
use App\Services\UserImpactService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\CollectionFixtures;
use Tests\TestCase;

/** STEP 18, Part A: recycling submissions, receiving, records, grading, suggestions. */
class RecyclingSubmissionTest extends TestCase
{
    use CollectionFixtures, RefreshDatabase;

    private User $manager;

    private User $admin;

    private RecyclingCenter $center;

    private WasteCategory $paper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCollections(); // Monday 4 Jan 2027, 09:00 Dhaka; plastic category
        $this->address->forceFill(['latitude' => 23.7461, 'longitude' => 90.3742])->save();
        $this->paper = WasteCategory::factory()->create(['name' => 'Paper', 'slug' => 'paper', 'recyclable' => Recyclability::Yes]);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->center = $this->makeCenter(['name' => 'Tejgaon Depot', 'latitude' => 23.7639, 'longitude' => 90.3925]);
    }

    private function makeCenter(array $attrs = [], ?array $categories = null, array $limits = []): RecyclingCenter
    {
        $c = RecyclingCenter::factory()->create(['manager_id' => $this->manager->id, 'processing_capacity' => 0, 'storage_capacity_kg' => null] + $attrs);
        foreach ([1, 2, 3, 4, 6, 7] as $d) { // closed on Friday
            RecyclingCenterHour::forceCreate(['recycling_center_id' => $c->id, 'weekday' => $d, 'opens_at' => '08:00', 'closes_at' => '18:00']);
        }
        foreach ($categories ?? [$this->category, $this->paper] as $cat) {
            RecyclingCenterMaterial::forceCreate(['recycling_center_id' => $c->id, 'waste_category_id' => $cat->id, 'item_key' => 0, 'active' => true,
                'approval_status' => 'approved', 'max_kg' => $limits[$cat->slug] ?? null]);
        }

        return $c;
    }

    private function as(User $u): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($u);
    }

    private function body(array $over = []): array
    {
        return $over + [
            'recycling_center_id' => $this->center->id, 'method' => 'drop_off', 'planned_date' => '2027-01-05',
            'items' => [
                ['waste_category_id' => $this->category->id, 'estimated_quantity' => 6, 'estimated_unit' => 'kg'],
                ['waste_category_id' => $this->paper->id, 'estimated_quantity' => 3, 'estimated_unit' => 'kg'],
            ],
            'submit' => true,
        ];
    }

    private function submitted(array $over = [], ?User $as = null): RecyclingSubmission
    {
        $id = $this->as($as ?? $this->resident)->postJson('/api/v1/recycling/submissions', $this->body($over))->assertCreated()->json('data.id');

        return RecyclingSubmission::findOrFail($id);
    }

    private function centerUrl(RecyclingSubmission $s, string $action = ''): string
    {
        return "/api/v1/recycling-center/submissions/{$s->id}".($action ? "/{$action}" : '');
    }

    /** Received with weights: plastic 6 kg (A), paper 3 kg (2.5 accepted, 0.5 rejected, C dirty). */
    private function rows(RecyclingSubmission $s, array $over = []): array
    {
        $items = $s->items()->get();

        return array_replace_recursive([
            ['id' => $items[0]->id, 'waste_category_id' => $this->category->id, 'received_weight_kg' => 6, 'accepted_weight_kg' => 6, 'rejected_weight_kg' => 0, 'grade' => 'A'],
            ['id' => $items[1]->id, 'waste_category_id' => $this->paper->id, 'received_weight_kg' => 3, 'accepted_weight_kg' => 2.5, 'rejected_weight_kg' => 0.5, 'grade' => 'C', 'grade_reason' => 'dirty'],
        ], $over);
    }

    private function receiveAndComplete(RecyclingSubmission $s, array $over = []): void
    {
        $this->as($this->manager)->postJson($this->centerUrl($s, 'receive'))->assertOk();
        $this->as($this->manager)->postJson($this->centerUrl($s, 'complete'), ['items' => $this->rows($s, $over)])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    // --- Access ----------------------------------------------------------------------------

    public function test_only_residents_submit_and_each_side_sees_only_its_own(): void
    {
        foreach ([RoleSlug::CollectionAgent, RoleSlug::RecyclingCenterManager, RoleSlug::Admin] as $role) {
            $this->as($this->userWithRole($role))->postJson('/api/v1/recycling/submissions', $this->body())->assertForbidden();
        }
        $s = $this->submitted();
        $other = $this->userWithRole(RoleSlug::Resident);
        $this->as($other)->getJson("/api/v1/recycling/submissions/{$s->id}")->assertNotFound();
        $this->as($other)->postJson("/api/v1/recycling/submissions/{$s->id}/cancel")->assertNotFound();

        $otherManager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        $this->as($otherManager)->getJson($this->centerUrl($s))->assertNotFound();
        $this->as($otherManager)->postJson($this->centerUrl($s, 'accept'))->assertNotFound();
        $this->as($this->manager)->getJson($this->centerUrl($s))->assertOk()->assertJsonPath('data.resident.first_name', strtok($this->resident->name, ' '));
        $this->as($this->resident)->getJson('/api/v1/admin/recycling/submissions')->assertForbidden();
        $this->as($this->admin)->getJson("/api/v1/admin/recycling/submissions/{$s->id}")->assertOk();
    }

    public function test_center_day_and_material_checks_name_the_problem(): void
    {
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body(['planned_date' => '2027-01-08']))
            ->assertUnprocessable()->assertJsonPath('errors.recycling_center_id.0', 'Tejgaon Depot is closed on Friday 8 Jan.');

        $glass = WasteCategory::factory()->create(['name' => 'Glass', 'slug' => 'glass', 'recyclable' => Recyclability::Yes]);
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body(['items' => [['waste_category_id' => $glass->id, 'estimated_quantity' => 2, 'estimated_unit' => 'kg']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.waste_category_id' => 'Glass: Tejgaon Depot does not accept it.']);

        $hazardous = WasteCategory::factory()->create(['name' => 'Hazardous', 'slug' => 'hazardous', 'safety_notice' => 'Keep it sealed.']);
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body(['items' => [['waste_category_id' => $hazardous->id, 'estimated_quantity' => 1, 'estimated_unit' => 'kg']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.waste_category_id' => 'Hazardous cannot be submitted here yet. Keep it sealed.']);

        $limited = $this->makeCenter(['name' => 'Small Depot'], [$this->category], ['plastic' => 5]);
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body(['recycling_center_id' => $limited->id, 'items' => [['waste_category_id' => $this->category->id, 'estimated_quantity' => 6, 'estimated_unit' => 'kg']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.waste_category_id' => 'Plastic: Small Depot takes at most 5 kg per delivery.']);

        $this->center->forceFill(['operating_status' => 'full'])->save();
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body())->assertUnprocessable()->assertJsonValidationErrors('recycling_center_id');
    }

    public function test_materials_list_hides_blocked_categories_with_their_safety_text(): void
    {
        WasteCategory::factory()->create(['name' => 'E-Waste', 'slug' => 'e-waste', 'safety_notice' => 'Remove batteries.']);
        $res = $this->as($this->resident)->getJson('/api/v1/recycling/materials')->assertOk();
        $this->assertNotContains('e-waste', array_column($res->json('data.materials'), 'slug'));
        $this->assertSame('Remove batteries.', collect($res->json('data.not_here'))->firstWhere('slug', 'e-waste')['safety_notice']);
    }

    public function test_at_most_five_open_submissions(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->submitted();
        }
        $this->as($this->resident)->postJson('/api/v1/recycling/submissions', $this->body())->assertStatus(409);
    }

    // --- Status flow ------------------------------------------------------------------------

    public function test_drop_off_runs_every_step_and_completes_once(): void
    {
        Event::fake([RecyclingSubmissionCompleted::class]);
        $s = $this->submitted();
        $this->assertSame(SubmissionStatus::Submitted, $s->status);
        $this->assertNull($s->collection_request_id);

        $this->as($this->manager)->getJson('/api/v1/recycling-center/submissions?date=2027-01-05')->assertOk()->assertJsonPath('data.0.id', $s->id);
        $this->as($this->manager)->getJson('/api/v1/recycling-center/submissions/find?code='.strtolower($s->submission_code))->assertOk()->assertJsonPath('data.id', $s->id);
        $this->as($this->manager)->postJson($this->centerUrl($s, 'accept'))->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->receiveAndComplete($s);

        $this->assertSame(2, RecyclingTransaction::where('recycling_center_id', $this->center->id)->count());
        $paperTx = RecyclingTransaction::where('waste_category_id', $this->paper->id)->first();
        $this->assertSame(ProcessingStatus::Received, $paperTx->processing_status);
        $this->assertSame('C', $paperTx->grade->value);
        $this->assertEquals(0.5, (float) $paperTx->rejected_weight);
        $waste = WasteTransaction::where('user_id', $this->resident->id)->get();
        $this->assertCount(2, $waste);
        $this->assertSame(['drop_off'], $waste->pluck('transaction_type')->map->value->unique()->values()->all());
        $this->assertEquals(8.5, $waste->sum(fn ($w) => (float) $w->quantity));

        // A second click, or a retry from another tab, changes nothing.
        $this->as($this->manager)->postJson($this->centerUrl($s, 'complete'), ['items' => $this->rows($s)])->assertOk();
        app(SubmissionReceivingService::class)->complete($s, $this->manager);
        $this->assertSame(2, RecyclingTransaction::count());
        $this->assertSame(2, WasteTransaction::count());
        Event::assertDispatchedTimes(RecyclingSubmissionCompleted::class, 1);

        $this->assertSame(['draft', 'submitted', 'accepted', 'received', 'completed'],
            RecyclingSubmissionHistory::where('recycling_submission_id', $s->id)->orderBy('id')->get()->map(fn ($h) => $h->new_status->value)->all());
        foreach (['accepted', 'received', 'completed'] as $event) {
            $this->assertSame(1, Notification::where('user_id', $this->resident->id)->where('data->dedupe_key', "recycling-submission:{$s->id}:{$event}")->count());
        }
        $this->as($this->resident)->getJson("/api/v1/recycling/submissions/{$s->id}")->assertOk()
            ->assertJsonPath('data.stage', 'being_processed')->assertJsonPath('data.totals.accepted_kg', 8.5)
            ->assertJsonPath('data.totals.recycled_kg', 0)->assertJsonPath('data.items.1.processing.label', 'In process');
    }

    public function test_the_unique_keys_stop_a_second_record_for_the_same_item(): void
    {
        $s = $this->submitted();
        $this->receiveAndComplete($s);
        $item = $s->items()->first();

        $this->expectException(QueryException::class);
        RecyclingTransaction::forceCreate(['recycling_center_id' => $this->center->id, 'recycling_submission_item_id' => $item->id, 'waste_category_id' => $item->waste_category_id,
            'received_weight' => 1, 'processing_status' => 'received', 'transaction_date' => now()]);
    }

    public function test_edit_until_accepted_and_cancel_until_received(): void
    {
        $s = $this->submitted();
        $this->as($this->resident)->putJson("/api/v1/recycling/submissions/{$s->id}", ['planned_date' => '2027-01-06'])->assertOk()->assertJsonPath('data.planned_date', '2027-01-06');
        $this->as($this->manager)->postJson($this->centerUrl($s, 'accept'))->assertOk();
        $this->as($this->resident)->putJson("/api/v1/recycling/submissions/{$s->id}", ['planned_date' => '2027-01-07'])->assertStatus(409);
        $this->as($this->resident)->postJson("/api/v1/recycling/submissions/{$s->id}/cancel", ['reason' => 'Plans changed'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $t = $this->submitted();
        $this->as($this->manager)->postJson($this->centerUrl($t, 'receive'))->assertOk()->assertJsonPath('data.status', 'received');
        $this->as($this->resident)->postJson("/api/v1/recycling/submissions/{$t->id}/cancel")->assertStatus(409);
    }

    public function test_the_center_can_reject_with_a_reason(): void
    {
        $s = $this->submitted();
        $this->as($this->manager)->postJson($this->centerUrl($s, 'reject'), [])->assertUnprocessable();
        $this->as($this->manager)->postJson($this->centerUrl($s, 'reject'), ['reason' => 'Storage full this week'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->resident)->getJson("/api/v1/recycling/submissions/{$s->id}")->assertJsonPath('data.reason', 'Storage full this week');
    }

    // --- Weights and grades ------------------------------------------------------------------

    public function test_weight_and_grade_rules(): void
    {
        $s = $this->submitted();
        $this->as($this->manager)->postJson($this->centerUrl($s, 'receive'))->assertOk();
        $url = $this->centerUrl($s, 'complete');

        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [0 => ['accepted_weight_kg' => 5]])])->assertUnprocessable()->assertJsonValidationErrors('items.0.accepted_weight_kg');
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [1 => ['grade_reason' => null]])])->assertUnprocessable()->assertJsonValidationErrors('items.1.grade_reason');
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [1 => ['grade_reason' => 'other']])])->assertUnprocessable()->assertJsonValidationErrors('items.1.grade_reason_text');
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [0 => ['grade' => 'rejected', 'grade_reason' => 'wet']])])->assertUnprocessable()->assertJsonValidationErrors('items.0.accepted_weight_kg');
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [0 => ['grade' => null]])])->assertUnprocessable()->assertJsonValidationErrors('items.0.grade');
        // 20 kg weighed against a 6 kg estimate: staff confirm first.
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [0 => ['received_weight_kg' => 20, 'accepted_weight_kg' => 20]])])
            ->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(0, RecyclingTransaction::count());
        $this->as($this->manager)->postJson($url, ['items' => $this->rows($s, [0 => ['received_weight_kg' => 20, 'accepted_weight_kg' => 20]]), 'confirm' => true])->assertOk();
        $this->assertEquals(20, (float) RecyclingTransaction::where('waste_category_id', $this->category->id)->value('received_weight'));
    }

    public function test_staff_add_or_change_materials_and_the_resident_entry_stays(): void
    {
        $s = $this->submitted();
        $glass = WasteCategory::factory()->create(['name' => 'Glass', 'slug' => 'glass', 'recyclable' => Recyclability::Yes]);
        RecyclingCenterMaterial::forceCreate(['recycling_center_id' => $this->center->id, 'waste_category_id' => $glass->id, 'item_key' => 0, 'active' => true, 'approval_status' => 'approved']);
        $this->as($this->manager)->postJson($this->centerUrl($s, 'receive'))->assertOk();
        $rows = $this->rows($s);
        $rows[1]['waste_category_id'] = $glass->id; // the "paper" was really glass
        $rows[] = ['waste_category_id' => $this->paper->id, 'received_weight_kg' => 1, 'accepted_weight_kg' => 1, 'rejected_weight_kg' => 0, 'grade' => 'B'];
        $res = $this->as($this->manager)->postJson($this->centerUrl($s, 'complete'), ['items' => $rows])->assertOk();

        $this->assertSame('Paper', $res->json('data.items.1.original.category'));
        $this->assertSame('glass', $res->json('data.items.1.category.slug'));
        $this->assertTrue($res->json('data.items.2.added_by_center'));
        $this->assertSame(3, RecyclingTransaction::count());
    }

    public function test_admin_corrections_update_both_ledgers_and_keep_history(): void
    {
        $s = $this->submitted();
        $this->as($this->manager)->patchJson("/api/v1/admin/recycling/items/{$s->items()->first()->id}/correct", ['reason' => 'x'])->assertForbidden();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling/items/{$s->items()->first()->id}/correct", ['reason' => 'Typo', 'received_weight_kg' => 1])->assertStatus(409);
        $this->receiveAndComplete($s);
        $item = $s->items()->first();

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling/items/{$item->id}/correct", ['received_weight_kg' => 6])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling/items/{$item->id}/correct", ['reason' => 'Scale was off', 'received_weight_kg' => 5.5, 'accepted_weight_kg' => 5, 'rejected_weight_kg' => 0.5, 'grade' => 'B'])
            ->assertOk()->assertJsonPath('data.items.0.grade', 'B');
        $tx = RecyclingTransaction::where('recycling_submission_item_id', $item->id)->first();
        $this->assertEquals(5.5, (float) $tx->received_weight);
        $this->assertEquals(0.5, (float) $tx->rejected_weight);
        $this->assertSame('Scale was off', $tx->correction_reason);
        $this->assertEquals(5, (float) WasteTransaction::where('recycling_submission_item_id', $item->id)->value('quantity'));
        $this->assertTrue(RecyclingSubmissionHistory::where('recycling_submission_id', $s->id)->where('note', 'like', 'Correction of Plastic: 6.00 kg received%Grade A → 5.50 kg received%Reason: Scale was off')->exists());
    }

    // --- Pickups -----------------------------------------------------------------------------

    private function pickupBody(): array
    {
        return $this->body(['method' => 'pickup', 'address_id' => $this->address->id, 'pickup_time_slot_id' => $this->slot()->id]);
    }

    public function test_a_pickup_creates_one_normal_collection_request_and_follows_it(): void
    {
        $s = $this->submitted($this->pickupBody());
        $request = CollectionRequest::findOrFail($s->collection_request_id);
        $this->assertSame(CollectionRequestStatus::Pending, $request->status);
        $this->assertSame('recyclable', $request->request_type->value);
        $this->assertStringContainsString($s->submission_code, (string) $request->notes);

        // Rescheduled by staff: the submission follows.
        $scheduling = app(CollectionSchedulingService::class);
        $scheduling->approve($request, $this->admin);
        $scheduling->reschedule($request->fresh(), $this->admin, '2027-01-06', $this->slot()->id, 'Truck busy');
        $this->assertSame('2027-01-06', $s->fresh()->planned_date->toDateString());

        // Rejected by staff: the submission is rejected with the reason.
        $scheduling->reject($request->fresh(), $this->admin, 'Area not served');
        $this->assertSame(SubmissionStatus::Rejected, $s->fresh()->status);
        $this->assertStringContainsString('Area not served', $s->fresh()->reason);

        // Cancelled by the resident: the pickup is cancelled too.
        $t = $this->submitted($this->pickupBody());
        $this->as($this->resident)->postJson("/api/v1/recycling/submissions/{$t->id}/cancel")->assertOk();
        $this->assertSame(CollectionRequestStatus::Cancelled, CollectionRequest::find($t->collection_request_id)->status);

        // Rejected by the center: the pickup is cancelled.
        $u = $this->submitted($this->pickupBody());
        $this->as($this->manager)->postJson($this->centerUrl($u, 'reject'), ['reason' => 'Not today'])->assertOk();
        $this->assertSame(CollectionRequestStatus::Cancelled, CollectionRequest::find($u->collection_request_id)->status);
    }

    public function test_a_missed_pickup_keeps_the_submission_open(): void
    {
        $s = $this->submitted($this->pickupBody());
        $request = CollectionRequest::findOrFail($s->collection_request_id);
        $request->forceFill(['status' => CollectionRequestStatus::Missed])->save();
        $this->assertSame(SubmissionStatus::Submitted, $s->fresh()->status);
        $this->assertTrue(RecyclingSubmissionHistory::where('recycling_submission_id', $s->id)->where('note', 'like', '%missed%')->exists());
    }

    public function test_a_collected_pickup_is_received_and_completed_once_with_the_collection_flow(): void
    {
        $s = $this->submitted($this->pickupBody());
        $this->as($this->manager)->postJson($this->centerUrl($s, 'receive'))->assertStatus(409); // not collected yet

        $run = Collection::factory()->collected()->create(['collection_request_id' => $s->collection_request_id, 'actual_weight' => 9]);
        CollectionRequest::find($s->collection_request_id)->forceFill(['status' => CollectionRequestStatus::Completed])->save();
        // Step 17's single-pickup receive points to the submission instead.
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$this->center->id}/incoming")->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$this->center->id}/records", ['source' => 'collection', 'collection_id' => $run->id])->assertStatus(409);

        $this->receiveAndComplete($s);
        $this->assertSame(CollectionStatus::Delivered, $run->fresh()->collection_status);
        $this->assertSame(2, RecyclingTransaction::count());
        $this->assertSame(0, RecyclingTransaction::whereNotNull('collection_id')->count());
        $waste = WasteTransaction::where('user_id', $this->resident->id)->get();
        $this->assertSame([$run->id], $waste->pluck('collection_id')->unique()->values()->all());
        $this->assertSame(['collection'], $waste->pluck('transaction_type')->map->value->unique()->values()->all());
    }

    public function test_impact_counts_drop_offs_and_pickups_once_and_keeps_old_totals(): void
    {
        $impact = app(UserImpactService::class);
        // An older pickup recorded by Step 17 (collection_id path).
        $old = Collection::factory()->collected()->create(['collection_request_id' => CollectionRequest::factory()->create(['user_id' => $this->resident->id, 'address_id' => $this->address->id])->id]);
        WasteTransaction::forceCreate(['user_id' => $this->resident->id, 'waste_category_id' => $this->category->id, 'collection_id' => $old->id, 'quantity' => 10, 'unit' => 'kg', 'transaction_type' => 'collection', 'transaction_date' => now()]);
        RecyclingTransaction::forceCreate(['recycling_center_id' => $this->center->id, 'collection_id' => $old->id, 'waste_category_id' => $this->category->id, 'received_weight' => 10, 'recycled_weight' => 9, 'rejected_weight' => 1, 'processing_status' => 'completed', 'transaction_date' => now()]);
        $before = $impact->totals($this->resident);
        $this->assertEquals(9, $before['recycled_kg']);

        $drop = $this->submitted();
        $this->receiveAndComplete($drop);
        $pickup = $this->submitted($this->pickupBody());
        Collection::factory()->collected()->create(['collection_request_id' => $pickup->collection_request_id]);
        $this->receiveAndComplete($pickup);
        // Finish processing every submitted record: 6 + 2.5 recycled per submission.
        RecyclingTransaction::whereNotNull('recycling_submission_item_id')->where('processing_status', 'received')->get()->each(fn ($t) => $t->forceFill(['processing_status' => 'completed', 'recycled_weight' => (float) $t->received_weight - (float) $t->rejected_weight])->save());

        $after = $impact->totals($this->resident);
        $this->assertEquals(10 + 8.5 + 8.5, $after['collected_kg']);
        $this->assertEquals(9 + 8.5 + 8.5, $after['recycled_kg']);
    }

    // --- Daily jobs ----------------------------------------------------------------------------

    public function test_drop_offs_expire_once_and_reminders_are_sent_once(): void
    {
        $s = $this->submitted();
        $this->artisan('ecocycle:recycling-submissions')->assertSuccessful();
        $this->artisan('ecocycle:recycling-submissions')->assertSuccessful();
        $this->assertSame(1, Notification::where('data->dedupe_key', "recycling-submission:{$s->id}:reminder:2027-01-05")->count());

        Carbon::setTestNow(Carbon::parse('2027-01-12 09:00', 'Asia/Dhaka')); // planned 5 Jan + 7 days
        $this->artisan('ecocycle:recycling-submissions')->assertSuccessful();
        $this->assertSame(SubmissionStatus::Submitted, $s->fresh()->status);
        Carbon::setTestNow(Carbon::parse('2027-01-13 09:00', 'Asia/Dhaka'));
        $this->artisan('ecocycle:recycling-submissions')->assertSuccessful();
        $this->artisan('ecocycle:recycling-submissions')->assertSuccessful();
        $this->assertSame(SubmissionStatus::Expired, $s->fresh()->status);
        $this->assertSame(1, RecyclingSubmissionHistory::where('recycling_submission_id', $s->id)->where('new_status', 'expired')->count());
        $this->assertSame(1, Notification::where('data->dedupe_key', "recycling-submission:{$s->id}:expired")->count());
    }

    // --- Suggestions ---------------------------------------------------------------------------

    public function test_center_suggestions_with_all_some_and_no_matches(): void
    {
        $far = $this->makeCenter(['name' => 'Gazipur Depot', 'latitude' => 23.9, 'longitude' => 90.40]);
        $plasticOnly = $this->makeCenter(['name' => 'Mirpur Plastic', 'latitude' => 23.80, 'longitude' => 90.37], [$this->category]);
        $body = ['address_id' => $this->address->id, 'planned_date' => '2027-01-05', 'items' => $this->body()['items']];

        $res = $this->as($this->resident)->postJson('/api/v1/recycling/center-suggestions', $body)->assertOk();
        $this->assertSame([$this->center->id, $far->id], array_column($res->json('data.suggestions'), 'id'));
        $this->assertStringContainsString('accepts all 2 materials', $res->json('data.suggestions.0.reason'));
        $this->assertTrue($res->json('data.approximate'));

        // Phone location (not stored) and a closed day.
        $this->as($this->resident)->postJson('/api/v1/recycling/center-suggestions', ['latitude' => 23.80, 'longitude' => 90.37, 'planned_date' => '2027-01-08', 'items' => $body['items']])
            ->assertOk()->assertJsonCount(0, 'data.suggestions');

        // Nobody takes glass and plastic together: best center per material, offer to split.
        $glass = WasteCategory::factory()->create(['name' => 'Glass', 'slug' => 'glass', 'recyclable' => Recyclability::Yes]);
        $glassCenter = $this->makeCenter(['name' => 'Glass Works', 'latitude' => 23.75, 'longitude' => 90.38], [$glass]);
        $res = $this->as($this->resident)->postJson('/api/v1/recycling/center-suggestions', ['address_id' => $this->address->id, 'planned_date' => '2027-01-05', 'items' => [
            ['waste_category_id' => $this->category->id, 'estimated_quantity' => 2, 'estimated_unit' => 'kg'],
            ['waste_category_id' => $glass->id, 'estimated_quantity' => 2, 'estimated_unit' => 'kg'],
        ]])->assertOk();
        $this->assertSame([], $res->json('data.suggestions'));
        $this->assertTrue($res->json('data.can_split'));
        $this->assertSame($glassCenter->id, $res->json('data.by_material.1.center.id'));
        $this->assertContains($res->json('data.by_material.0.center.id'), [$this->center->id, $plasticOnly->id]);
    }

    // --- History and statistics ----------------------------------------------------------------

    public function test_history_statistics_csv_and_activity(): void
    {
        $s = $this->submitted();
        $this->receiveAndComplete($s);
        $this->as($this->resident)->getJson('/api/v1/recycling/statistics')->assertOk()->assertJsonPath('data.accepted_kg', 8.5)->assertJsonPath('data.grades.C', 1);
        $csv = (string) $this->as($this->resident)->get('/api/v1/recycling/export')->assertOk()->getContent();
        $this->assertStringContainsString($s->submission_code, $csv);
        $this->assertStringNotContainsString($this->resident->email, $csv);
        $this->as($this->manager)->getJson('/api/v1/recycling-center/submissions/statistics')->assertOk()->assertJsonPath('data.rejected_kg', 0.5);
        $this->as($this->admin)->getJson('/api/v1/admin/recycling/statistics?recycling_center_id='.$this->center->id)->assertOk()->assertJsonPath('data.submissions', 1);
        $this->as($this->resident)->getJson('/api/v1/activity?type=recycling')->assertOk()->assertJsonPath('data.0.type', 'recycling');
    }

    // Part 1B: the page's numbers and the CSV share one URL. Quick page loads (twice each in React's
    // development mode) must never hit the 5-a-minute export limit; the CSV download still does.
    public function test_statistics_numbers_are_not_counted_against_the_csv_export_limit(): void
    {
        foreach (['/api/v1/admin/recycling/statistics' => $this->admin, '/api/v1/recycling-center/submissions/statistics' => $this->manager] as $url => $user) {
            for ($i = 0; $i < 12; $i++) {
                $this->as($user)->getJson($url)->assertOk();
            }
            for ($i = 0; $i < 5; $i++) {
                $this->as($user)->get($url.'?format=csv')->assertOk();
            }
            $this->as($user)->get($url.'?format=csv')->assertStatus(429);
            $this->as($user)->getJson($url)->assertOk(); // the numbers still load while the CSV waits
        }
    }
}
