<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_bangladesh_location_tree_is_public_and_complete(): void
    {
        $response = $this->getJson('/api/v1/locations/bangladesh')->assertOk()->assertHeader('Cache-Control');

        $divisions = $response->json('data.divisions');
        $this->assertCount(8, $divisions);
        $this->assertSame(64, collect($divisions)->sum(fn ($d) => count($d['districts'])));
        $dhaka = collect(collect($divisions)->firstWhere('name', 'Dhaka')['districts'])->firstWhere('name', 'Dhaka');
        $this->assertContains('Savar', array_column($dhaka['upazilas'], 'name'));
        $this->assertSame('https://github.com/nuhil/bangladesh-geocode', $response->json('data.source'));
    }

    private function fakeNominatim(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
            'display_name' => 'Road 27, Dhanmondi, Dhaka, Dhaka Division, 1209, Bangladesh',
            'address' => [
                'house_number' => '12', 'road' => 'Road 27', 'suburb' => 'Dhanmondi', 'city' => 'Dhaka',
                'state_district' => 'Dhaka District', 'state' => 'Dhaka Division', 'postcode' => '1209', 'country_code' => 'bd',
            ],
        ])]);
    }

    public function test_reverse_geocoding_returns_an_editable_suggestion_and_respects_the_usage_policy(): void
    {
        $this->fakeNominatim();
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));

        $this->getJson('/api/v1/geocode/reverse?lat=23.74612&lng=90.37421')
            ->assertOk()
            ->assertJsonPath('data.suggestion.division', 'Dhaka')
            ->assertJsonPath('data.suggestion.district', 'Dhaka')
            ->assertJsonPath('data.suggestion.area', 'Dhanmondi')
            ->assertJsonPath('data.suggestion.street_address', '12 Road 27')
            ->assertJsonPath('data.suggestion.postal_code', '1209')
            ->assertJsonPath('data.suggestion.upazila', null)
            ->assertJsonPath('data.attribution', 'Data © OpenStreetMap contributors, ODbL');

        Http::assertSent(fn (Request $r) => str_starts_with($r->header('User-Agent')[0] ?? '', 'EcoCycle/')
            && $r['lat'] == 23.7461 && $r['lon'] == 90.3742 && $r['format'] === 'jsonv2');

        // Same spot again: served from cache, no second request to Nominatim.
        $this->getJson('/api/v1/geocode/reverse?lat=23.74613&lng=90.37424')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_reverse_geocoding_handles_provider_failures_and_bad_input(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));

        $this->getJson('/api/v1/geocode/reverse?lat=100&lng=90')->assertUnprocessable()->assertJsonValidationErrors(['lat']);

        // One fake per provider answer: no address found, rate limited, unreachable.
        Http::fakeSequence('nominatim.openstreetmap.org/*')
            ->push('', 500)
            ->push('', 429)
            ->pushFailedConnection();

        $this->getJson('/api/v1/geocode/reverse?lat=23.1&lng=90.1')->assertNotFound()->assertJsonPath('success', false);

        RateLimiter::clear('nominatim-global');
        $this->getJson('/api/v1/geocode/reverse?lat=23.2&lng=90.2')->assertStatus(429);

        RateLimiter::clear('nominatim-global');
        $this->getJson('/api/v1/geocode/reverse?lat=23.3&lng=90.3')->assertStatus(503)
            ->assertJsonPath('message', 'The address lookup is unavailable right now. You can still type the address.');
    }

    public function test_the_app_sends_at_most_one_request_per_second_to_nominatim(): void
    {
        $this->fakeNominatim();
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));

        $this->getJson('/api/v1/geocode/reverse?lat=23.5&lng=90.5')->assertOk();
        $this->getJson('/api/v1/geocode/reverse?lat=23.6&lng=90.6')->assertStatus(429);   // different spot, same second
        Http::assertSentCount(1);
    }

    public function test_reverse_geocoding_requires_sign_in(): void
    {
        $this->getJson('/api/v1/geocode/reverse?lat=23.5&lng=90.5')->assertUnauthorized();
    }

    public function test_city_districts_list_their_thanas_and_addresses_accept_them(): void
    {
        $divisions = $this->getJson('/api/v1/locations/bangladesh')->assertOk()->json('data.divisions');
        $dhaka = collect(collect($divisions)->firstWhere('name', 'Dhaka')['districts'])->firstWhere('name', 'Dhaka');
        $this->assertContains('Dhanmondi', array_column($dhaka['thanas'], 'name'));
        $this->assertContains('Savar', array_column($dhaka['upazilas'], 'name'));
        $gazipur = collect(collect($divisions)->firstWhere('name', 'Dhaka')['districts'])->firstWhere('name', 'Gazipur');
        $this->assertSame([], $gazipur['thanas']);

        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));
        $address = ['address_type' => 'home', 'division' => 'Dhaka', 'district' => 'Dhaka', 'upazila' => 'Dhanmondi', 'area' => 'Road 27', 'street_address' => 'House 12, Road 27'];
        $this->postJson('/api/v1/addresses', $address)->assertCreated()->assertJsonPath('data.upazila', 'Dhanmondi');
        $this->postJson('/api/v1/addresses', ['division' => 'Chattogram', 'district' => 'Chattogram', 'upazila' => 'Dhanmondi'] + $address)
            ->assertUnprocessable()->assertJsonValidationErrors('upazila');
        $this->postJson('/api/v1/addresses', ['division' => 'Chattogram', 'district' => 'Chattogram', 'upazila' => 'Panchlaish'] + $address)->assertCreated();
    }

    public function test_a_typed_address_finds_its_map_point_falling_back_to_the_area(): void
    {
        Http::fake(function (Request $r) {
            // The full address is not on the map; the area is.
            return str_contains($r['q'], 'House 99')
                ? Http::response([])
                : Http::response([['lat' => '23.7465001', 'lon' => '90.3760002', 'display_name' => 'Dhanmondi, Dhaka', 'address' => ['suburb' => 'Dhanmondi', 'state' => 'Dhaka Division', 'state_district' => 'Dhaka District', 'country_code' => 'bd']]]);
        });
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));

        $this->getJson('/api/v1/geocode/search?district=Dhaka&division=Dhaka&upazila=Dhanmondi&street_address='.urlencode('House 99, Road 4'))
            ->assertOk()->assertJsonPath('data.latitude', 23.7465001)->assertJsonPath('data.longitude', 90.3760002)
            ->assertJsonPath('data.precision', 'area')->assertJsonPath('data.suggestion.district', 'Dhaka');
        Http::assertSent(fn (Request $r) => $r['countrycodes'] === 'bd' && str_starts_with($r->header('User-Agent')[0] ?? '', 'EcoCycle/'));
        $this->getJson('/api/v1/geocode/search')->assertUnprocessable()->assertJsonValidationErrors('district');
    }

    public function test_an_address_that_is_nowhere_on_the_map_says_so(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([])]);
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident));
        RateLimiter::clear('nominatim-global');

        $this->getJson('/api/v1/geocode/search?district=Nowhere')->assertNotFound();
    }
}
