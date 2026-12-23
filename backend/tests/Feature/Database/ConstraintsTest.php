<?php

namespace Tests\Feature\Database;

use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CleanupEvent;
use App\Models\Collector;
use App\Models\Organization;
use App\Models\RecyclingCenter;
use App\Models\SmartBin;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteBank;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The database itself rejects duplicates and dangling references. */
class ConstraintsTest extends TestCase
{
    use RefreshDatabase;

    /** @param callable(): mixed $make */
    private function assertUnique(callable $make): void
    {
        $make();

        try {
            $make();
            $this->fail('Duplicate was accepted.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_identifiers_are_unique(): void
    {
        $this->assertUnique(fn () => User::factory()->create(['email' => 'same@example.com']));
        $this->assertUnique(fn () => Vehicle::factory()->create(['vehicle_code' => 'VEH-1', 'registration_number' => 'R-'.uniqid()]));
        $this->assertUnique(fn () => Vehicle::factory()->create(['registration_number' => 'DHAKA METRO-TA 11-0001', 'vehicle_code' => 'V-'.uniqid()]));
        $this->assertUnique(fn () => RecyclingCenter::factory()->create(['registration_number' => 'RC-1']));
        $this->assertUnique(fn () => Organization::factory()->create(['registration_number' => 'ORG-1', 'email' => uniqid().'@x.test']));
        $this->assertUnique(fn () => SmartBin::factory()->create(['bin_code' => 'BIN-1']));
        $this->assertUnique(fn () => Collector::factory()->create(['employee_code' => 'EMP-1']));
        $this->assertUnique(fn () => DB::table('collection_requests')->insert([
            'request_code' => 'CR-SAME', 'user_id' => $this->userWithRole(RoleSlug::Resident)->id,
            'address_id' => Address::factory()->create()->id, 'requested_date' => today(), 'status' => 'pending',
        ]));
    }

    public function test_one_profile_per_user_where_the_design_requires_it(): void
    {
        $agent = $this->userWithRole(RoleSlug::CollectionAgent);
        $this->assertUnique(fn () => Collector::factory()->create(['user_id' => $agent->id, 'employee_code' => 'E-'.uniqid()]));

        $resident = $this->userWithRole(RoleSlug::Resident);
        $this->assertUnique(fn () => WasteBank::factory()->create(['user_id' => $resident->id]));
    }

    public function test_a_user_registers_for_an_event_once(): void
    {
        $event = CleanupEvent::factory()->create();
        $user = $this->userWithRole(RoleSlug::Resident);

        $this->assertUnique(fn () => $event->participants()->attach($user, ['status' => 'registered', 'registered_at' => now()]));
    }

    public function test_foreign_keys_reject_references_to_missing_rows(): void
    {
        $this->expectException(QueryException::class);

        DB::table('waste_items')->insert([
            'waste_category_id' => 999999, 'name' => 'Orphan', 'unit' => 'kg', 'estimated_price' => 0,
            'slug' => 'orphan', 'is_recyclable' => true, 'status' => 'active',
        ]);
    }

    public function test_cleanup_event_capacity(): void
    {
        $event = CleanupEvent::factory()->create(['participant_limit' => 1]);
        $this->assertTrue($event->hasCapacity());

        $event->participants()->attach($this->userWithRole(RoleSlug::Resident), ['status' => 'registered', 'registered_at' => now()]);
        $this->assertFalse($event->hasCapacity());
    }
}
