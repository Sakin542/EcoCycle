<?php

namespace Tests\Feature\Api;

use App\Enums\OrganizationType;
use App\Enums\OrgVerificationStatus;
use App\Enums\RoleSlug;
use App\Models\Organization;
use App\Models\OrganizationVerification;
use App\Services\Marketplace\MarketplaceAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\MarketplaceFixtures;
use Tests\TestCase;

/** STEP 20 Part A: verified recyclers and NGOs. */
class MarketplaceVerificationTest extends TestCase
{
    use MarketplaceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
    }

    private function apply(array $over = [], $as = null)
    {
        return $this->as($as ?? $this->seller)->post('/api/v1/organizations/verification', $over + [
            'name' => 'Paper Point Recyclers', 'type' => 'recycler', 'license_number' => 'DoE-2026-1234',
            'materials' => [$this->paper->id], 'service_area' => 'Mirpur, Dhaka',
            'documents' => [UploadedFile::fake()->create('trade-license.pdf', 120, 'application/pdf')],
        ], ['Accept' => 'application/json']);
    }

    public function test_applying_makes_the_user_owner_and_nothing_is_verified_until_an_admin_approves(): void
    {
        $id = $this->apply()->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        // The admin opens the document through a private, expiring link (never a public URL).
        $doc = $this->as($this->admin)->getJson("/api/v1/admin/marketplace/verifications/{$id}")->assertOk()->assertJsonPath('data.documents', 1)->json('data.document_links.0');
        $this->assertStringEndsWith('.pdf', $doc['name']);
        $this->assertStringContainsString('expiration=', $doc['url']);
        $v = OrganizationVerification::findOrFail($id);
        $org = Organization::findOrFail($v->organization_id);
        $this->assertSame('owner', $org->members()->first()->pivot->role);
        $this->assertFalse(app(MarketplaceAccess::class)->isVerified($org, OrganizationType::Recycler));
        $this->assertFalse(app(MarketplaceAccess::class)->canBuy($this->seller));
        // An existing organization without a check is not verified either.
        $existing = Organization::factory()->create(['organization_type' => 'recycler']);
        $this->assertFalse(app(MarketplaceAccess::class)->isVerified($existing, OrganizationType::Recycler));

        $this->as($this->admin)->postJson("/api/v1/admin/marketplace/verifications/{$id}/reject", ['reason' => 'License unreadable'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertTrue($this->seller->appNotifications()->where('data->dedupe_key', "verification:{$id}:rejected")->exists());
        $id2 = $this->apply(['organization_id' => $org->id, 'name' => null])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/marketplace/verifications/{$id2}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertTrue(app(MarketplaceAccess::class)->canBuy($this->seller));
        $this->as($this->seller)->getJson("/api/v1/marketplace/organizations/{$org->id}")->assertOk()->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.badge', 'Verified recycler')->assertJsonPath('data.rating.label', 'No ratings yet');
    }

    public function test_only_owners_and_admins_act_and_members_of_the_organization_cannot_approve_it(): void
    {
        $id = $this->apply()->json('data.id');
        $org = Organization::findOrFail(OrganizationVerification::findOrFail($id)->organization_id);
        $stranger = $this->userWithRole(RoleSlug::Resident);
        $this->as($stranger)->postJson("/api/v1/organizations/{$org->id}", ['name' => 'Hijacked'])->assertNotFound();
        $org->members()->attach($this->admin->id, ['role' => 'member', 'joined_at' => now()]);
        $this->as($this->admin)->postJson("/api/v1/admin/marketplace/verifications/{$id}/approve")->assertForbidden();
        $this->as($this->seller)->postJson("/api/v1/admin/marketplace/verifications/{$id}/approve")->assertForbidden();
        $this->as($this->admin2)->postJson("/api/v1/admin/marketplace/verifications/{$id}/approve")->assertOk();
    }

    public function test_changing_the_name_or_documents_needs_a_new_check(): void
    {
        $this->assertTrue(app(MarketplaceAccess::class)->canBuy($this->buyer));
        $this->as($this->buyer)->post("/api/v1/organizations/{$this->recycler->id}", ['phone' => '01811111111'], ['Accept' => 'application/json'])->assertOk();
        $this->assertTrue(app(MarketplaceAccess::class)->canBuy($this->buyer)); // a phone change keeps the badge
        $this->as($this->buyer)->post("/api/v1/organizations/{$this->recycler->id}", ['name' => 'Green Loop Ltd'], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('message', 'Saved. Because the name, number or documents changed, a new check is needed before the badge comes back.');
        $this->assertFalse(app(MarketplaceAccess::class)->canBuy($this->buyer));
        $this->assertSame(1, OrganizationVerification::where('organization_id', $this->recycler->id)->where('status', 'pending')->count());
    }

    public function test_warning_30_days_ahead_then_expiry_stops_buying(): void
    {
        $v = OrganizationVerification::where('organization_id', $this->recycler->id)->where('status', 'approved')->sole();
        $v->forceFill(['expires_on' => '2027-02-20'])->save();
        Artisan::call('ecocycle:marketplace-daily');
        Artisan::call('ecocycle:marketplace-daily');
        $this->assertSame(1, $this->buyer->appNotifications()->where('data->dedupe_key', "verification:{$v->id}:warn")->count());
        Carbon::setTestNow(Carbon::parse('2027-02-21 09:00', 'Asia/Dhaka'));
        $this->assertFalse(app(MarketplaceAccess::class)->canBuy($this->buyer)); // already invalid after the date
        Artisan::call('ecocycle:marketplace-daily');
        $this->assertSame(OrgVerificationStatus::Expired, $v->fresh()->status);
        $this->postListing($this->buyer, ['kind' => 'buy', 'photos' => null])->assertForbidden();
    }

    public function test_a_verified_active_center_buys_without_a_second_application(): void
    {
        $this->assertTrue(app(MarketplaceAccess::class)->canBuy($this->manager));
        $this->center->forceFill(['verification_status' => 'pending'])->save();
        $this->assertFalse(app(MarketplaceAccess::class)->canBuy($this->manager));
    }
}
