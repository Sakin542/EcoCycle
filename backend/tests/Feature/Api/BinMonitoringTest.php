<?php

namespace Tests\Feature\Api;

use App\Enums\BinFreshness;
use App\Enums\BinReadingSource;
use App\Enums\FillEstimateState;
use App\Enums\RoleSlug;
use App\Enums\SmartBinStatus;
use App\Events\RecordChanged;
use App\Events\SmartBinChanged;
use App\Models\Collector;
use App\Models\SmartBin;
use App\Models\SmartBinEstimateCheck;
use App\Models\SmartBinFillEstimate;
use App\Models\SmartBinInspection;
use App\Models\SmartBinInspectionSchedule;
use App\Models\SmartBinMaintenanceRecord;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinReading;
use App\Models\User;
use App\Services\SmartBins\BinMonitoringService;
use App\Services\SmartBins\Estimation\FillEstimateService;
use App\Services\SmartBins\SmartBinReadingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** STEP 15: resident reports, collector updates, fill estimates, freshness, inspections, dashboard. */
class BinMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 23.7465;

    private const LNG = 90.3760;

    private User $admin;

    private User $agent;

    private Collector $collector;

    private User $resident;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->collector = Collector::factory()->create(['service_area' => 'Dhanmondi']);
        $this->agent = $this->collector->user;
        $this->resident = $this->userWithRole(RoleSlug::Resident);
        $this->forgetAuthenticatedUser();
    }

    private function as(User $user): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($user);
    }

    private function bin(array $attrs = []): SmartBin
    {
        $bin = SmartBin::factory()->create($attrs + [
            'latitude' => self::LAT, 'longitude' => self::LNG, 'area' => 'Dhanmondi', 'bin_type' => 'street',
            'current_fill_percentage' => 0, 'last_reading_at' => null, 'status' => SmartBinStatus::Active,
        ]);
        $this->forgetAuthenticatedUser();

        return $bin;
    }

    /** A real reading at a time in the past, through the STEP 14 service. */
    private function read(SmartBin $bin, int $level, Carbon $at, BinReadingSource $source = BinReadingSource::Manual): void
    {
        app(SmartBinReadingService::class)->record($bin, null, $level, $at, null, $source);
    }

    private function photo(string $name = 'bin.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 400, 300);
    }

    private function report(SmartBin $bin, User $who, array $fields): TestResponse
    {
        return $this->as($who)->post("/api/v1/bins/{$bin->id}/reports", $fields, ['Accept' => 'application/json']);
    }

    /** Four fill periods of 0 → 60 % in 12 h (5 %/h), then 0 → 30 % in 6 h; the last reading 2 h ago. */
    private function steady(SmartBin $bin, int $lastLevel = 30): void
    {
        $start = now()->subHours(60);
        for ($p = 0; $p < 4; $p++) {
            $t = $start->copy()->addHours(13 * $p);
            $this->read($bin, 0, $t, BinReadingSource::Emptied);
            $this->read($bin, 30, $t->copy()->addHours(6));
            $this->read($bin, 60, $t->copy()->addHours(12));
        }
        $this->read($bin, 0, $start->copy()->addHours(52), BinReadingSource::Emptied);
        $this->read($bin, $lastLevel, $start->copy()->addHours(58));
    }

    private function estimate(SmartBin $bin): array
    {
        $bin->refresh();

        return app(FillEstimateService::class)->present($bin, SmartBinFillEstimate::query()->where('smart_bin_id', $bin->id)->first());
    }

    // ------------------------------------------------------------------ access

    public function test_every_role_reaches_only_its_part(): void
    {
        $bin = $this->bin();
        $this->getJson('/api/v1/bins')->assertUnauthorized();

        // Residents: public bins and their own reports only.
        $this->as($this->resident)->getJson('/api/v1/bins')->assertOk();
        $this->as($this->resident)->getJson('/api/v1/bin-reports')->assertOk();
        $this->as($this->resident)->getJson('/api/v1/admin/bin-monitoring')->assertForbidden();
        $this->as($this->resident)->getJson('/api/v1/collector/bin-reports')->assertForbidden();
        $this->as($this->resident)->getJson('/api/v1/collector/smart-bins/quick')->assertForbidden();
        $this->as($this->resident)->postJson("/api/v1/collector/smart-bins/{$bin->id}/readings", ['fill_percentage' => 90])->assertForbidden();

        // Collectors: quick update, report checks, inspections. Not the dashboard, not resident pages.
        $this->as($this->agent)->getJson('/api/v1/collector/smart-bins/quick')->assertOk();
        $this->as($this->agent)->getJson('/api/v1/collector/bin-reports')->assertOk();
        $this->as($this->agent)->getJson('/api/v1/collector/bin-inspections')->assertOk();
        $this->as($this->agent)->getJson('/api/v1/admin/bin-monitoring')->assertForbidden();
        $this->as($this->agent)->postJson('/api/v1/admin/bin-inspection-schedules', ['smart_bin_ids' => [$bin->id], 'every_days' => 7, 'next_due_on' => '2027-01-05'])->assertForbidden();
        $this->as($this->agent)->getJson('/api/v1/bins')->assertForbidden();

        // Staff: the dashboard and review; residents' pages are not theirs.
        foreach (['/api/v1/admin/bin-monitoring', '/api/v1/admin/bin-reports', '/api/v1/admin/bin-estimates', '/api/v1/admin/bin-estimates/accuracy', '/api/v1/admin/bin-inspection-schedules', '/api/v1/admin/bin-inspections'] as $url) {
            $this->as($this->admin)->getJson($url)->assertOk();
        }
        $this->as($this->admin)->getJson('/api/v1/bins')->assertForbidden();
    }

    public function test_residents_see_only_public_fields_of_public_bins(): void
    {
        $street = $this->bin(['name' => 'Market bin', 'serial_number' => 'SN-1', 'notes' => 'Staff only']);
        $this->read($street, 70, now()->subHour());
        $household = $this->bin(['bin_type' => 'household']);
        $inactive = $this->bin(['status' => SmartBinStatus::Inactive]);
        $maintenance = $this->bin(['status' => SmartBinStatus::Maintenance]);
        $far = $this->bin(['latitude' => 24.9, 'longitude' => 91.8, 'area' => 'Zindabazar']);

        $list = $this->as($this->resident)->getJson('/api/v1/bins?latitude='.self::LAT.'&longitude='.self::LNG)->assertOk()->json('data');
        $this->assertSame([$street->id], array_column($list, 'id'));
        $item = $list[0];
        $this->assertSame('Market bin', $item['name']);
        $this->assertSame('normal', $item['condition']);
        $this->assertSame(0, $item['distance_m']);
        foreach (['fill_percentage', 'last_reading_at', 'serial_number', 'notes', 'capacity_litres', 'created_by', 'photo_url', 'recent_readings'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $item, $hidden);
        }

        $this->as($this->resident)->getJson("/api/v1/bins/{$street->id}")->assertOk()->assertJsonMissingPath('data.fill_percentage')->assertJsonPath('data.report_types.0.value', 'full');
        foreach ([$household, $inactive, $maintenance] as $hidden) {
            $this->as($this->resident)->getJson("/api/v1/bins/{$hidden->id}")->assertNotFound();
            $this->report($hidden, $this->resident, ['type' => 'damaged'])->assertNotFound();
        }
        $this->assertCount(1, $this->as($this->resident)->getJson('/api/v1/bins?area=Dhanmondi')->json('data'));
        $this->assertNotContains($far->id, array_column($list, 'id'));
    }

    // ------------------------------------------------------------ resident reports

    public function test_full_reports_need_a_real_photo_stored_privately_without_location_data(): void
    {
        $bin = $this->bin();
        $this->report($bin, $this->resident, ['type' => 'full'])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->report($bin, $this->resident, ['type' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $fake = UploadedFile::fake()->createWithContent('bin.jpg', 'this is not an image');
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $fake])->assertUnprocessable()->assertJsonValidationErrors('photo');

        // A JPEG carrying a GPS block in its EXIF segment.
        $img = imagecreatetruecolor(64, 48);
        ob_start();
        imagejpeg($img);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0GPS-SECRET-23.7465,90.3760";
        $withGps = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $upload = UploadedFile::fake()->createWithContent('phone.jpg', $withGps);

        $data = $this->report($bin, $this->resident, ['type' => 'full', 'note' => 'Bags on the road', 'photo' => $upload])->assertCreated()->json('data');
        $this->assertStringContainsString('expiration=', $data['photo_url']); // a short-lived link, never a public URL
        $entry = DB::table('smart_bin_problem_reporters')->first();
        $this->assertStringStartsWith("smart-bins/{$bin->id}/resident-reports/", $entry->photo_path);
        Storage::disk('local')->assertExists($entry->photo_path);
        $this->assertStringNotContainsString('GPS-SECRET', Storage::disk('local')->get($entry->photo_path));
        $this->assertStringNotContainsString('Exif', Storage::disk('local')->get($entry->photo_path));
        $this->assertFalse(Storage::disk('public')->exists($entry->photo_path));
    }

    public function test_a_resident_report_never_changes_the_level_status_or_overflow(): void
    {
        $bin = $this->bin();
        $this->read($bin, 30, now()->subHours(2));
        $readings = SmartBinReading::count();

        $this->report($bin, $this->resident, ['type' => 'overflowing', 'photo' => $this->photo()])->assertCreated();

        $bin->refresh();
        $this->assertSame(30, $bin->current_fill_percentage);
        $this->assertSame(SmartBinStatus::Active, $bin->status);
        $this->assertTrue($bin->last_reading_at->equalTo(now()->subHours(2)));
        $this->assertSame($readings, SmartBinReading::count());
        $this->assertSame(0, SmartBinOverflowEvent::count());
        $report = SmartBinProblemReport::firstOrFail();
        $this->assertSame('Reported overflowing, not confirmed', $report->reviewLabel());
        $this->as($this->admin)->getJson('/api/v1/admin/bin-reports')->assertJsonPath('data.0.review_label', 'Reported overflowing, not confirmed');
    }

    public function test_reports_are_grouped_and_a_resident_cannot_report_the_same_problem_twice(): void
    {
        Event::fake([RecordChanged::class]);
        $bin = $this->bin();
        $other = $this->userWithRole(RoleSlug::Resident, ['name' => 'Second Resident']);
        $this->resident->forceFill(['name' => 'First Resident'])->save();

        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        $this->report($bin, $other, ['type' => 'full', 'photo' => $this->photo()])->assertCreated()->assertJsonPath('data.people_reported', 2);
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertStatus(409);
        // A different problem on the same bin is its own group.
        $this->report($bin, $this->resident, ['type' => 'lid_broken'])->assertCreated();

        $this->assertSame(2, SmartBinProblemReport::count());
        $full = SmartBinProblemReport::where('type', 'full')->firstOrFail();
        $this->assertSame(2, $full->reporter_count);
        $this->assertCount(2, Storage::disk('local')->allFiles("smart-bins/{$bin->id}/resident-reports"));

        // Staff see who reported; collectors never see names; residents see only their own.
        $staff = $this->as($this->admin)->getJson("/api/v1/admin/bin-reports/{$full->id}")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['First Resident', 'Second Resident'], array_column($staff['reporters'], 'name'));
        $collector = $this->as($this->agent)->getJson('/api/v1/collector/bin-reports')->assertOk()->json('data');
        $this->assertStringNotContainsString('Resident', json_encode($collector));
        $mine = $this->as($this->resident)->getJson('/api/v1/bin-reports')->assertOk()->json('data');
        $this->assertCount(2, $mine);
        $this->assertStringNotContainsString('Second Resident', json_encode($mine));
        $otherEntry = DB::table('smart_bin_problem_reporters')->where('user_id', $other->id)->value('id');
        $this->as($this->resident)->getJson("/api/v1/bin-reports/{$otherEntry}")->assertNotFound();

        // Live: each resident hears about their own report.
        Event::assertDispatched(RecordChanged::class, fn ($e) => $e->topic === 'public-bins' && $e->id === $bin->id);
        Event::assertDispatched(RecordChanged::class, fn ($e) => $e->topic === 'bin-reports' && in_array($other->id, $e->userIds, true));
    }

    public function test_the_daily_limit_and_a_far_reporter_is_only_a_warning(): void
    {
        config(['ecocycle.bin_monitoring.resident_daily_report_limit' => 2]);
        $bins = [$this->bin(), $this->bin(), $this->bin()];

        // About 1.1 km away: accepted, with a warning for staff.
        $this->report($bins[0], $this->resident, ['type' => 'damaged', 'latitude' => self::LAT + 0.01, 'longitude' => self::LNG])->assertCreated()->assertJsonPath('data.location_shared', true);
        $this->report($bins[1], $this->resident, ['type' => 'blocked'])->assertCreated();
        $this->report($bins[2], $this->resident, ['type' => 'damaged'])->assertStatus(429);

        $warning = $this->as($this->admin)->getJson('/api/v1/admin/bin-reports')->json('data');
        $this->assertSame('1 person reported from more than 200 m away.', collect($warning)->firstWhere('bin.id', $bins[0]->id)['far_warning']);

        // The next day (Dhaka) the limit starts again.
        Carbon::setTestNow(Carbon::parse('2027-01-05 00:05', 'Asia/Dhaka'));
        $this->report($bins[2], $this->resident, ['type' => 'damaged'])->assertCreated();
    }

    // ------------------------------------------------------------ review

    public function test_confirming_full_saves_a_real_reading_and_rejecting_closes_the_group(): void
    {
        $bin = $this->bin();
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        $report = SmartBinProblemReport::firstOrFail();

        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm")->assertUnprocessable()->assertJsonValidationErrors('fill_percentage');
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm", ['fill_percentage' => 50])->assertUnprocessable();
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm", ['fill_percentage' => 92, 'note' => 'Seen on route'])
            ->assertOk()->assertJsonPath('data.review_label', 'Confirmed')->assertJsonPath('data.status', 'in_progress');
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm", ['fill_percentage' => 92])->assertStatus(409);

        $reading = SmartBinReading::latest('id')->firstOrFail();
        $this->assertSame(92, $reading->fill_percentage);
        $this->assertSame($this->admin->id, $reading->recorded_by);
        $this->assertSame(BinReadingSource::Manual, $reading->source);
        $this->assertSame(92, $bin->refresh()->current_fill_percentage);
        $this->as($this->resident)->getJson('/api/v1/bin-reports')->assertJsonPath('data.0.result', 'confirmed');

        // Emptying the bin resolves it.
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/emptied")->assertOk();
        $this->assertSame('resolved', $report->refresh()->status->value);
        $this->as($this->resident)->getJson('/api/v1/bin-reports')->assertJsonPath('data.0.result', 'resolved');

        // Rejected: closed with the reason; the same resident may report again later.
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        $second = SmartBinProblemReport::latest('id')->firstOrFail();
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$second->id}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$second->id}/reject", ['note' => 'Only half full', 'fill_percentage' => 45])->assertOk();
        $second->refresh();
        $this->assertSame('rejected', $second->status->value);
        $this->assertNull($second->open_key);
        $this->assertSame(45, $bin->refresh()->current_fill_percentage);
        $this->as($this->resident)->getJson('/api/v1/bin-reports')->assertJsonPath('data.0.result', 'not_confirmed')->assertJsonPath('data.0.result_note', 'Only half full');
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
    }

    public function test_confirming_overflowing_opens_a_reported_overflow_when_the_level_does_not(): void
    {
        $bin = $this->bin();
        $this->report($bin, $this->resident, ['type' => 'overflowing', 'photo' => $this->photo()])->assertCreated();
        $report = SmartBinProblemReport::firstOrFail();
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm", ['fill_percentage' => 80])->assertUnprocessable();
        $this->as($this->admin)->postJson("/api/v1/admin/bin-reports/{$report->id}/confirm", ['fill_percentage' => 97])->assertOk();

        $event = SmartBinOverflowEvent::firstOrFail();
        $this->assertSame('reported', $event->cause->value);
        $this->assertTrue($event->isOpen());
        $this->assertSame('overflowing', $bin->refresh()->load('openOverflow')->condition()->value);
    }

    public function test_a_collector_checks_a_report_only_at_the_bin(): void
    {
        $bin = $this->bin();
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        $report = SmartBinProblemReport::firstOrFail();
        $url = "/api/v1/collector/bin-reports/{$report->id}/confirm";

        $this->as($this->agent)->postJson($url, ['fill_percentage' => 95])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->as($this->agent)->postJson($url, ['fill_percentage' => 95, 'latitude' => self::LAT + 0.01, 'longitude' => self::LNG])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->as($this->agent)->postJson($url, ['fill_percentage' => 95, 'latitude' => self::LAT + 0.0005, 'longitude' => self::LNG])->assertOk()->assertJsonMissingPath('data.reported_by');
        $this->assertSame($this->agent->id, SmartBinReading::latest('id')->value('recorded_by'));
    }

    // ------------------------------------------------------------ collector updates

    public function test_a_retry_with_the_same_key_saves_once(): void
    {
        $bin = $this->bin();
        $url = "/api/v1/collector/smart-bins/{$bin->id}/readings";
        $key = 'upd-6f1c2a9e-4b7d';

        $this->as($this->agent)->postJson($url, ['fill_percentage' => 64, 'client_key' => $key])->assertOk()->assertJsonPath('data.duplicate', false);
        $this->as($this->agent)->postJson($url, ['fill_percentage' => 64, 'client_key' => $key])->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('message', 'Already saved');
        $this->assertSame(1, SmartBinReading::where('client_key', $key)->count());
        $this->assertSame(1, SmartBinReading::count());

        // The same key on another bin is refused rather than silently ignored.
        $other = $this->bin();
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$other->id}/readings", ['fill_percentage' => 10, 'client_key' => $key])->assertStatus(409);
        $this->as($this->agent)->postJson($url, ['fill_percentage' => 10, 'client_key' => 'bad key!'])->assertUnprocessable();
    }

    public function test_quick_update_lists_my_area_oldest_update_first(): void
    {
        $old = $this->bin(['bin_code' => 'BIN-OLD']);
        $this->read($old, 20, now()->subDays(3));
        $fresh = $this->bin(['bin_code' => 'BIN-NEW']);
        $this->read($fresh, 20, now()->subHour());
        $never = $this->bin(['bin_code' => 'BIN-NONE']);
        $elsewhere = $this->bin(['bin_code' => 'BIN-FAR', 'area' => 'Uttara', 'latitude' => 23.87, 'longitude' => 90.40]);
        $this->bin(['bin_code' => 'BIN-MNT', 'status' => SmartBinStatus::Maintenance]);

        $codes = array_column($this->as($this->agent)->getJson('/api/v1/collector/smart-bins/quick')->assertOk()->json('data'), 'bin_code');
        $this->assertSame(['BIN-NONE', 'BIN-OLD', 'BIN-NEW'], $codes);
        $near = $this->as($this->agent)->getJson('/api/v1/collector/smart-bins/quick?latitude=23.87&longitude=90.40')->json('data');
        $this->assertSame(['BIN-FAR'], array_column($near, 'bin_code'));
        $this->assertSame('no_recent_update', collect($this->as($this->agent)->getJson('/api/v1/collector/smart-bins/quick')->json('data'))->firstWhere('bin_code', 'BIN-OLD')['freshness']);
        unset($never, $elsewhere);
    }

    // ------------------------------------------------------------ estimates

    public function test_no_data_and_little_data_give_no_number(): void
    {
        $none = $this->bin();
        app(FillEstimateService::class)->refreshAll();
        $this->assertSame('not_enough_data', $this->estimate($none)['state']);
        $this->assertNull($this->estimate($none)['estimated_level']);

        $little = $this->bin();
        $start = now()->subHours(30);
        foreach ([0, 13] as $h) {
            $this->read($little, 0, $start->copy()->addHours($h), BinReadingSource::Emptied);
            $this->read($little, 60, $start->copy()->addHours($h + 12));
        }
        $e = $this->estimate($little);
        $this->assertSame('not_enough_data', $e['state']);
        $this->assertNull($e['estimated_level']);
        $this->assertStringContainsString('has 2 and 4', $e['reason']);
    }

    public function test_steady_filling_gives_level_times_and_confidence(): void
    {
        $bin = $this->bin();
        $this->steady($bin);
        $e = $this->estimate($bin);

        $this->assertSame('estimated', $e['state']);
        $this->assertSame('Estimated', $e['label']);
        $this->assertEqualsWithDelta(5.0, $e['rate_per_hour'], 0.001);
        $this->assertSame(30, $e['based_on_level']);
        $this->assertSame(40, $e['estimated_level']); // 30 + 5 %/h × 2 h
        $this->assertSame(5, $e['periods_used']);
        $this->assertSame(14, $e['readings_used']);
        $lastAt = now()->subHours(2);
        $this->assertTrue(Carbon::parse($e['almost_full_at'])->equalTo($lastAt->copy()->addHours(10)));
        $this->assertTrue(Carbon::parse($e['full_at'])->equalTo($lastAt->copy()->addHours(14)));
        $this->assertSame('medium', $e['confidence']); // 5 periods (< 6 for high), spread 0, last reading 2 h ago

        // The level moves with time from the stored rate, and is capped at 100.
        Carbon::setTestNow(now()->addHours(6));
        $this->assertSame(70, $this->estimate($bin)['estimated_level']);
        Carbon::setTestNow(now()->addHours(20));
        $this->assertSame(100, $this->estimate($bin)['estimated_level']);
    }

    public function test_a_clear_drop_starts_a_new_period_and_the_estimate_never_goes_below_the_last_level(): void
    {
        $bin = $this->bin();
        $t0 = now()->subHours(37);
        // 0 → 50, drop to 10 (no "emptied"), → 60, drop to 5, → 55, drop to 20; a 5-point dip never splits.
        foreach ([[0, 0], [5, 25], [6, 22], [10, 50], [12, 10], [22, 60], [24, 5], [34, 55], [35, 20]] as [$h, $level]) {
            $this->read($bin, $level, $t0->copy()->addHours($h));
        }
        $e = $this->estimate($bin);
        $this->assertSame('estimated', $e['state']);
        $this->assertSame(3, $e['periods_used']);
        $this->assertEqualsWithDelta(5.0, $e['rate_per_hour'], 0.001);
        $this->assertSame(30, $e['estimated_level']); // 20 + 5 × 2

        // Flat periods: rate 0, the estimate stays at the last real level.
        $flat = $this->bin();
        $t = now()->subHours(19);
        foreach ([[0, 60], [5, 60], [6, 40], [11, 40], [12, 20], [17, 20]] as [$h, $level]) {
            $this->read($flat, $level, $t->copy()->addHours($h));
        }
        $e = $this->estimate($flat);
        $this->assertSame('estimated', $e['state']);
        $this->assertSame(20, $e['estimated_level']);
        $this->assertNull($e['full_at']);
    }

    /** The worked example in bin-monitoring.md, number for number. */
    public function test_the_documented_example(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-07 12:30', 'Asia/Dhaka')); // Thursday
        $bin = $this->bin();
        $mon = Carbon::parse('2027-01-04 00:00', 'Asia/Dhaka');
        foreach ([[0, '06:00', 0, true], [0, '14:00', 30], [0, '22:00', 60], [1, '06:00', 0, true], [1, '12:00', 25], [1, '20:00', 50],
            [2, '06:00', 10], [2, '18:00', 58], [3, '06:00', 0, true], [3, '06:30', 4]] as $r) {
            [$day, $time, $level] = $r;
            $this->read($bin, $level, $mon->copy()->addDays($day)->setTimeFromTimeString($time), ($r[3] ?? false) ? BinReadingSource::Emptied : BinReadingSource::Manual);
        }
        $e = $this->estimate($bin);
        $this->assertSame(3, $e['periods_used']);
        $this->assertSame(10, $e['readings_used']);
        $this->assertEqualsWithDelta(3.75, $e['rate_per_hour'], 0.0001);
        $this->assertSame(27, $e['estimated_level']); // 4 + 3.75 × 6 = 26.5
        $this->assertSame('2027-01-08 02:46', Carbon::parse($e['almost_full_at'])->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame('2027-01-08 08:06', Carbon::parse($e['full_at'])->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame('low', $e['confidence']);
    }

    public function test_full_cap_old_readings_and_bins_not_in_use(): void
    {
        $bin = $this->bin();
        $this->steady($bin, 90);
        $this->assertSame(100, $this->estimate($bin)['estimated_level']); // 90 + 5 × 2 = 100
        Carbon::setTestNow(now()->addHours(5));
        $this->assertSame(100, $this->estimate($bin)['estimated_level']); // never above 100

        // Last reading older than 14 days: no estimate.
        Carbon::setTestNow(now()->addDays(15));
        app(FillEstimateService::class)->refreshAll();
        $this->assertSame('not_applicable', $this->estimate($bin)['state']);

        // Readings older than 60 days do not count.
        $old = $this->bin();
        $long = now()->subDays(70);
        foreach ([0, 13, 26] as $h) {
            $this->read($old, 0, $long->copy()->addHours($h), BinReadingSource::Emptied);
            $this->read($old, 60, $long->copy()->addHours($h + 12));
        }
        $this->read($old, 0, now()->subHours(3), BinReadingSource::Emptied);
        $this->read($old, 10, now()->subHour());
        $this->assertSame('not_enough_data', $this->estimate($old)['state']);

        // Maintenance: no estimate, shown at once.
        $m = $this->bin();
        $this->steady($m);
        $m->forceFill(['status' => SmartBinStatus::Maintenance])->save();
        $this->assertSame('not_applicable', $this->estimate($m)['state']);
    }

    public function test_estimates_are_never_saved_as_readings_or_change_the_bin(): void
    {
        $bin = $this->bin();
        $this->steady($bin, 90);
        $readings = SmartBinReading::count();
        $before = $bin->refresh()->only(['current_fill_percentage', 'status', 'last_reading_at']);
        Carbon::setTestNow(now()->addHours(5));

        $this->artisan('ecocycle:estimate-bin-fill')->assertSuccessful();

        $this->assertSame($readings, SmartBinReading::count());
        $this->assertEquals($before, $bin->refresh()->only(['current_fill_percentage', 'status', 'last_reading_at']));
        $this->assertSame(0, SmartBinOverflowEvent::count());
        $this->assertSame('almost_full', $bin->load('openOverflow')->condition()->value); // from the real 90 %, not the estimated 100 %
        $this->assertSame(FillEstimateState::Estimated, SmartBinFillEstimate::where('smart_bin_id', $bin->id)->value('state'));

        // The next real reading is compared with what the estimate said for that moment.
        $this->read($bin, 96, now());
        $check = SmartBinEstimateCheck::where('reading_id', SmartBinReading::latest('id')->value('id'))->firstOrFail();
        $this->assertSame(100, $check->estimated_level);
        $this->assertSame(96, $check->actual_level);
        $this->assertSame(-4, $check->error);
        $this->as($this->admin)->getJson('/api/v1/admin/bin-estimates/accuracy')->assertOk()
            ->assertJsonPath('meta.summary.checks', SmartBinEstimateCheck::count());
    }

    // ------------------------------------------------------------ no recent update

    public function test_the_no_recent_update_flag_and_its_limits(): void
    {
        $limit = 48;
        $ok = $this->bin();
        $this->read($ok, 30, now()->subHours($limit - 1));
        $stale = $this->bin();
        $this->read($stale, 30, now()->subHours($limit + 1));
        $own = $this->bin(['update_limit_hours' => 12]);
        $this->read($own, 30, now()->subHours(13));
        $newBin = $this->bin();
        $neverBin = $this->bin();
        $neverBin->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
        $installedLater = $this->bin(['installed_at' => now()->toDateString()]);
        $installedLater->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();
        $mnt = $this->bin(['status' => SmartBinStatus::Maintenance]);
        $mnt->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

        $states = fn () => collect([$ok, $stale, $own, $newBin, $neverBin, $installedLater, $mnt])->map(fn ($b) => $b->refresh()->freshness()?->value)->all();
        $this->assertSame(['up_to_date', 'no_recent_update', 'no_recent_update', 'up_to_date', 'never_updated', 'up_to_date', null], $states());

        // The SQL scope agrees with the PHP rule.
        $this->assertEqualsCanonicalizing([$stale->id, $own->id], SmartBin::query()->freshness(BinFreshness::NoRecentUpdate)->pluck('id')->all());
        $this->assertSame([$neverBin->id], SmartBin::query()->freshness(BinFreshness::NeverUpdated)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ok->id, $newBin->id, $installedLater->id], SmartBin::query()->freshness(BinFreshness::UpToDate)->pluck('id')->all());

        // A resident report and an estimate do not clear it; a real reading does.
        $this->report($stale, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        app(FillEstimateService::class)->refreshAll();
        $this->assertSame('no_recent_update', $stale->refresh()->freshness()->value);
        $this->read($stale, 50, now());
        $this->assertSame('up_to_date', $stale->refresh()->freshness()->value);
    }

    // ------------------------------------------------------------ inspections

    public function test_the_daily_inspection_command_is_safe_to_run_twice_and_marks_overdue(): void
    {
        $bin = $this->bin();
        $this->as($this->admin)->postJson('/api/v1/admin/bin-inspection-schedules', ['area' => 'Dhanmondi', 'every_days' => 7, 'next_due_on' => '2027-01-04', 'collector_id' => $this->collector->id])
            ->assertOk()->assertJsonPath('data.bins', 1);
        $this->as($this->admin)->postJson('/api/v1/admin/bin-inspection-schedules', ['every_days' => 7, 'next_due_on' => '2027-01-04'])->assertUnprocessable();

        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        $this->assertSame(1, SmartBinInspection::count());
        $inspection = SmartBinInspection::firstOrFail();
        $this->assertSame('2027-01-04', $inspection->due_on->toDateString());
        $this->assertFalse($inspection->isOverdue());

        // The next days: no new one while it is still due; it is marked overdue.
        Carbon::setTestNow(Carbon::parse('2027-01-06 09:00', 'Asia/Dhaka'));
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        $this->assertSame(1, SmartBinInspection::count());
        $this->assertNotNull($inspection->refresh()->overdue_at);
        $this->assertTrue($inspection->isOverdue());
        $this->as($this->agent)->getJson('/api/v1/collector/bin-inspections')->assertOk()->assertJsonPath('data.0.overdue', true)->assertJsonPath('data.0.status_label', 'Overdue');

        // Completing saves a normal reading and sets the next date from today.
        $checklist = ['body' => 'ok', 'lid' => 'ok', 'lock' => 'ok', 'cleanliness' => 'ok', 'access' => 'ok', 'label' => 'ok'];
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$inspection->id}/complete", ['fill_percentage' => 35, 'checklist' => $checklist, 'result' => 'good'], ['Accept' => 'application/json'])->assertOk();
        $inspection->refresh();
        $this->assertSame('completed', $inspection->status->value);
        $this->assertNull($inspection->open_schedule_id);
        $this->assertSame(35, SmartBinReading::findOrFail($inspection->reading_id)->fill_percentage);
        $this->assertSame(35, $bin->refresh()->current_fill_percentage);
        $this->assertSame('2027-01-13', SmartBinInspectionSchedule::firstOrFail()->next_due_on->toDateString());
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        $this->assertSame(1, SmartBinInspection::count());
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$inspection->id}/complete", ['fill_percentage' => 35, 'checklist' => $checklist, 'result' => 'good'], ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_repair_opens_a_problem_cleaning_is_suggested_and_collectors_see_only_theirs(): void
    {
        $mine = $this->bin();
        $theirs = $this->bin();
        $open = $this->bin();
        $otherCollector = Collector::factory()->create();
        $this->as($this->admin)->postJson('/api/v1/admin/bin-inspection-schedules', ['smart_bin_ids' => [$mine->id], 'every_days' => 14, 'next_due_on' => '2027-01-04', 'collector_id' => $this->collector->id])->assertOk();
        $this->as($this->admin)->postJson('/api/v1/admin/bin-inspection-schedules', ['smart_bin_ids' => [$theirs->id], 'every_days' => 14, 'next_due_on' => '2027-01-04', 'collector_id' => $otherCollector->id])->assertOk();
        $this->as($this->admin)->postJson('/api/v1/admin/bin-inspection-schedules', ['smart_bin_ids' => [$open->id], 'every_days' => 14, 'next_due_on' => '2027-01-04'])->assertOk();
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();

        $visible = array_column(array_column($this->as($this->agent)->getJson('/api/v1/collector/bin-inspections')->json('data'), 'bin'), 'id');
        $this->assertEqualsCanonicalizing([$mine->id, $open->id], $visible);
        $theirsInspection = SmartBinInspection::where('smart_bin_id', $theirs->id)->firstOrFail();
        $checklist = ['body' => 'ok', 'lid' => 'problem', 'lock' => 'problem', 'cleanliness' => 'ok', 'access' => 'ok', 'label' => 'ok'];
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$theirsInspection->id}/complete", ['fill_percentage' => 10, 'checklist' => $checklist, 'result' => 'good'], ['Accept' => 'application/json'])->assertNotFound();

        $repair = SmartBinInspection::where('smart_bin_id', $mine->id)->firstOrFail();
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$repair->id}/complete", ['fill_percentage' => 20, 'checklist' => $checklist, 'result' => 'needs_repair'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$repair->id}/complete", ['fill_percentage' => 20, 'checklist' => $checklist, 'result' => 'needs_repair', 'notes' => 'Hinge snapped', 'photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $problem = SmartBinProblemReport::findOrFail($repair->refresh()->problem_report_id);
        $this->assertSame('damaged', $problem->type->value);
        $this->assertStringContainsString('lid, lock need repair', $problem->description);
        $this->assertNotNull($repair->photo_path);

        $clean = SmartBinInspection::where('smart_bin_id', $open->id)->firstOrFail();
        $checklist['lid'] = $checklist['lock'] = 'ok';
        $checklist['cleanliness'] = 'problem';
        $this->as($this->agent)->post("/api/v1/collector/bin-inspections/{$clean->id}/complete", ['fill_percentage' => 50, 'checklist' => $checklist, 'result' => 'needs_cleaning', 'notes' => 'Sticky inside'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.cleaning_suggested', true);
        $this->as($this->admin)->postJson("/api/v1/admin/bin-inspections/{$clean->id}/cleaning", ['scheduled_for' => '2027-01-05'])->assertOk();
        $job = SmartBinMaintenanceRecord::findOrFail($clean->refresh()->maintenance_record_id);
        $this->assertSame('cleaning', $job->type->value);
        $this->as($this->admin)->postJson("/api/v1/admin/bin-inspections/{$clean->id}/cleaning")->assertStatus(409);

        // Staff skip the other collector's one: the next date counts from today.
        $this->as($this->admin)->postJson("/api/v1/admin/bin-inspections/{$theirsInspection->id}/skip", ['reason' => 'Road closed'])->assertOk();
        $this->assertSame('2027-01-18', SmartBinInspectionSchedule::where('smart_bin_id', $theirs->id)->value('next_due_on')->toDateString());
    }

    // ------------------------------------------------------------ live

    public function test_live_messages_carry_the_estimate_and_waiting_reports(): void
    {
        $bin = $this->bin();
        $this->steady($bin);
        $this->report($bin, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        Event::fake([SmartBinChanged::class]);

        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/readings", ['fill_percentage' => 45])->assertOk()
            ->assertJsonPath('data.bin.waiting_reports_count', 1)->assertJsonPath('data.bin.estimate.label', 'Estimated');

        Event::assertDispatched(SmartBinChanged::class, fn ($e) => $e->binId === $bin->id
            && $e->bin['waiting_reports_count'] === 1 && $e->bin['estimate']['state'] === 'estimated' && $e->bin['freshness'] === 'up_to_date');
    }

    public function test_overdue_marks_and_changed_estimates_are_pushed_live_but_unchanged_ones_are_not(): void
    {
        $bin = $this->bin();
        $this->steady($bin);
        $calm = $this->bin();
        // No reading yet: "not enough data" before and after, so never pushed by the hourly refresh.
        SmartBinInspectionSchedule::query()->insert(['smart_bin_id' => $calm->id, 'every_days' => 7, 'next_due_on' => '2027-01-04', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        app(FillEstimateService::class)->refreshAll();

        Event::fake([SmartBinChanged::class]);
        Carbon::setTestNow(Carbon::parse('2027-01-05 00:30', 'Asia/Dhaka'));
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();
        Event::assertDispatched(SmartBinChanged::class, fn ($e) => $e->binId === $calm->id && in_array('inspection', $e->parts, true));

        // An hour later nothing people see has changed: no message (the level counts up on the page).
        Event::fake([SmartBinChanged::class]);
        app(FillEstimateService::class)->refreshAll(now: Carbon::parse('2027-01-04 10:00', 'Asia/Dhaka'));
        Event::assertNotDispatched(SmartBinChanged::class);

        // Fifteen days on, the estimate stops (state changes): pushed once, for that bin only.
        app(FillEstimateService::class)->refreshAll(now: now()->addDays(15));
        Event::assertDispatched(SmartBinChanged::class, fn ($e) => $e->binId === $bin->id && in_array('estimate', $e->parts, true));
        Event::assertNotDispatched(SmartBinChanged::class, fn ($e) => $e->binId === $calm->id);
    }

    // ------------------------------------------------------------ dashboard

    public function test_dashboard_counts_attention_order_and_a_fixed_number_of_queries(): void
    {
        $overflow = $this->bin(['bin_code' => 'B-OVER']);
        $this->read($overflow, 100, now()->subHour());
        $full = $this->bin(['bin_code' => 'B-FULL']);
        $this->read($full, 96, now()->subHour());
        $reported = $this->bin(['bin_code' => 'B-REP']);
        $this->read($reported, 40, now()->subHour());
        $this->report($reported, $this->resident, ['type' => 'full', 'photo' => $this->photo()])->assertCreated();
        $damaged = $this->bin(['bin_code' => 'B-DMG']);
        $this->read($damaged, 10, now()->subHour());
        $this->report($damaged, $this->resident, ['type' => 'damaged'])->assertCreated();
        $stale = $this->bin(['bin_code' => 'B-STALE']);
        $this->read($stale, 10, now()->subDays(3));
        $soon = $this->bin(['bin_code' => 'B-SOON']);
        $this->steady($soon, 60); // 60 % two hours ago at 5 %/h: full in 6 h
        $almost = $this->bin(['bin_code' => 'B-ALMOST']);
        $this->read($almost, 85, now()->subHour());
        $calm = $this->bin(['bin_code' => 'B-CALM']);
        $this->read($calm, 10, now()->subHour());
        $never = $this->bin(['bin_code' => 'B-NEVER']);
        $never->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
        $this->bin(['bin_code' => 'B-MNT', 'status' => SmartBinStatus::Maintenance]);
        SmartBinInspectionSchedule::query()->insert([
            ['smart_bin_id' => $calm->id, 'every_days' => 7, 'next_due_on' => '2027-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['smart_bin_id' => $almost->id, 'every_days' => 7, 'next_due_on' => '2027-01-04', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->artisan('ecocycle:create-bin-inspections')->assertSuccessful();

        $data = $this->as($this->admin)->getJson('/api/v1/admin/bin-monitoring')->assertOk()->json('data');
        $this->assertSame([
            'total' => 10, 'overflowing' => 1, 'full' => 1, 'almost_full' => 1, 'no_recent_update' => 1, 'never_updated' => 1,
            'waiting_reports' => 2, 'inspections_due' => 1, 'inspections_overdue' => 1, 'expected_full_24h' => 1, 'open_alerts' => 4, // STEP 16: B-NEVER's alert waits for the 15-minute command
        ], $data['summary']);
        $this->assertSame(['B-OVER', 'B-FULL', 'B-REP', 'B-DMG', 'B-NEVER', 'B-STALE', 'B-SOON'], array_column($data['attention'], 'bin_code'));
        $this->assertSame(['overflowing', 'confirmed_full', 'reported_full', 'damaged', 'no_recent_update', 'no_recent_update', 'expected_full'], array_column($data['attention'], 'reason'));
        $this->assertSame('Reported full by 1 person, not confirmed', $data['attention'][2]['reasons'][0]['text']);
        $this->assertCount(10, $data['bins']);
        $this->assertSame(60, $data['refresh_seconds']);
        $this->assertSame(1, $this->as($this->admin)->getJson('/api/v1/admin/bin-monitoring/summary?area=Dhanmondi&bin_type=street')->json('data.overflowing'));
        $this->assertSame(0, $this->as($this->admin)->getJson('/api/v1/admin/bin-monitoring/summary?bin_type=household')->json('data.total'));

        // The same number of queries for 10 bins and for 40.
        $count = function () {
            $this->as($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(BinMonitoringService::class)->overview([]);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $small = $count();
        foreach (range(1, 30) as $i) {
            $b = $this->bin(['bin_code' => "B-X{$i}"]);
            $this->read($b, 50, now()->subHour());
            $this->report($b, $this->resident, ['type' => 'damaged']);
        }
        $this->assertSame($small, $count());
        $this->assertLessThanOrEqual(8, $small);
    }
}
