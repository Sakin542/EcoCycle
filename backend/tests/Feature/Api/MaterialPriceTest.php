<?php

namespace Tests\Feature\Api;

use App\Enums\MaterialPriceStatus;
use App\Enums\RoleSlug;
use App\Exceptions\ApiException;
use App\Models\MaterialPrice;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Services\WasteBank\MaterialPriceService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** STEP 19 Part A: the daily material price list. */
class MaterialPriceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private WasteCategory $plastic;

    private WasteItem $pet;

    private RecyclingCenter $center;

    private MaterialPriceService $prices;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        $this->plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
        $this->pet = WasteItem::factory()->create(['waste_category_id' => $this->plastic->id, 'name' => 'PET bottle', 'slug' => 'pet-bottle', 'unit' => 'kg', 'estimated_price' => '25.00']);
        $this->center = RecyclingCenter::factory()->create(['manager_id' => $this->manager->id]);
        $this->prices = app(MaterialPriceService::class);
    }

    private function add(array $over = [], bool $confirm = true): MaterialPrice
    {
        return $this->prices->create($this->admin, $over + [
            'waste_category_id' => $this->plastic->id, 'grade' => 'B', 'price_per_kg' => '20.00', 'starts_on' => '2027-01-01',
        ], $confirm);
    }

    private function as(User $u): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($u);
    }

    public function test_money_rounds_half_up_where_bcmath_would_cut(): void
    {
        $this->assertSame('10.31', Money::lineValue('1.33', '7.75'));   // 10.3075
        $this->assertSame('0.13', Money::roundHalfUp('0.125'));
        $this->assertSame('0.12', Money::roundHalfUp('0.1249'));
        $this->assertSame('-0.13', Money::roundHalfUp('-0.125'));
        $this->assertSame('0.01', Money::lineValue('0.01', '0.50'));     // 0.005 -> 0.01
        $this->assertSame('9998999.00', Money::lineValue('99999.99', '99.99')); // 9998999.0001
        $this->assertSame('30.47', Money::add('10.31', '20.16'));
        $this->expectException(\InvalidArgumentException::class);
        Money::parse(1.5);
    }

    public function test_price_choice_order_item_center_then_item_then_category_center_then_category(): void
    {
        $catAll = $this->add(['price_per_kg' => '10.00']);
        $this->assertSame($catAll->id, $this->prices->resolve($this->plastic->id, $this->pet->id, $this->center->id, 'B', '2027-01-04')->id);
        $catCenter = $this->add(['recycling_center_id' => $this->center->id, 'price_per_kg' => '11.00']);
        $this->assertSame($catCenter->id, $this->prices->resolve($this->plastic->id, $this->pet->id, $this->center->id, 'B', '2027-01-04')->id);
        $itemAll = $this->add(['waste_item_id' => $this->pet->id, 'price_per_kg' => '12.00']);
        $this->assertSame($itemAll->id, $this->prices->resolve($this->plastic->id, $this->pet->id, $this->center->id, 'B', '2027-01-04')->id);
        $itemCenter = $this->add(['waste_item_id' => $this->pet->id, 'recycling_center_id' => $this->center->id, 'price_per_kg' => '13.00']);
        $this->assertSame($itemCenter->id, $this->prices->resolve($this->plastic->id, $this->pet->id, $this->center->id, 'B', '2027-01-04')->id);

        // Another center and a material without an item fall back correctly.
        $other = RecyclingCenter::factory()->create();
        $this->assertSame($itemAll->id, $this->prices->resolve($this->plastic->id, $this->pet->id, $other->id, 'B', '2027-01-04')->id);
        $this->assertSame($catCenter->id, $this->prices->resolve($this->plastic->id, null, $this->center->id, 'B', '2027-01-04')->id);
        // No price for another grade, for "rejected", or before the start date.
        $this->assertNull($this->prices->resolve($this->plastic->id, null, null, 'A', '2027-01-04'));
        $this->assertNull($this->prices->resolve($this->plastic->id, null, null, 'rejected', '2027-01-04'));
        $this->assertNull($this->prices->resolve($this->plastic->id, null, null, 'B', '2026-12-31'));
    }

    public function test_a_new_price_closes_the_old_one_the_day_before(): void
    {
        $old = $this->add(['price_per_kg' => '20.00', 'starts_on' => '2027-01-01']);
        $new = $this->add(['price_per_kg' => '22.00', 'starts_on' => '2027-01-10']);

        $this->assertSame('2027-01-09', $old->fresh()->ends_on->toDateString());
        $this->assertNull($new->ends_on);
        $this->assertSame('20.00', (string) $this->prices->resolve($this->plastic->id, null, null, 'B', '2027-01-09')->price_per_kg);
        $this->assertSame('22.00', (string) $this->prices->resolve($this->plastic->id, null, null, 'B', '2027-01-10')->price_per_kg);
    }

    public function test_active_prices_never_overlap_even_with_empty_item_and_center(): void
    {
        $this->add(['starts_on' => '2027-01-10']);
        // Same scope (NULL item, NULL center) starting on or before a later price: refused.
        foreach (['2027-01-10', '2027-01-05'] as $start) {
            try {
                $this->add(['starts_on' => $start, 'price_per_kg' => '21.00']);
                $this->fail("Overlapping price starting {$start} was saved.");
            } catch (ApiException $e) {
                $this->assertSame(422, $e->status());
            }
        }
        // A different scope (one center) is fine.
        $this->add(['starts_on' => '2027-01-10', 'recycling_center_id' => $this->center->id]);

        $rows = MaterialPrice::query()->where('status', 'active')->where('grade', 'B')->whereNull('waste_item_id')->whereNull('recycling_center_id')->get();
        $this->assertCount(1, $rows);
    }

    public function test_no_price_for_rejected_and_amounts_are_strict(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', ['waste_category_id' => $this->plastic->id, 'grade' => 'rejected', 'price_per_kg' => '5', 'starts_on' => '2027-01-04'])
            ->assertStatus(422)->assertJsonValidationErrors('grade');
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', ['waste_category_id' => $this->plastic->id, 'grade' => 'A', 'price_per_kg' => '5.123', 'starts_on' => '2027-01-04'])
            ->assertStatus(422)->assertJsonValidationErrors('price_per_kg');
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', ['waste_category_id' => $this->plastic->id, 'grade' => 'A', 'price_per_kg' => '0', 'starts_on' => '2027-01-04'])
            ->assertStatus(422)->assertJsonValidationErrors('price_per_kg');
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', ['waste_category_id' => $this->plastic->id, 'grade' => 'A', 'price_per_kg' => '32.50', 'starts_on' => '2027-01-04'])
            ->assertCreated()->assertJsonPath('data.price_per_kg', '32.50')->assertJsonPath('data.status', 'active');
    }

    public function test_a_big_change_needs_confirmation(): void
    {
        $this->add(['price_per_kg' => '20.00']);
        $body = ['waste_category_id' => $this->plastic->id, 'grade' => 'B', 'price_per_kg' => '31.00', 'starts_on' => '2027-01-05'];
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', $body)->assertStatus(409)
            ->assertJsonPath('requires_confirmation', true);
        $this->assertSame(1, MaterialPrice::count());
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', $body + ['confirm' => true])->assertCreated();
        // 50 % exactly is not "more than 50 %".
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices', ['price_per_kg' => '46.50', 'starts_on' => '2027-01-06'] + $body)->assertCreated();
    }

    public function test_future_price_can_be_cancelled_and_the_old_one_runs_on(): void
    {
        $old = $this->add(['starts_on' => '2027-01-01']);
        $future = $this->add(['starts_on' => '2027-02-01', 'price_per_kg' => '25.00']);
        $this->assertSame('2027-01-31', $old->fresh()->ends_on->toDateString());

        $this->as($this->admin)->postJson("/api/v1/admin/material-prices/{$future->id}/cancel", ['reason' => 'Typo'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertNull($old->fresh()->ends_on);
        // A price that has started cannot be cancelled.
        $this->as($this->admin)->postJson("/api/v1/admin/material-prices/{$old->id}/cancel", ['reason' => 'Not needed'])->assertStatus(409);
    }

    public function test_import_saves_every_line_or_none(): void
    {
        $good = "category,item,center_id,grade,price_per_kg,starts_on,note\nplastic,,,A,24.00,2027-01-05,\nplastic,pet-bottle,,B,22.50,2027-01-05,PET\n";
        $bad = $good."plastic,,,rejected,1.00,2027-01-05,\nglass,,,B,3,2027-01-05,\n";

        $preview = $this->as($this->admin)->post('/api/v1/admin/material-prices/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', $bad)], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
        $this->assertSame([4, 5], array_keys($preview['errors']));
        $this->assertStringContainsString('Unknown material', $preview['errors'][5][0]);

        $this->as($this->admin)->post('/api/v1/admin/material-prices/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', $bad), 'commit' => 1], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->assertSame(0, MaterialPrice::count());

        $this->as($this->admin)->post('/api/v1/admin/material-prices/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', $good), 'commit' => 1], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.saved', 2);
        $this->assertSame(2, MaterialPrice::where('status', 'active')->where('source', 'csv')->count());
    }

    public function test_managers_suggest_for_their_own_center_and_admins_decide(): void
    {
        $other = RecyclingCenter::factory()->create();
        $body = ['waste_category_id' => $this->plastic->id, 'grade' => 'A', 'price_per_kg' => '30.00', 'starts_on' => '2027-01-06'];
        $this->as($this->manager)->postJson('/api/v1/recycling-center/price-suggestions', $body + ['recycling_center_id' => $other->id])->assertNotFound();
        $id = $this->as($this->manager)->postJson('/api/v1/recycling-center/price-suggestions', $body + ['recycling_center_id' => $this->center->id])
            ->assertCreated()->assertJsonPath('data.status', 'suggested')->json('data.id');
        // A suggestion does not pay anything until approved.
        $this->assertNull($this->prices->resolve($this->plastic->id, null, $this->center->id, 'A', '2027-01-06'));
        $this->assertTrue($this->admin->appNotifications()->where('data->dedupe_key', "price-suggested:{$id}")->exists());

        $this->as($this->manager)->postJson("/api/v1/admin/material-prices/{$id}/approve")->assertForbidden();
        $this->as($this->admin)->postJson("/api/v1/admin/material-prices/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame($id, $this->prices->resolve($this->plastic->id, null, $this->center->id, 'A', '2027-01-06')->id);
        $this->assertTrue($this->manager->appNotifications()->where('data->dedupe_key', "price-decided:{$id}")->exists());

        $id2 = $this->as($this->manager)->postJson('/api/v1/recycling-center/price-suggestions', ['grade' => 'C', 'recycling_center_id' => $this->center->id] + $body)->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/material-prices/{$id2}/reject", ['reason' => 'Too high'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->admin)->postJson("/api/v1/admin/material-prices/{$id2}/approve")->assertStatus(409);
    }

    public function test_estimated_price_only_becomes_drafts_that_wait_for_approval(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices/from-estimates')->assertOk()->assertJsonPath('data.created', 3);
        $this->as($this->admin)->postJson('/api/v1/admin/material-prices/from-estimates')->assertOk()->assertJsonPath('data.created', 0);
        $this->assertSame(3, MaterialPrice::where('status', MaterialPriceStatus::Suggested->value)->where('source', 'estimate')->count());
        $this->assertNull($this->prices->resolve($this->plastic->id, $this->pet->id, null, 'B', '2027-01-04'));
    }

    public function test_price_page_calculator_and_history(): void
    {
        $this->add(['price_per_kg' => '7.00', 'starts_on' => '2026-12-01']);
        $this->add(['price_per_kg' => '7.75', 'starts_on' => '2027-01-04']);
        $resident = $this->userWithRole(RoleSlug::Resident);

        $today = $this->as($resident)->getJson('/api/v1/material-prices')->assertOk()->json('data');
        $this->assertSame('2027-01-04', $today['date']);
        $this->assertSame('7.75', $today['prices'][0]['price_per_kg']);
        $this->assertSame('7.00', $today['prices'][0]['yesterday_price']);
        $this->assertSame('up', $today['prices'][0]['trend']);

        $this->as($resident)->getJson("/api/v1/material-prices/estimate?waste_category_id={$this->plastic->id}&grade=B&weight_kg=1.33")->assertOk()
            ->assertJsonPath('data.value', '10.31')->assertJsonPath('data.note', 'Estimate. The final value depends on weight and grade at the center.');

        $days = $this->as($resident)->getJson("/api/v1/material-prices/history?waste_category_id={$this->plastic->id}")->assertOk()->json('data.days');
        $this->assertCount(30, $days);
        $this->assertSame('7.00', $days[28]['B']);
        $this->assertSame('7.75', $days[29]['B']);
        $this->assertNull($days[29]['A']);
    }
}
