<?php

namespace Tests\Feature\Api;

use App\Enums\RewardStatus;
use App\Enums\RoleSlug;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\CollectionStatusHistory;
use App\Models\RecyclingTransaction;
use App\Models\Reward;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Models\WasteReportStatusHistory;
use App\Models\WasteTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The dashboard's Rewards, My waste and History pages, and the live dashboard figures. */
class RewardsWasteActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 15 Dec 2027, 10:00 in Dhaka.
        Carbon::setTestNow(Carbon::parse('2027-12-15 10:00', 'Asia/Dhaka'));
    }

    public function test_rewards_show_balance_level_sources_and_only_my_ledger(): void
    {
        $me = $this->userWithRole(RoleSlug::Resident);
        $other = $this->userWithRole(RoleSlug::Resident);
        Reward::factory()->for($me)->create(['points' => 200, 'awarded_at' => now()->subDays(3)]);
        Reward::factory()->for($me)->create(['points' => 60, 'awarded_at' => now()->subDay()]);
        Reward::factory()->for($me)->debit()->create(['points' => 50, 'awarded_at' => now()]);
        Reward::factory()->for($me)->create(['points' => 999, 'status' => RewardStatus::Pending]);
        Reward::factory()->for($other)->create(['points' => 5000]);
        Sanctum::actingAs($me);

        $r = $this->getJson('/api/v1/rewards')->assertOk();
        $r->assertJsonPath('data.balance', 210)
            ->assertJsonPath('data.earned_total', 260)
            ->assertJsonPath('data.spent_total', 50)
            ->assertJsonPath('data.pending', 999)
            ->assertJsonPath('data.level.name', 'Sapling')     // 260 earned: Sapling from 250
            ->assertJsonPath('data.level.next_name', 'Tree')
            ->assertJsonPath('data.level.next_at', 500)
            ->assertJsonPath('data.level.progress_percent', 4)  // (260-250)/(500-250)
            ->assertJsonPath('data.by_type.0.type', 'collection')
            ->assertJsonPath('data.by_type.0.points', 260)
            ->assertJsonPath('meta.pagination.total', 4)
            ->assertJsonPath('data.entries.0.direction', 'debit');

        $this->getJson('/api/v1/rewards?direction=debit')->assertOk()->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/v1/rewards?direction=sideways')->assertUnprocessable();
    }

    public function test_rewards_need_the_permission(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleSlug::CollectionAgent));
        $this->getJson('/api/v1/rewards')->assertForbidden();
    }

    public function test_my_waste_adds_up_my_handovers_recycling_and_co2(): void
    {
        $me = $this->userWithRole(RoleSlug::Resident);
        $plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
        $paper = WasteCategory::factory()->create(['name' => 'Paper', 'slug' => 'paper']);
        $run = Collection::factory()->create();
        WasteTransaction::factory()->for($me)->create(['waste_category_id' => $plastic->id, 'quantity' => 10, 'collection_id' => $run->id, 'transaction_date' => now()->subDay()]);
        WasteTransaction::factory()->for($me)->create(['waste_category_id' => $paper->id, 'quantity' => 4, 'transaction_date' => now()->subMonths(2)]);
        WasteTransaction::factory()->create(['waste_category_id' => $plastic->id, 'quantity' => 99]); // someone else
        RecyclingTransaction::factory()->create(['collection_id' => $run->id, 'waste_category_id' => $plastic->id, 'received_weight' => 10, 'recycled_weight' => 8, 'rejected_weight' => 2]);
        config(['ecocycle.impact.co2_kg_per_kg_recycled' => 1.5]);
        Sanctum::actingAs($me);

        $r = $this->getJson('/api/v1/my-waste?days=7')->assertOk();
        $r->assertJsonPath('data.totals.collected_kg', 14)
            ->assertJsonPath('data.totals.recycled_kg', 8)
            ->assertJsonPath('data.totals.co2_saved_kg', 12)
            ->assertJsonPath('data.by_category.0.slug', 'plastic')
            ->assertJsonPath('data.by_category.0.kg', 10)
            ->assertJsonPath('data.this_month.current.collected_kg', 10)
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonPath('data.daily.5.date', '2027-12-14')
            ->assertJsonPath('data.daily.5.by_category.plastic', 10)
            ->assertJsonCount(6, 'data.monthly')
            ->assertJsonPath('data.monthly.5.month', '2027-12')
            ->assertJsonPath('data.monthly.3.kg', 4)
            ->assertJsonPath('meta.pagination.total', 2);

        $this->getJson('/api/v1/my-waste?days=9')->assertUnprocessable();
    }

    public function test_activity_merges_my_pickups_reports_and_points_without_staff_notes(): void
    {
        $me = $this->userWithRole(RoleSlug::Resident);
        $request = CollectionRequest::factory()->for($me, 'user')->create();
        CollectionStatusHistory::query()->insert([
            ['collection_request_id' => $request->id, 'event' => 'status', 'old_status' => null, 'new_status' => 'pending', 'notes' => null, 'created_at' => now()->subHours(5)],
            ['collection_request_id' => $request->id, 'event' => 'note', 'old_status' => 'pending', 'new_status' => 'pending', 'notes' => 'internal', 'created_at' => now()->subHours(4)],
        ]);
        $report = WasteReport::factory()->for($me)->create();
        WasteReportStatusHistory::query()->insert([
            'waste_report_id' => $report->id, 'event' => 'status', 'old_status' => null, 'new_status' => 'submitted',
            'change_reason' => null, 'internal_note' => 'staff only', 'created_at' => now()->subHours(3),
        ]);
        Reward::factory()->for($me)->create(['points' => 25, 'description' => 'Pickup bonus', 'awarded_at' => now()->subHour()]);
        $someoneElse = CollectionRequest::factory()->create();
        CollectionStatusHistory::query()->insert(['collection_request_id' => $someoneElse->id, 'event' => 'status', 'new_status' => 'pending', 'created_at' => now()]);
        Sanctum::actingAs($me);

        $data = $this->getJson('/api/v1/activity')->assertOk()->json('data');
        $this->assertSame(['reward', 'report', 'pickup'], array_column($data, 'type'));
        $this->assertSame('+25 points', $data[0]['title']);
        $this->assertSame('Waste report sent', $data[1]['title']);
        $this->assertSame('Pickup requested', $data[2]['title']);
        $this->assertSame('/dashboard/collections/'.$request->id, $data[2]['path']);
        $this->assertStringNotContainsString('staff only', json_encode($data));
        $this->assertStringNotContainsString('internal', json_encode($data));

        $this->getJson('/api/v1/activity?type=report')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/activity?type=everything')->assertUnprocessable();
    }

    public function test_the_dashboard_has_this_months_impact_points_and_next_pickups(): void
    {
        $me = $this->userWithRole(RoleSlug::Resident);
        WasteTransaction::factory()->for($me)->create(['quantity' => 6, 'transaction_date' => now()->subDays(2)]);
        WasteTransaction::factory()->for($me)->create(['quantity' => 3, 'transaction_date' => now()->subMonth()]);
        Reward::factory()->for($me)->create(['points' => 120, 'awarded_at' => now()]);
        $next = CollectionRequest::factory()->for($me, 'user')->create(['status' => 'scheduled', 'requested_date' => now()->addDay()->toDateString()]);
        CollectionRequest::factory()->for($me, 'user')->create(['status' => 'completed', 'requested_date' => now()->addDays(2)->toDateString(), 'address_id' => $next->address_id]);
        Sanctum::actingAs($me);

        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.impact.current.collected_kg', 6)
            ->assertJsonPath('data.impact.previous.collected_kg', 3)
            ->assertJsonPath('data.impact.change_percent.collected_kg', 100)
            ->assertJsonPath('data.rewards.balance', 120)
            ->assertJsonPath('data.rewards.level.name', 'Sprout')
            ->assertJsonCount(1, 'data.upcoming_pickups')
            ->assertJsonPath('data.upcoming_pickups.0.id', $next->id);
    }

    public function test_impact_shows_my_totals_equivalents_materials_and_the_community(): void
    {
        $me = $this->userWithRole(RoleSlug::Resident);
        $plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
        $run = Collection::factory()->create();
        WasteTransaction::factory()->for($me)->create(['waste_category_id' => $plastic->id, 'quantity' => 20, 'collection_id' => $run->id, 'transaction_date' => now()->subDay()]);
        RecyclingTransaction::factory()->create(['collection_id' => $run->id, 'waste_category_id' => $plastic->id, 'received_weight' => 20, 'recycled_weight' => 14, 'rejected_weight' => 6, 'transaction_date' => now()->subDay()]);
        WasteTransaction::factory()->create(['quantity' => 30, 'transaction_date' => now()->subDays(2)]); // another household
        config(['ecocycle.impact.co2_kg_per_kg_recycled' => 1.5, 'ecocycle.impact.tree_co2_kg_per_year' => 21, 'ecocycle.impact.car_co2_kg_per_km' => 0.12]);
        Sanctum::actingAs($me);

        $this->getJson('/api/v1/impact')->assertOk()
            ->assertJsonPath('data.totals.recycled_kg', 14)
            ->assertJsonPath('data.totals.co2_saved_kg', 21)
            ->assertJsonPath('data.totals.recycling_rate_percent', 70)
            ->assertJsonPath('data.equivalents.tree_years', 1)
            ->assertJsonPath('data.equivalents.car_km', 175)
            ->assertJsonPath('data.by_material.0.slug', 'plastic')
            ->assertJsonPath('data.by_material.0.recycled_kg', 14)
            ->assertJsonCount(6, 'data.monthly')
            ->assertJsonPath('data.monthly.5.recycled_kg', 14)
            ->assertJsonPath('data.community.collected_kg', 50)
            ->assertJsonPath('data.community.households', 2)
            ->assertJsonPath('data.community.my_share_percent', 40);
    }

    public function test_impact_needs_the_permission(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleSlug::CollectionAgent));
        $this->getJson('/api/v1/impact')->assertForbidden();
    }
}
