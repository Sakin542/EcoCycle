<?php

namespace Tests\Feature\Api;

use App\Contracts\TextModerator;
use App\Enums\RoleSlug;
use App\Models\ContentFlag;
use App\Models\MarketplaceListing;
use App\Models\TextCheckResult;
use App\Models\WasteCategory;
use App\Services\Moderation\TextCheck;
use App\Services\WasteBank\MaterialPriceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\MarketplaceFixtures;
use Tests\TestCase;

/** STEP 20 Part A: listings and buyer requests. */
class MarketplaceListingTest extends TestCase
{
    use MarketplaceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
    }

    public function test_anyone_sells_with_a_photo_but_only_verified_buyers_post_buyer_requests(): void
    {
        $this->postListing($this->seller, ['photos' => null])->assertStatus(422)->assertJsonValidationErrors('photos');
        $id = $this->postListing($this->seller)->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.party.verified', false)->json('data.id');
        $this->assertSame('40.00', (string) MarketplaceListing::find($id)->remaining_kg);

        $buy = ['kind' => 'buy', 'title' => 'Buying PET bottles every week', 'photos' => null, 'price_per_kg' => null];
        $this->postListing($this->seller, $buy)->assertForbidden();
        $this->postListing($this->buyer, $buy)->assertCreated()->assertJsonPath('data.party.badge', 'Verified recycler')->assertJsonPath('data.open_to_offers', true);
        $this->postListing($this->manager, $buy + ['recycling_center_id' => $this->center->id])->assertCreated()->assertJsonPath('data.party.badge', 'Verified recycling center');
    }

    public function test_materials_that_are_not_allowed_are_refused(): void
    {
        $this->postListing($this->seller, ['waste_category_id' => $this->hazardous->id])->assertStatus(422)->assertJsonValidationErrors('waste_category_id');
        $ewaste = WasteCategory::factory()->create(['slug' => 'e-waste', 'name' => 'E-waste']);
        $this->postListing($this->seller, ['waste_category_id' => $ewaste->id])->assertStatus(422);
        // Specialized materials (e.g. batteries) are refused even under another slug.
        $special = WasteCategory::factory()->create(['slug' => 'batteries', 'name' => 'Batteries', 'recyclable' => 'specialized']);
        $this->postListing($this->seller, ['waste_category_id' => $special->id])->assertStatus(422);
        $ids = collect($this->as($this->seller)->getJson('/api/v1/marketplace/materials')->json('data'))->pluck('slug');
        $this->assertContains('plastic', $ids); // conditionally recyclable, like the real catalogue
        $this->assertNotContains('batteries', $ids);
        $this->assertNotContains('hazardous', $ids);
        $this->assertNotContains('e-waste', $ids);
    }

    public function test_the_exact_place_phone_and_email_never_appear_in_any_answer(): void
    {
        $id = $this->postListing($this->seller)->json('data.id');
        $answers = [
            $this->as($this->buyer)->getJson('/api/v1/marketplace/listings')->getContent(),
            $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$id}")->getContent(),
            $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?lat=23.75&lng=90.37&radius_km=10')->getContent(),
            $this->as($this->seller)->getJson('/api/v1/marketplace/my-listings')->getContent(),
            $this->as($this->seller)->getJson("/api/v1/marketplace/listings/{$id}")->getContent(),
        ];
        foreach ($answers as $json) {
            $this->assertStringNotContainsString('23.7461', $json);
            $this->assertStringNotContainsString('90.3742', $json);
            $this->assertStringNotContainsString('01712345678', $json);
            $this->assertStringNotContainsString('rahim.seller@example.test', $json);
            $this->assertStringNotContainsString('Uddin', $json); // first name only
        }
        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$id}")->assertJsonPath('data.location.approx.lat', 23.75)
            ->assertJsonPath('data.location.approx.lng', 90.37)->assertJsonPath('data.party.first_name', 'Rahim');
    }

    public function test_search_filters_distance_and_matches(): void
    {
        $a = $this->postListing($this->seller)->json('data.id');
        $this->postListing($this->seller, ['waste_category_id' => $this->paper->id, 'title' => 'Office paper bundles', 'price_per_kg' => '12.00', 'district' => 'Gazipur', 'latitude' => 23.99, 'longitude' => 90.42]);
        $req = $this->postListing($this->buyer, ['kind' => 'buy', 'title' => 'Buying PET bottles every week', 'photos' => null])->json('data.id');

        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings?waste_category_id={$this->plastic->id}")->assertJsonCount(1, 'data');
        $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?q=paper')->assertJsonCount(1, 'data');
        $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?price_max=15')->assertJsonCount(1, 'data');
        $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?district=Gazipur')->assertJsonCount(1, 'data');
        $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?grade=B&quantity_min=30')->assertJsonCount(2, 'data');
        $near = $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?lat=23.75&lng=90.37&radius_km=5')->assertOk()->json('data');
        $this->assertCount(1, $near);
        $this->assertSame($a, $near[0]['id']);
        $this->assertNotNull($near[0]['distance_km']);
        $this->as($this->buyer)->getJson('/api/v1/marketplace/listings?kind=buy&verified=1')->assertJsonCount(1, 'data');
        // A sell listing shows matching buyer requests, and the other way round.
        $this->as($this->seller)->getJson("/api/v1/marketplace/listings/{$a}")->assertJsonPath('data.matches.0.id', $req);
        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$req}")->assertJsonPath('data.matches.0.id', $a);
    }

    public function test_reference_price_and_a_warning_that_never_blocks(): void
    {
        app(MaterialPriceService::class)->create($this->admin, ['waste_category_id' => $this->plastic->id, 'grade' => 'B', 'price_per_kg' => '20.00', 'starts_on' => '2027-01-01'], true);
        $r = $this->postListing($this->seller, ['price_per_kg' => '45.00'])->assertCreated()->json('data');
        $this->assertSame('20.00', $r['reference_price']['price_per_kg']);
        $this->assertStringContainsString('away from today\'s reference price', $r['price_warning']['message']);
        $this->assertSame('active', $r['status']);
    }

    public function test_the_text_check_sends_posts_to_review_blocks_clear_cases_and_a_failure_goes_to_review(): void
    {
        $r = $this->postListing($this->seller, ['description' => 'Clean bottles. Call 01712345678 or bkash advance first.'])->assertCreated();
        $r->assertJsonPath('data.status', 'in_review')->assertJsonPath('data.check_message', 'We are checking your post. It becomes visible once it is checked.');
        $this->assertStringNotContainsString('contact', $r->getContent()); // the user never sees rule names
        $id = $r->json('data.id');
        $this->assertTrue(ContentFlag::where('flaggable_type', 'listing')->where('flaggable_id', $id)->where('rule', 'contact')->exists());
        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$id}")->assertNotFound(); // not public while in review

        $this->postListing($this->seller, ['description' => '<script>alert(1)</script>'])->assertStatus(422)->assertJsonValidationErrors('description');
        $this->assertSame(1, MarketplaceListing::count());
        $this->assertTrue(TextCheckResult::where('decision', 'block')->exists());

        $this->app->bind(TextModerator::class, fn () => new class implements TextModerator
        {
            public function name(): string
            {
                return 'broken';
            }

            public function check(string $text, array $context): TextCheck
            {
                throw new \RuntimeException('down');
            }
        });
        $this->postListing($this->seller, ['title' => 'Paper bundle, office', 'description' => 'Plain office paper'])->assertCreated()->assertJsonPath('data.status', 'in_review');
        $this->assertTrue(ContentFlag::where('rule', 'check_failed')->exists());
    }

    public function test_listings_expire_after_30_days_and_the_owner_renews_them(): void
    {
        $id = $this->postListing($this->seller)->json('data.id');
        $this->assertSame('2027-03-03', MarketplaceListing::find($id)->available_until->toDateString());
        Carbon::setTestNow(Carbon::parse('2027-03-04 09:00', 'Asia/Dhaka'));
        Artisan::call('ecocycle:marketplace-daily');
        $this->assertSame('expired', MarketplaceListing::find($id)->status->value);
        $this->as($this->buyer)->postJson("/api/v1/marketplace/listings/{$id}/renew")->assertNotFound();
        $this->as($this->seller)->postJson("/api/v1/marketplace/listings/{$id}/renew")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.available_until', '2027-04-03');
    }

    public function test_photos_are_cleaned_private_and_at_most_six(): void
    {
        $id = $this->postListing($this->seller, ['photos' => array_map(fn ($i) => $this->photo("p{$i}.jpg"), range(1, 6))])->assertCreated()->json('data.id');
        $this->as($this->seller)->post("/api/v1/marketplace/listings/{$id}/photos", ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertStatus(422);
        $l = MarketplaceListing::with('photos')->find($id);
        $this->assertCount(6, $l->photos);
        $this->assertStringStartsWith("marketplace/listings/{$id}/", $l->photos[0]->path);
        $this->assertSame(16, strlen((string) $l->photos[0]->phash));
        $url = $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$id}")->json('data.photos.0.url');
        $this->assertStringContainsString('expiration=', (string) $url); // a temporary link (signed on the real disk)
        $this->as($this->userWithRole(RoleSlug::CollectionAgent))->getJson("/api/v1/marketplace/listings/{$id}")->assertOk(); // every role can browse
    }
}
