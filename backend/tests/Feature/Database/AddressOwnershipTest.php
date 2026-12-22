<?php

namespace Tests\Feature\Database;

use App\Enums\AddressType;
use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CollectionRequest;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddressOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_addresses_belong_to_their_owner_and_follow_the_bangladesh_hierarchy(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $address = $user->addresses()->create([
            'address_type' => AddressType::Home,
            'division' => 'Dhaka', 'district' => 'Dhaka', 'upazila' => 'Dhanmondi', 'area' => 'Road 27',
            'street_address' => 'House 12', 'postal_code' => '1209', 'is_default' => true,
        ]);

        $this->assertTrue($address->user->is($user));
        $this->assertSame(AddressType::Home, $address->address_type);
        $this->assertSame('House 12, Road 27, Dhanmondi, Dhaka 1209', $address->formatted);
        $this->assertSame(1, Address::inDistrict('Dhaka')->count());
    }

    public function test_user_id_cannot_be_mass_assigned(): void
    {
        $attacker = $this->userWithRole(RoleSlug::Resident);

        // Strict mode (AppServiceProvider) rejects non-fillable keys loudly outside production;
        // in production they are silently dropped. Either way ownership comes only from the relation.
        $this->expectException(MassAssignmentException::class);
        new Address(Address::factory()->raw(['user_id' => $attacker->id]));
    }

    public function test_deleting_a_user_removes_their_addresses_but_never_their_pickup_history(): void
    {
        $plain = $this->userWithRole(RoleSlug::Resident);
        Address::factory()->for($plain)->create();
        $plain->forceDelete();
        $this->assertSame(0, Address::withTrashed()->where('user_id', $plain->id)->count());

        $withHistory = $this->userWithRole(RoleSlug::Resident);
        CollectionRequest::factory()->create(['user_id' => $withHistory->id]);

        $this->expectException(QueryException::class); // restrictOnDelete protects history
        $withHistory->forceDelete();
    }

    public function test_a_soft_deleted_address_stays_visible_on_past_requests(): void
    {
        $request = CollectionRequest::factory()->create();
        $request->address->delete();

        $this->assertSoftDeleted('addresses', ['id' => $request->address_id]);
        $this->assertNotNull($request->fresh()->address);
    }
}
