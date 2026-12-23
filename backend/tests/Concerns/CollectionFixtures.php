<?php

namespace Tests\Concerns;

use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\Collector;
use App\Models\PickupTimeSlot;
use App\Models\User;
use App\Models\WasteCategory;
use Database\Seeders\PickupTimeSlotSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * Shared set-up for STEP 10 tests. The clock is fixed at Monday 4 January 2027, 09:00 in
 * Dhaka, so "tomorrow" (Tuesday 5 January) is an operating day; Fridays are closed.
 */
trait CollectionFixtures
{
    protected User $resident;

    protected Address $address;

    protected WasteCategory $category;

    protected function setUpCollections(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        $this->seed(PickupTimeSlotSeeder::class);
        $this->resident = $this->userWithRole(RoleSlug::Resident);
        $this->address = Address::factory()->for($this->resident)->create(['district' => 'Dhaka', 'area' => 'Dhanmondi']);
        $this->category = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
    }

    protected function slot(string $name = 'Morning'): PickupTimeSlot
    {
        return PickupTimeSlot::where('name', $name)->firstOrFail();
    }

    /** @return array<string, mixed> */
    protected function payload(array $overrides = []): array
    {
        return $overrides + [
            'address_id' => $this->address->id,
            'waste_category_id' => $this->category->id,
            'request_type' => 'recyclable',
            'waste_description' => 'Three bags of sorted plastic bottles.',
            'estimated_quantity' => 6,
            'quantity_unit' => 'kg',
            'requested_date' => '2027-01-05',
            'pickup_time_slot_id' => $this->slot()->id,
            'special_instructions' => 'Ring the bell twice.',
        ];
    }

    protected function book(array $overrides = [], ?User $as = null): TestResponse
    {
        $this->forgetAuthenticatedUser();
        $response = $this->withTokenFor($as ?? $this->resident)->postJson('/api/v1/collection-requests', $this->payload($overrides));
        $this->forgetAuthenticatedUser();

        return $response;
    }

    protected function booked(array $overrides = []): CollectionRequest
    {
        return CollectionRequest::findOrFail($this->book($overrides)->assertCreated()->json('data.id'));
    }

    protected function collectorProfile(array $attributes = []): Collector
    {
        $collector = Collector::factory()->create($attributes);
        // Collector is audited (STEP 11); writing the audit row resolves the current user,
        // so clear it before the next request signs in as someone else.
        $this->forgetAuthenticatedUser();

        return $collector;
    }
}
