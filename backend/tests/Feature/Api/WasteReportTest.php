<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Enums\WasteReportStatus;
use App\Models\Address;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use App\Notifications\WasteReportUpdatedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Resident side: /waste-reports */
class WasteReportTest extends TestCase
{
    use RefreshDatabase;

    private WasteCategory $plastic;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Notification::fake();
        $this->plastic = WasteCategory::factory()->create(['name' => 'Plastic', 'slug' => 'plastic']);
    }

    private function resident(): User
    {
        return $this->userWithRole(RoleSlug::Resident);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Plastic bags dumped by the canal',
            'description' => 'A large pile of plastic bags has been left on the canal bank.',
            'report_type' => 'general',
            'waste_category_id' => $this->plastic->id,
            'latitude' => 23.8103,
            'longitude' => 90.4125,
            'location_description' => 'Behind the bus stand',
            'priority' => 'medium',
        ], $overrides);
    }

    private function postReport(array $payload)
    {
        return $this->post('/api/v1/waste-reports', $payload, ['Accept' => 'application/json']);
    }

    public function test_a_resident_can_create_a_report_with_photos(): void
    {
        $resident = $this->resident();

        $response = $this->withTokenFor($resident)->postReport($this->payload([
            'images' => [UploadedFile::fake()->image('one.jpg', 800, 600), UploadedFile::fake()->image('two.png', 400, 400)],
            'user_id' => 999, // ignored: the reporter comes from the token
            'status' => 'resolved', // ignored
        ]))->assertCreated();

        $report = WasteReport::firstOrFail();
        $this->assertSame($resident->id, $report->user_id);
        $this->assertSame(WasteReportStatus::Submitted, $report->status);
        $this->assertMatchesRegularExpression('/^WR-\d{4}-\d{6}$/', $report->reference_number);
        $response->assertJsonPath('data.reference_number', $report->reference_number)
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.category.slug', 'plastic')
            ->assertJsonPath('data.image_count', 2)
            ->assertJsonPath('data.can.edit', true)
            ->assertJsonPath('data.status_history.0.new_status', 'submitted')
            ->assertJsonPath('data.status_history.0.changed_by_label', 'You');

        // Stored privately under a random name, with signed links.
        foreach ($report->images as $image) {
            $this->assertStringStartsWith("waste-reports/{$report->id}/", $image->file_path);
            $this->assertDoesNotMatchRegularExpression('/one|two/', $image->file_path);
            Storage::disk('local')->assertExists($image->file_path);
        }
        $this->assertSame(['one.jpg', 'two.png'], $report->images->pluck('original_filename')->all());
        $this->assertNotNull($response->json('data.images.0.url'));

        $this->assertDatabaseHas('waste_report_status_histories', ['waste_report_id' => $report->id, 'new_status' => 'submitted', 'changed_by' => $resident->id]);
        $this->assertDatabaseHas('waste_report_priority_histories', ['waste_report_id' => $report->id, 'new_priority' => 'medium', 'changed_by' => $resident->id]);
    }

    public function test_photos_are_re_encoded_and_scaled_down(): void
    {
        $this->withTokenFor($this->resident())
            ->postReport($this->payload(['images' => [UploadedFile::fake()->image('big.jpg', 4000, 3000)]]))
            ->assertCreated();

        $image = WasteReport::firstOrFail()->images->first();
        $this->assertSame(2048, $image->width);
        $this->assertSame(1536, $image->height);
        [$w, $h] = getimagesizefromstring(Storage::disk('local')->get($image->file_path));
        $this->assertSame([2048, 1536], [$w, $h]);
    }

    public function test_a_guest_cannot_create_a_report(): void
    {
        $this->postReport($this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('waste_reports', 0);
    }

    public function test_roles_without_the_permission_and_unverified_users_cannot_create_reports(): void
    {
        $this->withTokenFor($this->userWithRole(RoleSlug::RecyclingCenterManager))->postReport($this->payload())->assertForbidden();
        $this->forgetAuthenticatedUser();
        $this->withTokenFor($this->userWithRole(RoleSlug::Resident, ['email_verified_at' => null]))->postReport($this->payload())->assertForbidden();
        $this->assertDatabaseCount('waste_reports', 0);
    }

    public function test_invalid_images_are_rejected_and_nothing_is_stored(): void
    {
        $this->withTokenFor($this->resident());

        foreach ([
            UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('script.php', 5, 'text/x-php'),
            UploadedFile::fake()->create('fake.jpg', 20, 'text/plain'),
            UploadedFile::fake()->image('tiny.jpg', 40, 40),
            UploadedFile::fake()->image('huge.jpg', 800, 600)->size(6000),
        ] as $file) {
            $this->postReport($this->payload(['images' => [$file]]))->assertUnprocessable()->assertJsonValidationErrors('images.0');
        }

        $this->postReport($this->payload(['images' => array_fill(0, 6, UploadedFile::fake()->image('a.jpg', 200, 200))]))
            ->assertUnprocessable()->assertJsonValidationErrors('images');

        $this->assertDatabaseCount('waste_reports', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_category_must_exist_and_be_active(): void
    {
        $inactive = WasteCategory::factory()->inactive()->create();
        $archived = WasteCategory::factory()->create();
        $archived->delete();
        $this->withTokenFor($this->resident());

        foreach ([999999, $inactive->id, $archived->id] as $id) {
            $this->postReport($this->payload(['waste_category_id' => $id]))->assertUnprocessable()->assertJsonValidationErrors('waste_category_id');
        }
        $this->postReport($this->payload(['waste_category_id' => null]))->assertUnprocessable()->assertJsonValidationErrors('waste_category_id');
    }

    public function test_coordinates_are_validated(): void
    {
        $this->withTokenFor($this->resident());

        $this->postReport($this->payload(['latitude' => 91]))->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postReport($this->payload(['longitude' => -181]))->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->postReport($this->payload(['latitude' => 'north']))->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postReport($this->payload(['longitude' => null]))->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->postReport($this->payload(['latitude' => null, 'longitude' => null]))->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postReport($this->payload(['latitude' => -90, 'longitude' => 180]))->assertCreated();
    }

    public function test_a_saved_address_supplies_the_location_but_only_the_users_own(): void
    {
        $resident = $this->resident();
        $address = Address::factory()->for($resident)->create(['latitude' => 23.75, 'longitude' => 90.39]);
        $other = Address::factory()->create();
        $this->withTokenFor($resident);

        $this->postReport($this->payload(['address_id' => $other->id, 'latitude' => null, 'longitude' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('address_id');

        $this->postReport($this->payload(['address_id' => $address->id, 'latitude' => null, 'longitude' => null, 'location_description' => null]))
            ->assertCreated()
            ->assertJsonPath('data.latitude', 23.75)
            ->assertJsonPath('data.address.id', $address->id);
    }

    public function test_illegal_dumping_needs_a_photo_but_not_a_category(): void
    {
        $this->withTokenFor($this->resident());
        $payload = $this->payload(['report_type' => 'illegal_dumping', 'waste_category_id' => null, 'priority' => 'high', 'observed_at' => now()->subDay()->toDateString()]);

        $this->postReport($payload)->assertUnprocessable()->assertJsonValidationErrors('images');
        $this->postReport($payload + ['images' => [UploadedFile::fake()->image('dump.jpg', 600, 400)]])
            ->assertCreated()
            ->assertJsonPath('data.report_type', 'illegal_dumping')
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.priority', 'high');

        $this->postReport(array_merge($payload, ['observed_at' => now()->addDay()->toDateString()]))->assertUnprocessable()->assertJsonValidationErrors('observed_at');
    }

    public function test_residents_only_see_their_own_reports_with_filters(): void
    {
        $resident = $this->resident();
        $mine = WasteReport::factory()->for($resident)->create(['title' => 'Overflowing bin', 'waste_category_id' => $this->plastic->id]);
        $dumping = WasteReport::factory()->for($resident)->illegalDumping()->status(WasteReportStatus::Verified)->create(['title' => 'Dumped rubble']);
        $theirs = WasteReport::factory()->create(['title' => 'Someone else']);
        $this->withTokenFor($resident);

        $this->getJson('/api/v1/waste-reports')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.pagination.total', 2);
        $this->getJson('/api/v1/waste-reports?report_type=illegal_dumping')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $dumping->id);
        $this->getJson('/api/v1/waste-reports?status=verified')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/waste-reports?waste_category_id={$this->plastic->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        $this->getJson("/api/v1/waste-reports?search={$mine->reference_number}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/waste-reports?search=Someone')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/waste-reports?from='.now()->addDay()->toDateString())->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/waste-reports?status=pending')->assertUnprocessable();
        $this->getJson('/api/v1/waste-reports/summary')->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.verified', 1)->assertJsonPath('data.illegal_dumping', 1);

        $this->getJson("/api/v1/waste-reports/{$mine->id}")->assertOk();
        // Another user's report looks missing (no IDOR) - for viewing, editing, deleting and photos.
        $this->getJson("/api/v1/waste-reports/{$theirs->id}")->assertNotFound();
        $this->putJson("/api/v1/waste-reports/{$theirs->id}", ['title' => 'Hijacked title'])->assertNotFound();
        $this->deleteJson("/api/v1/waste-reports/{$theirs->id}")->assertNotFound();
        $this->post("/api/v1/waste-reports/{$theirs->id}/images", ['images' => [UploadedFile::fake()->image('x.jpg', 200, 200)]], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertNotSoftDeleted($theirs);
    }

    public function test_the_reporter_view_hides_internal_notes_and_staff_names(): void
    {
        $resident = $this->resident();
        $admin = $this->userWithRole(RoleSlug::Admin);
        $report = WasteReport::factory()->for($resident)->create();
        $report->statusHistory()->create(['changed_by' => $resident->id, 'event' => 'status', 'new_status' => 'submitted']);
        $report->statusHistory()->create(['changed_by' => $admin->id, 'event' => 'status', 'old_status' => 'submitted', 'new_status' => 'under_review', 'change_reason' => 'Checking it', 'internal_note' => 'Secret']);
        $report->statusHistory()->create(['changed_by' => $admin->id, 'event' => 'note', 'old_status' => 'under_review', 'new_status' => 'under_review', 'internal_note' => 'Also secret']);

        $response = $this->withTokenFor($resident)->getJson("/api/v1/waste-reports/{$report->id}")->assertOk()
            ->assertJsonCount(2, 'data.status_history')
            ->assertJsonPath('data.status_history.1.reason', 'Checking it')
            ->assertJsonPath('data.status_history.1.changed_by_label', 'EcoCycle team')
            ->assertJsonMissingPath('data.reporter')
            ->assertJsonMissingPath('data.priority_history');

        $this->assertStringNotContainsString('Secret', $response->getContent());
        $this->assertStringNotContainsString($admin->name, $response->getContent());
    }

    public function test_the_reporter_can_edit_add_and_remove_photos_and_withdraw_only_while_submitted(): void
    {
        $resident = $this->resident();
        $report = WasteReport::factory()->for($resident)->create(['waste_category_id' => $this->plastic->id]);
        $this->withTokenFor($resident);

        $this->putJson("/api/v1/waste-reports/{$report->id}", ['title' => 'Updated title here', 'priority' => 'high'])
            ->assertOk()->assertJsonPath('data.title', 'Updated title here')->assertJsonPath('data.priority', 'high');
        $this->assertDatabaseHas('waste_report_priority_histories', ['waste_report_id' => $report->id, 'new_priority' => 'high', 'changed_by' => $resident->id]);

        $this->post("/api/v1/waste-reports/{$report->id}/images", ['images' => [UploadedFile::fake()->image('x.jpg', 300, 300)]], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.image_count', 1);
        $image = $report->images()->first();
        $this->deleteJson("/api/v1/waste-reports/{$report->id}/images/{$image->id}")->assertOk();
        Storage::disk('local')->assertMissing($image->file_path);

        // Once staff pick it up, it is locked.
        $report->forceFill(['status' => WasteReportStatus::UnderReview])->save();
        $this->putJson("/api/v1/waste-reports/{$report->id}", ['title' => 'Too late to change'])->assertStatus(409);
        $this->deleteJson("/api/v1/waste-reports/{$report->id}")->assertStatus(409);
        $this->post("/api/v1/waste-reports/{$report->id}/images", ['images' => [UploadedFile::fake()->image('y.jpg', 300, 300)]], ['Accept' => 'application/json'])->assertStatus(409);

        $fresh = WasteReport::factory()->for($resident)->create();
        $this->deleteJson("/api/v1/waste-reports/{$fresh->id}")->assertOk();
        $this->assertSoftDeleted($fresh);
    }

    public function test_an_image_of_another_report_cannot_be_removed_through_mine(): void
    {
        $resident = $this->resident();
        $mine = WasteReport::factory()->for($resident)->create();
        $other = WasteReport::factory()->create();
        $image = $other->images()->create(['file_path' => 'waste-reports/x/a.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 1, 'uploaded_at' => now()]);

        $this->withTokenFor($resident)->deleteJson("/api/v1/waste-reports/{$mine->id}/images/{$image->id}")->assertNotFound();
        $this->assertModelExists($image);
    }

    public function test_illegal_dumping_reports_keep_at_least_one_photo(): void
    {
        $resident = $this->resident();
        $this->withTokenFor($resident)->postReport($this->payload(['report_type' => 'illegal_dumping', 'images' => [UploadedFile::fake()->image('d.jpg', 300, 300)]]))->assertCreated();
        $report = WasteReport::firstOrFail();

        $this->deleteJson("/api/v1/waste-reports/{$report->id}/images/{$report->images->first()->id}")->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_a_resident_cannot_override_a_priority_set_by_staff(): void
    {
        $resident = $this->resident();
        $report = WasteReport::factory()->for($resident)->create(['waste_category_id' => $this->plastic->id]);
        $report->priorityHistory()->create(['changed_by' => $this->userWithRole(RoleSlug::Admin)->id, 'old_priority' => 'medium', 'new_priority' => 'low', 'reason' => 'Small']);
        $report->forceFill(['priority' => 'low'])->save();

        $this->withTokenFor($resident)->putJson("/api/v1/waste-reports/{$report->id}", ['priority' => 'high'])->assertUnprocessable()->assertJsonValidationErrors('priority');
    }

    public function test_submitting_notifies_the_reporter_in_app_and_by_queued_email(): void
    {
        $resident = $this->resident();
        $this->withTokenFor($resident)->postReport($this->payload())->assertCreated();
        $report = WasteReport::firstOrFail();

        Notification::assertSentTo($resident, WasteReportUpdatedNotification::class, fn ($n) => $n->status === WasteReportStatus::Submitted && $n->reportId === $report->id);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $resident->id, 'type' => 'report']);
        $this->assertInstanceOf(ShouldQueue::class, new WasteReportUpdatedNotification(1, 'WR', 'T', WasteReportStatus::Submitted));

        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread_count', 1)->assertJsonPath('data.0.data.waste_report_id', $report->id);
        $id = $this->getJson('/api/v1/notifications')->json('data.0.id');
        $this->patchJson("/api/v1/notifications/{$id}/read")->assertOk();
        $this->getJson('/api/v1/notifications')->assertJsonPath('meta.unread_count', 0);
    }

    public function test_signed_image_links_work_and_unsigned_ones_are_refused(): void
    {
        // The real private disk, so the signed /storage route is exercised end to end.
        Storage::forgetDisk('local');
        $resident = $this->resident();
        $url = $this->withTokenFor($resident)->postReport($this->payload(['images' => [UploadedFile::fake()->image('p.jpg', 300, 300)]]))
            ->assertCreated()->json('data.images.0.url');

        $path = parse_url($url, PHP_URL_PATH);
        $this->forgetAuthenticatedUser();
        $this->get($path.'?'.parse_url($url, PHP_URL_QUERY))->assertOk();
        $this->get($path)->assertForbidden();
        $this->get($path.'?expires=1&signature=forged')->assertForbidden();

        Storage::disk('local')->deleteDirectory('waste-reports/'.WasteReport::firstOrFail()->id);
    }

    public function test_report_creation_is_rate_limited(): void
    {
        $this->withTokenFor($this->resident());

        for ($i = 0; $i < 10; $i++) {
            $this->postReport($this->payload())->assertCreated();
        }
        $this->postReport($this->payload())->assertStatus(429);
    }
}
