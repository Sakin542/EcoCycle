<?php

namespace Tests\Concerns;

use App\Enums\RoleSlug;
use App\Models\MaterialPrice;
use App\Models\RecyclingCenter;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\User;
use App\Models\WasteCategory;
use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\MaterialPriceService;
use Illuminate\Support\Carbon;

/**
 * STEP 19 test data: a resident, an admin, a center, plastic and paper, prices, and completed
 * recycling submissions written straight to the tables (the Step 18 flow itself is tested in
 * RecyclingSubmissionTest; one test here goes through it end to end).
 */
trait WasteBankFixtures
{
    protected User $resident;

    protected User $admin;

    protected User $admin2;

    protected User $manager;

    protected RecyclingCenter $center;

    protected WasteCategory $plastic;

    protected WasteCategory $paper;

    protected function setUpWasteBank(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        config(['ecocycle.waste_bank.deposits_from' => '2027-01-01']);
        $this->resident = $this->userWithRole(RoleSlug::Resident, ['email_verified_at' => now()]);
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->admin2 = $this->userWithRole(RoleSlug::Admin);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager);
        $this->center = RecyclingCenter::factory()->create(['manager_id' => $this->manager->id, 'name' => 'Tejgaon Depot']);
        $this->plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
        $this->paper = WasteCategory::factory()->create(['name' => 'Paper', 'slug' => 'paper']);
    }

    protected function price(WasteCategory $cat, string $grade, string $price, string $from = '2027-01-01', array $over = []): MaterialPrice
    {
        return app(MaterialPriceService::class)->create($this->admin, $over + [
            'waste_category_id' => $cat->id, 'grade' => $grade, 'price_per_kg' => $price, 'starts_on' => $from,
        ], true);
    }

    /** Standard prices: plastic A 9.00, B 7.75, C 5.00; paper A 14.00, B 12.50, C 12.00. */
    protected function standardPrices(): void
    {
        foreach (['A' => '9.00', 'B' => '7.75', 'C' => '5.00'] as $g => $p) {
            $this->price($this->plastic, $g, $p);
        }
        foreach (['A' => '14.00', 'B' => '12.50', 'C' => '12.00'] as $g => $p) {
            $this->price($this->paper, $g, $p);
        }
    }

    /**
     * A completed submission. Each item: [category, accepted, rejected, grade, extra?].
     *
     * @param  list<array<int, mixed>>  $items
     */
    protected function completed(array $items, ?User $resident = null, string $receivedAt = '2027-01-04 10:00', array $over = []): RecyclingSubmission
    {
        static $n = 0;
        $n++;
        $s = RecyclingSubmission::forceCreate($over + [
            'submission_code' => 'RS-T'.str_pad((string) $n, 5, '0', STR_PAD_LEFT).strtoupper(substr(md5((string) microtime(true)), 0, 4)),
            'user_id' => ($resident ?? $this->resident)->id, 'recycling_center_id' => $this->center->id, 'method' => 'drop_off',
            'planned_date' => Carbon::parse($receivedAt, 'Asia/Dhaka')->toDateString(), 'status' => 'completed',
            // Stored in UTC like the app does (now() is UTC).
            'submitted_at' => Carbon::parse($receivedAt, 'Asia/Dhaka')->subDay()->utc(), 'accepted_at' => Carbon::parse($receivedAt, 'Asia/Dhaka')->subDay()->utc(),
            'received_at' => Carbon::parse($receivedAt, 'Asia/Dhaka')->utc(), 'completed_at' => Carbon::parse($receivedAt, 'Asia/Dhaka')->addHour()->utc(),
        ]);
        foreach ($items as $i => $it) {
            [$cat, $accepted, $rejected, $grade] = $it;
            RecyclingSubmissionItem::forceCreate(($it[4] ?? []) + [
                'recycling_submission_id' => $s->id, 'position' => $i, 'waste_category_id' => $cat->id,
                'received_weight_kg' => bcadd($accepted, $rejected, 2), 'accepted_weight_kg' => $accepted, 'rejected_weight_kg' => $rejected,
                'grade' => $grade, 'grade_reason' => in_array($grade, ['C', 'rejected'], true) ? 'dirty' : null,
            ]);
        }

        return $s;
    }

    protected function deposits(): DepositService
    {
        return app(DepositService::class);
    }

    protected function as(User $u): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($u);
    }
}
