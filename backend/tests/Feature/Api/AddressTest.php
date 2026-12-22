<?php

namespace Tests\Feature\Api;

use App\Enums\CollectionRequestStatus;
use App\Enums\RoleSlug;
use App\Models\Address;
use App\Models\CollectionRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AddressTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'address_type' => 'home',
            'label' => 'My flat',
            'division' => 'Dhaka',
            'district' => 'Dhaka',
            'upazila' => null,
            'area' => 'Dhanmondi',
            'street_address' => 'House 12, Road 27',
            'postal_code' => '1209',
            'latitude' => 23.7461234,
            'longitude' => 90.3742567,
        ], $overrides);
    }

    private function resident(): User
    {
        return $this->userWithRole(RoleSlug::Resident);
    }

    public function test_a_user_can_add_an_address_and_the_first_becomes_default(): void
    {
        $user = $this->resident();

        $this->withTokenFor($user)->postJson('/api/v1/addresses', $this->payload(['user_id' => 999]))
            ->assertCreated()
            ->assertJsonPath('data.display_label', 'Home · My flat')
            ->assertJsonPath('data.formatted_address', 'House 12, Road 27, Dhanmondi, Dhaka 1209')
            ->assertJsonPath('data.latitude', 23.7461234)
            ->assertJsonPath('data.longitude', 90.3742567)
            ->assertJsonPath('data.is_default', true);

        $address = Address::firstOrFail();
        $this->assertSame($user->id, $address->user_id, 'user_id comes from the token, not the body');
        $this->assertSame('23.7461234', $address->latitude, 'stored as an exact decimal');
    }

    public function test_coordinates_are_optional_but_must_be_valid_and_paired(): void
    {
        $this->withTokenFor($this->resident());

        $this->postJson('/api/v1/addresses', $this->payload(['latitude' => null, 'longitude' => null]))
            ->assertCreated()->assertJsonPath('data.latitude', null);

        $this->postJson('/api/v1/addresses', $this->payload(['latitude' => 91, 'longitude' => 181]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.latitude.0', 'Latitude must be between -90 and 90.')
            ->assertJsonPath('errors.longitude.0', 'Longitude must be between -180 and 180.');

        $this->postJson('/api/v1/addresses', $this->payload(['latitude' => 23.7, 'longitude' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors(['longitude']);
    }

    public function test_the_location_hierarchy_is_validated_against_real_data(): void
    {
        $this->withTokenFor($this->resident());

        $this->postJson('/api/v1/addresses', $this->payload(['division' => 'Atlantis']))
            ->assertUnprocessable()->assertJsonPath('errors.division.0', 'Select a valid division.');
        $this->postJson('/api/v1/addresses', $this->payload(['district' => 'Sylhet']))
            ->assertUnprocessable()->assertJsonPath('errors.district.0', 'Select a district in Dhaka division.');
        $this->postJson('/api/v1/addresses', $this->payload(['upazila' => 'Teknaf']))
            ->assertUnprocessable()->assertJsonValidationErrors(['upazila']);
        $this->postJson('/api/v1/addresses', $this->payload(['postal_code' => '12AB', 'address_type' => 'castle', 'street_address' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors(['postal_code', 'address_type', 'street_address']);

        $this->postJson('/api/v1/addresses', $this->payload(['upazila' => 'Savar', 'area' => 'Hemayetpur']))->assertCreated();
    }

    public function test_a_user_only_sees_their_own_addresses(): void
    {
        $user = $this->resident();
        Address::factory()->for($user)->count(2)->create(['is_default' => false]);
        Address::factory()->for($this->resident())->create();

        $this->withTokenFor($user)->getJson('/api/v1/addresses')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('meta.max', 10)
            ->assertJsonStructure(['data' => [['id', 'display_label', 'formatted_address', 'latitude', 'longitude', 'is_default', 'created_at']]]);
    }

    public function test_a_user_cannot_view_change_or_delete_another_users_address(): void
    {
        $victim = Address::factory()->for($this->resident())->create(['street_address' => 'Secret Lane 1']);
        $this->withTokenFor($this->resident());

        // 404, not 403, so address ids can't be probed.
        $this->getJson("/api/v1/addresses/{$victim->id}")->assertNotFound()->assertJsonMissing(['street_address' => 'Secret Lane 1']);
        $this->putJson("/api/v1/addresses/{$victim->id}", ['street_address' => 'Hacked'])->assertNotFound();
        $this->patchJson("/api/v1/addresses/{$victim->id}/default")->assertNotFound();
        $this->deleteJson("/api/v1/addresses/{$victim->id}")->assertNotFound();

        $this->assertSame('Secret Lane 1', $victim->fresh()->street_address);
        $this->assertNotSoftDeleted($victim);
    }

    public function test_an_admin_can_view_but_not_change_another_users_address(): void
    {
        $address = Address::factory()->for($this->resident())->create();
        $this->withTokenFor($this->userWithRole(RoleSlug::Admin));

        $this->getJson("/api/v1/addresses/{$address->id}")->assertOk()->assertJsonPath('data.id', $address->id);
        $this->putJson("/api/v1/addresses/{$address->id}", ['street_address' => 'Changed'])->assertForbidden()
            ->assertJsonPath('message', 'Only the owner can change this address.');
        $this->deleteJson("/api/v1/addresses/{$address->id}")->assertForbidden();
    }

    public function test_a_user_can_update_their_address_and_a_new_district_clears_the_old_upazila(): void
    {
        $user = $this->resident();
        $this->withTokenFor($user);
        $id = $this->postJson('/api/v1/addresses', $this->payload(['upazila' => 'Savar']))->json('data.id');

        $this->putJson("/api/v1/addresses/{$id}", ['label' => 'Office desk', 'address_type' => 'office', 'latitude' => 23.8, 'longitude' => 90.4])
            ->assertOk()
            ->assertJsonPath('data.display_label', 'Office · Office desk')
            ->assertJsonPath('data.upazila', 'Savar')
            ->assertJsonPath('data.latitude', 23.8);

        $this->putJson("/api/v1/addresses/{$id}", ['district' => 'Gazipur'])
            ->assertOk()->assertJsonPath('data.district', 'Gazipur')->assertJsonPath('data.upazila', null);

        $this->putJson("/api/v1/addresses/{$id}", ['upazila' => 'Savar'])   // Savar is in Dhaka, not Gazipur
            ->assertUnprocessable()->assertJsonValidationErrors(['upazila']);
    }

    public function test_setting_a_default_unsets_the_previous_one(): void
    {
        $user = $this->resident();
        $this->withTokenFor($user);
        $first = $this->postJson('/api/v1/addresses', $this->payload())->json('data.id');
        $second = $this->postJson('/api/v1/addresses', $this->payload(['street_address' => 'Road 2']))->json('data.id');
        $third = $this->postJson('/api/v1/addresses', $this->payload(['street_address' => 'Road 3', 'is_default' => true]))->json('data.id');

        $this->assertSame([$third], $user->addresses()->where('is_default', true)->pluck('id')->all());

        $this->patchJson("/api/v1/addresses/{$second}/default")->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertSame([$second], $user->addresses()->where('is_default', true)->pluck('id')->all());

        $this->getJson('/api/v1/addresses')->assertJsonPath('data.0.id', $second);   // default listed first
        $this->assertNotNull($first);
    }

    public function test_the_database_itself_refuses_a_second_default_address(): void
    {
        $user = $this->resident();
        Address::factory()->for($user)->create(['is_default' => true]);

        $this->expectException(UniqueConstraintViolationException::class);
        Address::factory()->for($user)->create(['is_default' => true]);
    }

    public function test_deleting_the_default_promotes_another_address(): void
    {
        $user = $this->resident();
        $this->withTokenFor($user);
        $default = $this->postJson('/api/v1/addresses', $this->payload())->json('data.id');
        $other = $this->postJson('/api/v1/addresses', $this->payload(['street_address' => 'Road 2']))->json('data.id');

        $this->deleteJson("/api/v1/addresses/{$default}")
            ->assertOk()
            ->assertJsonPath('data.new_default_address_id', $other);

        $this->assertSoftDeleted('addresses', ['id' => $default]);
        $this->assertTrue(Address::find($other)->is_default);
    }

    public function test_an_address_used_by_an_active_pickup_cannot_be_deleted(): void
    {
        $user = $this->resident();
        $address = Address::factory()->for($user)->create();
        CollectionRequest::factory()->status(CollectionRequestStatus::Scheduled)->create(['user_id' => $user->id, 'address_id' => $address->id]);

        $this->withTokenFor($user)->deleteJson("/api/v1/addresses/{$address->id}")
            ->assertStatus(409)
            ->assertJsonPath('success', false);
        $this->assertNotSoftDeleted($address);

        // Once the pickup is finished, the address can go; the request keeps it in history.
        DB::table('collection_requests')->update(['status' => CollectionRequestStatus::Completed->value]);
        $this->deleteJson("/api/v1/addresses/{$address->id}")->assertOk();
        $this->assertNotNull(CollectionRequest::first()->address, 'history still shows the deleted address');
    }

    public function test_address_count_is_limited(): void
    {
        $user = $this->resident();
        Address::factory()->for($user)->count(10)->sequence(fn ($s) => ['is_default' => $s->index === 0])->create();

        $this->withTokenFor($user)->postJson('/api/v1/addresses', $this->payload())
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You can save up to 10 addresses. Delete one to add another.');
    }

    public function test_address_endpoints_require_a_signed_in_verified_user(): void
    {
        $this->getJson('/api/v1/addresses')->assertUnauthorized();

        $this->withTokenFor(User::factory()->unverified()->withRole(RoleSlug::Resident)->create())
            ->getJson('/api/v1/addresses')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your email address is not verified.');
    }
}
