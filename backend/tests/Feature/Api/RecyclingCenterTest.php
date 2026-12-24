<?php

namespace Tests\Feature\Api;

use App\Enums\CenterOperatingStatus;
use App\Enums\CollectionStatus;
use App\Enums\ProcessingStatus;
use App\Enums\RoleSlug;
use App\Enums\TrackingStatus;
use App\Models\Collection;
use App\Models\CollectionRequest;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterSpecialHour;
use App\Models\RecyclingProcessingLog;
use App\Models\RecyclingTransaction;
use App\Models\User;
use App\Models\WasteCategory;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 17: recycling center management. */
class RecyclingCenterTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Dhaka';

    private User $admin;

    private User $manager;

    private WasteCategory $plastic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->manager = $this->userWithRole(RoleSlug::RecyclingCenterManager, ['name' => 'Mina Manager']);
        $this->plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
    }

    private function as(User $user): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($user);
    }

    private function center(array $attributes = []): RecyclingCenter
    {
        return RecyclingCenter::factory()->create(['manager_id' => $this->manager->id, 'processing_capacity' => 0] + $attributes);
    }

    /** A pickup of $resident's that was collected (not yet received by any center). */
    private function collectedPickup(User $resident, float $kg = 10): Collection
    {
        $request = CollectionRequest::factory()->create(['user_id' => $resident->id, 'waste_category_id' => $this->plastic->id]);

        return Collection::factory()->collected()->create(['collection_request_id' => $request->id, 'actual_weight' => $kg]);
    }

    private function hour(RecyclingCenter $c, int $weekday, string $opens, string $closes): void
    {
        RecyclingCenterHour::forceCreate(['recycling_center_id' => $c->id, 'weekday' => $weekday, 'opens_at' => $opens, 'closes_at' => $closes]);
    }

    private function openAt(RecyclingCenter $c, string $dhakaTime): array
    {
        return app(CenterHoursService::class)->openNow($c->fresh(), Carbon::parse($dhakaTime, self::TZ));
    }

    private function centerPayload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Mirpur Plastic Hub', 'registration_number' => 'REG-1001', 'phone' => '+8801711000000',
            'division' => 'Dhaka', 'district' => 'Dhaka', 'street_address' => 'Road 3, Mirpur 10',
            'latitude' => 23.8069, 'longitude' => 90.3687, 'processing_capacity' => 1000, 'storage_capacity_kg' => 500,
        ];
    }

    // --- Access ------------------------------------------------------------------------------

    public function test_each_role_reaches_only_its_part(): void
    {
        $center = $this->center();
        foreach ([RoleSlug::Resident, RoleSlug::CollectionAgent] as $role) {
            $user = $this->userWithRole($role);
            $this->as($user)->getJson('/api/v1/recycling-centers')->assertOk();
            $this->as($user)->getJson('/api/v1/recycling-center')->assertForbidden();
            $this->as($user)->getJson('/api/v1/admin/recycling-centers')->assertForbidden();
            $this->as($user)->getJson('/api/v1/recycling-records')->assertForbidden();
        }
        $this->as($this->manager)->getJson('/api/v1/admin/recycling-centers')->assertForbidden();
        $this->as($this->manager)->getJson('/api/v1/recycling-center')->assertOk()->assertJsonPath('data.0.id', $center->id);
        $this->as($this->admin)->getJson("/api/v1/admin/recycling-centers/{$center->id}")->assertOk();
    }

    public function test_a_manager_opening_another_center_gets_404(): void
    {
        $other = RecyclingCenter::factory()->create(['manager_id' => $this->userWithRole(RoleSlug::RecyclingCenterManager)->id]);

        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$other->id}")->assertNotFound();
        $this->as($this->manager)->putJson("/api/v1/recycling-center/{$other->id}/hours", ['periods' => []])->assertNotFound();
        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$other->id}/records", ['source' => 'direct', 'received_weight' => 5, 'waste_category_id' => $this->plastic->id])->assertNotFound();
    }

    public function test_unverified_centers_are_hidden_until_an_admin_verifies_them(): void
    {
        $this->as($this->manager)->postJson('/api/v1/recycling-center', $this->centerPayload())
            ->assertCreated()->assertJsonPath('data.verification_status', 'pending');
        $center = RecyclingCenter::where('registration_number', 'REG-1001')->firstOrFail();
        $resident = $this->userWithRole(RoleSlug::Resident);

        $this->as($resident)->getJson('/api/v1/recycling-centers')->assertOk()->assertJsonCount(0, 'data');
        $this->as($resident)->getJson("/api/v1/recycling-centers/{$center->id}")->assertNotFound();

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/reject", [])->assertUnprocessable();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/verify")->assertOk()->assertJsonPath('data.verification_status', 'verified');

        $this->as($resident)->getJson('/api/v1/recycling-centers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mirpur Plastic Hub');
        $this->as($resident)->getJson("/api/v1/recycling-centers/{$center->id}")->assertOk();
    }

    public function test_a_rejected_application_keeps_its_reason_and_stays_hidden(): void
    {
        $center = $this->center(['verification_status' => 'pending']);

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/reject", ['reason' => 'License is unreadable'])
            ->assertOk()->assertJsonPath('data.verification_status', 'rejected')->assertJsonPath('data.rejection_reason', 'License is unreadable');
        $this->as($this->userWithRole(RoleSlug::Resident))->getJson("/api/v1/recycling-centers/{$center->id}")->assertNotFound();
    }

    public function test_only_a_recycling_center_manager_can_be_assigned(): void
    {
        $center = $this->center(['manager_id' => null]);
        $resident = $this->userWithRole(RoleSlug::Resident);

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/manager", ['manager_id' => $resident->id])->assertUnprocessable();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/manager", ['manager_id' => $this->manager->id])
            ->assertOk()->assertJsonPath('data.manager.id', $this->manager->id);
    }

    public function test_residents_see_public_fields_only_and_license_files_stay_private(): void
    {
        Storage::fake('local');
        $license = UploadedFile::fake()->createWithContent('license.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $id = $this->as($this->admin)->post('/api/v1/admin/recycling-centers', $this->centerPayload(['license_number' => 'DoE-55', 'license_file' => $license]), ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $center = RecyclingCenter::findOrFail($id);
        $this->assertNotNull($center->license_file_path);
        Storage::disk('local')->assertExists($center->license_file_path);
        $this->assertStringNotContainsString('public', $center->license_file_path);

        $this->as($this->userWithRole(RoleSlug::Resident))->getJson("/api/v1/recycling-centers/{$id}")->assertOk()
            ->assertJsonMissingPath('data.license_file_url')
            ->assertJsonMissingPath('data.license_number')
            ->assertJsonMissingPath('data.registration_number')
            ->assertJsonMissingPath('data.manager')
            ->assertJsonMissingPath('data.capacity');
    }

    public function test_registration_numbers_are_unique_even_among_archived_centers(): void
    {
        $archived = $this->center(['registration_number' => 'REG-1001']);
        $archived->delete();

        $this->as($this->admin)->postJson('/api/v1/admin/recycling-centers', $this->centerPayload(['registration_number' => 'reg-1001']))
            ->assertUnprocessable()->assertJsonValidationErrors('registration_number');
    }

    public function test_locations_outside_bangladesh_are_refused(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/recycling-centers', $this->centerPayload(['latitude' => 51.5, 'longitude' => -0.12]))
            ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
    }

    public function test_a_managers_name_change_waits_for_an_admin_but_the_phone_does_not(): void
    {
        $center = $this->center(['name' => 'Old Name']);

        $this->as($this->manager)->putJson("/api/v1/recycling-center/{$center->id}", ['name' => 'New Name', 'phone' => '+8801799999999'])
            ->assertOk()->assertJsonPath('data.name', 'Old Name')->assertJsonPath('data.phone', '+8801799999999')
            ->assertJsonPath('data.pending_changes.name', 'New Name');

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/changes", ['approve' => true])
            ->assertOk()->assertJsonPath('data.name', 'New Name')->assertJsonPath('data.pending_changes', null);
    }

    public function test_the_license_warning_is_shown_to_admins_only(): void
    {
        $center = $this->center(['license_expires_on' => now(self::TZ)->addDays(10)->toDateString()]);

        $this->assertNotNull($this->as($this->admin)->getJson("/api/v1/admin/recycling-centers/{$center->id}")->json('data.license_warning'));
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$center->id}")->assertJsonPath('data.license_warning', null);

        $this->artisan('ecocycle:check-recycling-licenses')->assertSuccessful();
        $this->assertSame(now(self::TZ)->addDays(10)->toDateString(), $center->fresh()->license_warned_for?->toDateString());
    }

    public function test_archiving_is_blocked_while_waste_is_in_storage(): void
    {
        $center = $this->center();
        $tx = RecyclingTransaction::factory()->create(['recycling_center_id' => $center->id, 'collection_id' => null, 'processing_status' => ProcessingStatus::Sorting, 'received_weight' => 10]);

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/archive")->assertStatus(409);

        $tx->forceFill(['processing_status' => ProcessingStatus::Completed, 'recycled_weight' => 10, 'rejected_weight' => 0])->save();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/archive")->assertOk();
        $this->assertSoftDeleted($center);
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$center->id}")->assertNotFound();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$center->id}/restore")->assertOk();
        $this->assertNotSoftDeleted($center);
    }

    // --- Open now ----------------------------------------------------------------------------

    public function test_open_now_before_during_and_after_the_hours(): void
    {
        $c = $this->center();
        $this->hour($c, 1, '09:00', '17:00'); // 2027-01-11 is a Monday

        $before = $this->openAt($c, '2027-01-11 08:30');
        $this->assertSame('closed', $before['state']);
        $this->assertStringStartsWith('2027-01-11T09:00:00', Carbon::parse($before['next_open_at'])->setTimezone(self::TZ)->toIso8601String());
        $this->assertSame('open', $this->openAt($c, '2027-01-11 12:00')['state']);
        $this->assertSame('closed', $this->openAt($c, '2027-01-11 17:00')['state']);
        // Next opening after Monday's close is the following Monday.
        $this->assertStringStartsWith('2027-01-18T09:00', Carbon::parse($this->openAt($c, '2027-01-11 18:00')['next_open_at'])->setTimezone(self::TZ)->toIso8601String());
    }

    public function test_open_now_after_midnight_and_with_two_periods(): void
    {
        $night = $this->center();
        $this->hour($night, 1, '20:00', '02:00');
        $this->assertSame('open', $this->openAt($night, '2027-01-11 23:30')['state']);
        $this->assertSame('open', $this->openAt($night, '2027-01-12 01:30')['state']); // Tuesday morning, Monday's period
        $this->assertSame('closed', $this->openAt($night, '2027-01-12 02:30')['state']);

        $split = $this->center();
        $this->hour($split, 1, '09:00', '13:00');
        $this->hour($split, 1, '14:00', '17:00');
        $this->assertSame('open', $this->openAt($split, '2027-01-11 10:00')['state']);
        $lunch = $this->openAt($split, '2027-01-11 13:30');
        $this->assertSame('closed', $lunch['state']);
        $this->assertStringStartsWith('2027-01-11T14:00', Carbon::parse($lunch['next_open_at'])->setTimezone(self::TZ)->toIso8601String());
        $this->assertSame('open', $this->openAt($split, '2027-01-11 15:00')['state']);
    }

    public function test_special_dates_closed_status_and_missing_hours(): void
    {
        $c = $this->center();
        $this->hour($c, 1, '09:00', '17:00');
        RecyclingCenterSpecialHour::forceCreate(['recycling_center_id' => $c->id, 'date' => '2027-01-11', 'is_closed' => true, 'reason' => 'Holiday']);
        $holiday = $this->openAt($c, '2027-01-11 12:00');
        $this->assertSame('closed', $holiday['state']);
        $this->assertSame('Closed today', $holiday['label']);

        RecyclingCenterSpecialHour::forceCreate(['recycling_center_id' => $c->id, 'date' => '2027-01-18', 'is_closed' => false, 'opens_at' => '10:00', 'closes_at' => '12:00']);
        $this->assertSame('closed', $this->openAt($c, '2027-01-18 09:30')['state']);
        $this->assertSame('open', $this->openAt($c, '2027-01-18 11:00')['state']);

        $c->forceFill(['operating_status' => CenterOperatingStatus::TemporarilyClosed])->save();
        $this->assertSame('closed', $this->openAt($c, '2027-01-25 12:00')['state']);

        $empty = $this->center();
        $none = $this->openAt($empty, '2027-01-11 12:00');
        $this->assertSame('unknown', $none['state']);
        $this->assertSame('Hours not available', $none['label']);
    }

    public function test_the_daily_command_reopens_centers_whose_date_has_come(): void
    {
        $today = now(self::TZ)->toDateString();
        $due = $this->center(['operating_status' => CenterOperatingStatus::TemporarilyClosed, 'reopens_on' => $today]);
        $later = $this->center(['operating_status' => CenterOperatingStatus::TemporarilyClosed, 'reopens_on' => now(self::TZ)->addDays(3)->toDateString()]);

        $this->artisan('ecocycle:reopen-recycling-centers')->assertSuccessful();

        $this->assertSame(CenterOperatingStatus::Open, $due->fresh()->operating_status);
        $this->assertNull($due->fresh()->reopens_on);
        $this->assertSame(CenterOperatingStatus::TemporarilyClosed, $later->fresh()->operating_status);
    }

    public function test_overlapping_hours_are_refused_and_valid_ones_saved(): void
    {
        $c = $this->center();

        $this->as($this->manager)->putJson("/api/v1/recycling-center/{$c->id}/hours", ['periods' => [
            ['weekday' => 1, 'opens_at' => '09:00', 'closes_at' => '13:00'],
            ['weekday' => 1, 'opens_at' => '12:00', 'closes_at' => '15:00'],
        ]])->assertUnprocessable();
        // Sunday night past midnight runs into Monday morning.
        $this->as($this->manager)->putJson("/api/v1/recycling-center/{$c->id}/hours", ['periods' => [
            ['weekday' => 7, 'opens_at' => '22:00', 'closes_at' => '03:00'],
            ['weekday' => 1, 'opens_at' => '02:00', 'closes_at' => '06:00'],
        ]])->assertUnprocessable();
        $this->as($this->manager)->putJson("/api/v1/recycling-center/{$c->id}/hours", ['periods' => [
            ['weekday' => 1, 'opens_at' => '09:00', 'closes_at' => '13:00'],
            ['weekday' => 1, 'opens_at' => '14:00', 'closes_at' => '17:00'],
        ]])->assertOk()->assertJsonCount(2, 'data.hours');
    }

    public function test_status_full_and_a_reopening_date_in_the_past_is_refused(): void
    {
        $c = $this->center();
        $this->as($this->manager)->patchJson("/api/v1/recycling-center/{$c->id}/status", ['operating_status' => 'temporarily_closed', 'reopens_on' => now(self::TZ)->subDay()->toDateString()])->assertUnprocessable();
        $this->as($this->manager)->patchJson("/api/v1/recycling-center/{$c->id}/status", ['operating_status' => 'full', 'status_note' => 'Yard full'])
            ->assertOk()->assertJsonPath('data.operating_status', 'full');
    }

    // --- Materials ---------------------------------------------------------------------------

    public function test_hazardous_materials_wait_for_an_admin(): void
    {
        $c = $this->center();
        $hazardous = WasteCategory::factory()->create(['name' => 'Hazardous', 'slug' => 'hazardous']);

        $res = $this->as($this->manager)->putJson("/api/v1/recycling-center/{$c->id}/materials", ['materials' => [
            ['waste_category_id' => $this->plastic->id], ['waste_category_id' => $hazardous->id],
        ]])->assertOk();
        $rows = collect($res->json('data.materials'))->keyBy('category_slug');
        $this->assertSame('approved', $rows['plastic']['approval_status']);
        $this->assertSame('pending', $rows['hazardous']['approval_status']);

        $resident = $this->userWithRole(RoleSlug::Resident);
        $this->as($resident)->getJson("/api/v1/recycling-centers?waste_category_id={$hazardous->id}")->assertJsonCount(0, 'data');
        $this->as($resident)->getJson("/api/v1/recycling-centers?waste_category_id={$this->plastic->id}")->assertJsonCount(1, 'data');

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/{$c->id}/materials/{$rows['hazardous']['id']}", ['approve' => true])->assertOk();
        $this->as($resident)->getJson("/api/v1/recycling-centers?waste_category_id={$hazardous->id}")->assertJsonCount(1, 'data');
    }

    // --- Capacity ----------------------------------------------------------------------------

    public function test_capacity_not_set_warning_and_full(): void
    {
        $c = $this->center(['storage_capacity_kg' => null]);
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/capacity")
            ->assertJsonPath('data.storage.state', 'not_set')->assertJsonPath('data.storage.label', 'Not set')->assertJsonPath('data.today.state', 'not_set');

        $c->forceFill(['storage_capacity_kg' => 100])->save();
        RecyclingTransaction::factory()->create(['recycling_center_id' => $c->id, 'collection_id' => null, 'processing_status' => ProcessingStatus::Received, 'received_weight' => 80, 'transaction_date' => now()]);
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/capacity")
            ->assertJsonPath('data.storage.percent', 80)->assertJsonPath('data.storage.state', 'warning')->assertJsonPath('data.suggest_full', false);

        RecyclingTransaction::factory()->create(['recycling_center_id' => $c->id, 'collection_id' => null, 'processing_status' => ProcessingStatus::Processing, 'received_weight' => 20, 'transaction_date' => now()]);
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/capacity")
            ->assertJsonPath('data.storage.percent', 100)->assertJsonPath('data.storage.state', 'full')->assertJsonPath('data.suggest_full', true);
        $this->assertSame(CenterOperatingStatus::Open, $c->fresh()->operating_status); // only suggested, never automatic
    }

    public function test_going_over_capacity_asks_for_confirmation(): void
    {
        $c = $this->center(['storage_capacity_kg' => 50]);
        $body = ['source' => 'direct', 'waste_category_id' => $this->plastic->id, 'received_weight' => 60, 'supplier_note' => 'Walk-in trader'];

        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", $body)
            ->assertStatus(409)->assertJsonPath('requires_confirmation', true);
        $this->assertSame(0, RecyclingTransaction::count());

        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", $body + ['confirm' => true])->assertCreated()
            ->assertJsonPath('data.capacity.storage.state', 'full');
    }

    // --- Records -----------------------------------------------------------------------------

    public function test_a_pickup_is_received_once_and_continues_the_collection_flow(): void
    {
        $c = $this->center();
        $resident = $this->userWithRole(RoleSlug::Resident);
        $run = $this->collectedPickup($resident, 12.5);

        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/incoming")->assertOk()->assertJsonPath('data.0.collection_id', $run->id);
        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", ['source' => 'collection', 'collection_id' => $run->id])
            ->assertCreated()->assertJsonPath('data.received_weight', 12.5)->assertJsonPath('data.status', 'received');

        $this->assertSame(CollectionStatus::Delivered, $run->fresh()->collection_status);
        $this->assertSame(1, $run->trackingEvents()->where('status', TrackingStatus::Delivered->value)->count());

        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", ['source' => 'collection', 'collection_id' => $run->id])->assertStatus(409);
        $this->assertSame(1, RecyclingTransaction::count());
        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/incoming")->assertJsonCount(0, 'data');
    }

    public function test_a_pickup_not_yet_collected_cannot_be_received(): void
    {
        $c = $this->center();
        $request = CollectionRequest::factory()->create(['waste_category_id' => $this->plastic->id]);
        $run = Collection::factory()->create(['collection_request_id' => $request->id, 'collection_status' => CollectionStatus::Assigned]);

        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", ['source' => 'collection', 'collection_id' => $run->id])
            ->assertUnprocessable()->assertJsonValidationErrors('collection_id');
    }

    public function test_only_valid_next_steps_and_weight_rules(): void
    {
        $c = $this->center();
        $id = $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", ['source' => 'direct', 'waste_category_id' => $this->plastic->id, 'received_weight' => 100])->json('data.id');
        $url = "/api/v1/recycling-center/{$c->id}/records/{$id}/status";

        $this->as($this->manager)->patchJson($url, ['status' => 'completed', 'recycled_weight' => 90, 'rejected_weight' => 10])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->as($this->manager)->patchJson($url, ['status' => 'sorting'])->assertOk();
        $this->as($this->manager)->patchJson($url, ['status' => 'processing'])->assertOk();
        $this->as($this->manager)->patchJson($url, ['status' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('recycled_weight');
        $this->as($this->manager)->patchJson($url, ['status' => 'completed', 'recycled_weight' => 90, 'rejected_weight' => 20])->assertUnprocessable()->assertJsonValidationErrors('recycled_weight');
        $this->as($this->manager)->patchJson($url, ['status' => 'completed', 'recycled_weight' => 80, 'rejected_weight' => 10])->assertUnprocessable()->assertJsonValidationErrors('loss_note');
        $this->as($this->manager)->patchJson($url, ['status' => 'completed', 'recycled_weight' => 80, 'rejected_weight' => 10, 'loss_note' => 'Moisture lost while drying'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        // Final: the manager cannot change it; every step was logged.
        $this->as($this->manager)->patchJson($url, ['status' => 'rejected'])->assertUnprocessable();
        $this->assertSame(['received', 'sorting', 'processing', 'completed'], RecyclingProcessingLog::where('recycling_transaction_id', $id)->orderBy('id')->get()->map(fn ($l) => $l->new_status?->value ?? $l->new_status)->all());
    }

    public function test_only_an_admin_corrects_a_final_record_with_a_reason(): void
    {
        $c = $this->center();
        $tx = RecyclingTransaction::factory()->create(['recycling_center_id' => $c->id, 'collection_id' => null, 'processing_status' => ProcessingStatus::Completed,
            'received_weight' => 50, 'recycled_weight' => 45, 'rejected_weight' => 5]);
        $open = RecyclingTransaction::factory()->create(['recycling_center_id' => $c->id, 'collection_id' => null, 'processing_status' => ProcessingStatus::Sorting, 'received_weight' => 10]);

        $this->as($this->manager)->patchJson("/api/v1/admin/recycling-records/{$tx->id}/correct", ['reason' => 'x', 'recycled_weight' => 40])->assertForbidden();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-records/{$tx->id}/correct", ['recycled_weight' => 40])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-records/{$open->id}/correct", ['reason' => 'Typo', 'recycled_weight' => 5])->assertStatus(409);
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-records/{$tx->id}/correct", ['reason' => 'Scale was off', 'recycled_weight' => 40, 'rejected_weight' => 10])
            ->assertOk()->assertJsonPath('data.recycled_weight', 40);

        $fresh = $tx->fresh();
        $this->assertSame('Scale was off', $fresh->correction_reason);
        $this->assertSame($this->admin->id, $fresh->corrected_by);
        $this->assertTrue(RecyclingProcessingLog::where('recycling_transaction_id', $tx->id)->where('note', 'like', 'Correction:%')->exists());
    }

    public function test_processing_logs_are_never_edited(): void
    {
        $tx = RecyclingTransaction::factory()->create(['recycling_center_id' => $this->center()->id, 'collection_id' => null]);
        $log = RecyclingProcessingLog::forceCreate(['recycling_transaction_id' => $tx->id, 'new_status' => 'received']);

        $this->expectException(\LogicException::class);
        $log->forceFill(['note' => 'changed'])->save();
    }

    public function test_statistics_and_a_csv_safe_from_formula_injection(): void
    {
        $c = $this->center();
        RecyclingTransaction::factory()->create(['recycling_center_id' => $c->id, 'collection_id' => null, 'waste_category_id' => $this->plastic->id,
            'processing_status' => ProcessingStatus::Completed, 'received_weight' => 100, 'recycled_weight' => 90, 'rejected_weight' => 10,
            'loss_note' => '=HYPERLINK("http://evil")', 'transaction_date' => now()]);

        $this->as($this->manager)->getJson("/api/v1/recycling-center/{$c->id}/statistics")->assertOk()
            ->assertJsonPath('data.totals.received_kg', 100)->assertJsonPath('data.totals.recovery_rate', 90);

        $csv = (string) $this->as($this->manager)->get("/api/v1/recycling-center/{$c->id}/statistics?format=csv")->assertOk()->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);
    }

    // --- Reviews -----------------------------------------------------------------------------

    public function test_only_a_resident_whose_waste_the_center_received_can_review_once(): void
    {
        $c = $this->center();
        $resident = $this->userWithRole(RoleSlug::Resident, ['name' => 'Rahima Akter']);

        $this->as($resident)->postJson("/api/v1/recycling-centers/{$c->id}/reviews", ['rating' => 5])->assertForbidden();
        $this->as($resident)->getJson("/api/v1/recycling-centers/{$c->id}")->assertJsonPath('data.can_review.allowed', false);

        $run = $this->collectedPickup($resident);
        $this->as($this->manager)->postJson("/api/v1/recycling-center/{$c->id}/records", ['source' => 'collection', 'collection_id' => $run->id])->assertCreated();

        $id = $this->as($resident)->postJson("/api/v1/recycling-centers/{$c->id}/reviews", ['rating' => 4, 'comment' => '<b>Good</b> service'])
            ->assertCreated()->assertJsonPath('data.author', 'Rahima')->assertJsonPath('data.comment', 'Good service')->json('data.id');
        $this->as($resident)->postJson("/api/v1/recycling-centers/{$c->id}/reviews", ['rating' => 3])->assertStatus(409);
        $this->as($resident)->putJson("/api/v1/recycling-centers/{$c->id}/reviews/{$id}", ['rating' => 5])->assertOk()->assertJsonPath('data.rating', 5);

        // Someone else's review: 404.
        $this->as($this->userWithRole(RoleSlug::Resident))->putJson("/api/v1/recycling-centers/{$c->id}/reviews/{$id}", ['rating' => 1])->assertNotFound();
        $this->as($resident)->postJson("/api/v1/recycling-centers/{$c->id}/reviews", ['rating' => 6])->assertUnprocessable();
    }

    public function test_managers_and_staff_cannot_review_their_center(): void
    {
        $c = $this->center();
        $service = app(CenterReviewService::class);

        $this->assertFalse($service->reviewEligibility($this->manager, $c)['allowed']);
        $this->assertFalse($service->reviewEligibility($this->admin, $c)['allowed']);
        $this->as($this->manager)->postJson("/api/v1/recycling-centers/{$c->id}/reviews", ['rating' => 5])->assertForbidden();
    }

    public function test_hidden_reviews_leave_the_average_and_managers_reply_once_and_report(): void
    {
        $c = $this->center();
        $this->as($this->userWithRole(RoleSlug::Resident))->getJson("/api/v1/recycling-centers/{$c->id}")->assertJsonPath('data.rating.label', 'No reviews yet');

        $reviews = [];
        foreach ([5, 1] as $rating) {
            $user = $this->userWithRole(RoleSlug::Resident);
            $reviews[] = RecyclingCenterReview::forceCreate(['recycling_center_id' => $c->id, 'user_id' => $user->id, 'rating' => $rating, 'status' => 'published']);
        }
        $resident = $this->userWithRole(RoleSlug::Resident);
        $this->as($resident)->getJson("/api/v1/recycling-centers/{$c->id}")->assertJsonPath('data.rating.average', 3)->assertJsonPath('data.rating.count', 2);

        $base = "/api/v1/recycling-center/{$c->id}/reviews/{$reviews[1]->id}";
        $this->as($this->manager)->postJson("{$base}/reply", ['reply' => 'Sorry to hear that.'])->assertOk();
        $this->as($this->manager)->postJson("{$base}/reply", ['reply' => 'Again'])->assertStatus(409);
        $this->as($this->manager)->postJson("{$base}/report", ['reason' => 'Not about our center'])->assertCreated();
        $this->as($this->manager)->patchJson("/api/v1/admin/recycling-centers/reviews/{$reviews[1]->id}/hide", ['reason' => 'x'])->assertForbidden();

        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/reviews/{$reviews[1]->id}/hide", [])->assertUnprocessable();
        $this->as($this->admin)->patchJson("/api/v1/admin/recycling-centers/reviews/{$reviews[1]->id}/hide", ['reason' => 'Off topic'])->assertOk();

        $this->as($resident)->getJson("/api/v1/recycling-centers/{$c->id}")->assertJsonPath('data.rating.average', 5)->assertJsonPath('data.rating.count', 1);
        $this->as($resident)->getJson("/api/v1/recycling-centers/{$c->id}/reviews")->assertJsonCount(1, 'data');
    }

    // --- Search ------------------------------------------------------------------------------

    public function test_distance_search_and_rating_filters(): void
    {
        $near = $this->center(['name' => 'Dhanmondi Depot', 'latitude' => 23.7465, 'longitude' => 90.3760, 'area' => 'Dhanmondi']);
        $far = $this->center(['name' => 'Tongi Depot', 'latitude' => 24.0500, 'longitude' => 90.4200, 'district' => 'Gazipur', 'area' => 'Tongi']); // ~34 km away
        RecyclingCenterReview::forceCreate(['recycling_center_id' => $far->id, 'user_id' => $this->userWithRole(RoleSlug::Resident)->id, 'rating' => 5, 'status' => 'published']);
        $resident = $this->userWithRole(RoleSlug::Resident);

        // Without radius_km the default search radius (25 km) applies.
        $this->as($resident)->getJson('/api/v1/recycling-centers?latitude=23.75&longitude=90.38')->assertJsonCount(1, 'data');
        $res = $this->as($resident)->getJson('/api/v1/recycling-centers?latitude=23.75&longitude=90.38&radius_km=100')->assertOk();
        $this->assertSame([$near->id, $far->id], array_column($res->json('data'), 'id'));
        $this->assertLessThan(2000, $res->json('data.0.distance_m'));

        $this->as($resident)->getJson('/api/v1/recycling-centers?latitude=23.75&longitude=90.38&radius_km=10')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $near->id);
        $this->as($resident)->getJson('/api/v1/recycling-centers?search=tongi')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $far->id);
        $this->as($resident)->getJson('/api/v1/recycling-centers?area=Dhanmondi')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $near->id);
        $this->as($resident)->getJson('/api/v1/recycling-centers?min_rating=4')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $far->id);
        $this->as($resident)->getJson('/api/v1/recycling-centers/map')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_open_now_filter(): void
    {
        $this->travelTo(Carbon::parse('2027-01-11 10:00', self::TZ)); // Monday
        $open = $this->center(['name' => 'Open one']);
        $this->hour($open, 1, '09:00', '17:00');
        $closed = $this->center(['name' => 'Closed one']);
        $this->hour($closed, 2, '09:00', '17:00');

        $this->as($this->userWithRole(RoleSlug::Resident))->getJson('/api/v1/recycling-centers?open_now=1')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id)->assertJsonPath('data.0.open.state', 'open');
    }
}
