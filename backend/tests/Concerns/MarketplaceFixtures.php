<?php

namespace Tests\Concerns;

use App\Enums\RoleSlug;
use App\Models\Organization;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Models\WasteCategory;
use App\Services\Marketplace\OrganizationVerificationService;
use Database\Seeders\ModerationWordSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** STEP 20 test data: sellers, a verified recycler, a verified center, staff, materials. */
trait MarketplaceFixtures
{
    protected User $seller;

    protected User $buyer;

    protected User $admin;

    protected User $admin2;

    protected User $manager;

    protected Organization $recycler;

    protected RecyclingCenter $center;

    protected WasteCategory $plastic;

    protected WasteCategory $paper;

    protected WasteCategory $hazardous;

    protected function setUpMarketplace(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-01 10:00', 'Asia/Dhaka'));
        Storage::fake('local');
        $this->seed(ModerationWordSeeder::class);
        $old = ['created_at' => now()->subDays(30)];
        $this->seller = $this->userWithRole(RoleSlug::Resident, $old + ['name' => 'Rahim Uddin', 'phone' => '+8801712345678', 'email' => 'rahim.seller@example.test']);
        $this->buyer = $this->userWithRole(RoleSlug::Resident, $old + ['name' => 'Karim Buyer']);
        $this->admin = $this->userWithRole(RoleSlug::Admin, $old);
        $this->admin2 = $this->userWithRole(RoleSlug::Admin, $old);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager, $old);
        $this->plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic', 'recyclable' => 'conditional']); // as in the real catalogue
        $this->paper = WasteCategory::factory()->create(['name' => 'Paper', 'slug' => 'paper']);
        $this->hazardous = WasteCategory::factory()->create(['name' => 'Hazardous', 'slug' => 'hazardous', 'recyclable' => 'no']);
        $this->center = RecyclingCenter::factory()->create(['manager_id' => $this->manager->id, 'verification_status' => 'verified', 'status' => 'active']);
        $this->recycler = $this->verifiedRecycler($this->buyer);
    }

    protected function verifiedRecycler(User $owner, string $name = 'Green Loop Recyclers'): Organization
    {
        $svc = app(OrganizationVerificationService::class);
        $v = $svc->apply($owner, ['name' => $name, 'type' => 'recycler', 'license_number' => 'LIC-'.$owner->id, 'materials' => [$this->plastic->id, $this->paper->id], 'service_area' => 'Dhaka'],
            [UploadedFile::fake()->create('license.pdf', 50, 'application/pdf')]);
        $svc->approve($this->admin, $v);

        return Organization::query()->findOrFail($v->organization_id);
    }

    protected function photo(string $name = 'plastic.jpg', int $w = 640, int $h = 480): UploadedFile
    {
        return UploadedFile::fake()->image($name, $w, $h);
    }

    /** @param array<string, mixed> $over */
    protected function sellBody(array $over = []): array
    {
        return $over + [
            'kind' => 'sell', 'waste_category_id' => $this->plastic->id, 'expected_grade' => 'B', 'title' => 'Clean PET bottles, sorted',
            'description' => 'About 40 kg of clean, dry PET bottles. Caps removed.', 'quantity_kg' => '40.00', 'minimum_kg' => '10', 'price_per_kg' => '22.00',
            'division' => 'Dhaka', 'district' => 'Dhaka', 'upazila' => 'Dhanmondi', 'area' => 'Road 27', 'latitude' => 23.7461234, 'longitude' => 90.3742567,
            'photos' => [$this->photo()],
        ];
    }

    protected function as(User $u): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($u);
    }

    protected function postListing(User $u, array $over = [])
    {
        $body = $this->sellBody($over);
        if (($body['photos'] ?? null) === null) {
            unset($body['photos']); // "no photos": leave the field out of the form
        }
        if (array_key_exists('price_per_kg', $body) && $body['price_per_kg'] === null) {
            $body['price_per_kg'] = ''; // open to offers
        }

        return $this->as($u)->post('/api/v1/marketplace/listings', $body, ['Accept' => 'application/json']);
    }
}
