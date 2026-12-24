<?php

namespace Tests\Feature\Api;

use App\Enums\BinCondition;
use App\Enums\RoleSlug;
use App\Enums\SmartBinStatus;
use App\Events\BinOverflowDetected;
use App\Events\BinProblemReported;
use App\Events\SmartBinChanged;
use App\Models\AuditLog;
use App\Models\Collector;
use App\Models\SmartBin;
use App\Models\SmartBinOverflowEvent;
use App\Models\SmartBinProblemReport;
use App\Models\SmartBinReading;
use App\Models\User;
use App\Services\SmartBins\SmartBinReadingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

/** STEP 14: smart bins, people-entered fill levels, overflow, maintenance and problem reports. */
class SmartBinTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:00', 'Asia/Dhaka'));
        $this->admin = $this->userWithRole(RoleSlug::Admin);
        $this->agent = Collector::factory()->create()->user;
        $this->forgetAuthenticatedUser();
    }

    private function as(User $user): static
    {
        $this->forgetAuthenticatedUser();

        return $this->withTokenFor($user);
    }

    private function binFields(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Road 27 market bin', 'bin_type' => 'street', 'latitude' => 23.7465, 'longitude' => 90.3760,
            'division' => 'Dhaka', 'district' => 'Dhaka', 'area' => 'Dhanmondi', 'location_note' => 'Market entrance', 'capacity' => 240,
        ];
    }

    private function bin(array $attrs = []): SmartBin
    {
        $bin = SmartBin::factory()->create($attrs + ['current_fill_percentage' => 0, 'last_reading_at' => null, 'status' => SmartBinStatus::Active]);
        $this->forgetAuthenticatedUser();

        return $bin;
    }

    private function level(SmartBin $bin, int $level, ?User $as = null, array $extra = []): TestResponse
    {
        return $this->as($as ?? $this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/readings", ['fill_percentage' => $level] + $extra);
    }

    // ------------------------------------------------------------------ access

    public function test_each_role_gets_only_what_it_should(): void
    {
        $bin = $this->bin();
        $resident = $this->userWithRole(RoleSlug::Resident);
        $manager = $this->userWithRole(RoleSlug::RecyclingCenterManager);

        foreach ([$resident, $manager] as $user) {
            $this->as($user)->getJson('/api/v1/admin/smart-bins')->assertForbidden();
            $this->as($user)->getJson('/api/v1/collector/smart-bins')->assertForbidden();
            $this->as($user)->postJson("/api/v1/collector/smart-bins/{$bin->id}/readings", ['fill_percentage' => 50])->assertForbidden();
        }
        // Collectors: view, level, emptied, problem. Nothing that manages bins.
        $this->as($this->agent)->getJson('/api/v1/admin/smart-bins')->assertForbidden();
        $this->as($this->agent)->postJson('/api/v1/admin/smart-bins', $this->binFields())->assertForbidden();
        $this->as($this->agent)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/archive")->assertForbidden();
        $this->as($this->agent)->getJson('/api/v1/collector/smart-bins')->assertOk();
        $this->as($this->agent)->getJson("/api/v1/collector/smart-bins/{$bin->id}")->assertOk()->assertJsonMissingPath('data.serial_number');
        $this->level($bin, 40)->assertOk();
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/emptied")->assertOk();
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/problem-reports", ['type' => 'blocked'])->assertCreated();
        // Staff can do everything.
        $this->as($this->admin)->getJson('/api/v1/admin/smart-bins')->assertOk();
        $this->as($this->admin)->getJson('/api/v1/collector/smart-bins')->assertOk();

        // Archived and inactive bins answer 404 to collectors.
        $inactive = $this->bin(['status' => SmartBinStatus::Inactive]);
        $this->as($this->agent)->getJson("/api/v1/collector/smart-bins/{$inactive->id}")->assertNotFound();
        $bin->delete();
        $this->as($this->agent)->getJson("/api/v1/collector/smart-bins/{$bin->id}")->assertNotFound();
        $this->as($this->admin)->getJson("/api/v1/admin/smart-bins/{$bin->id}")->assertOk()->assertJsonPath('data.archived', true);
    }

    // ------------------------------------------------------------ registration

    public function test_registration_validates_and_generates_codes_safely(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['latitude' => 28.6, 'longitude' => 77.2, 'capacity' => 0, 'bin_type' => 'rocket']))
            ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude', 'capacity', 'bin_type']);

        $a = $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields())->assertCreated()->json('data');
        $b = $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['latitude' => 23.80, 'longitude' => 90.40]))->assertCreated()->json('data');
        $this->assertSame(['BIN-0001', 'BIN-0002'], [$a['bin_code'], $b['bin_code']]);
        $this->assertSame('normal', $a['condition']);
        $this->assertNull($a['last_reading_at']); // "No reading yet"
        $this->assertNull($a['fill_percentage']);

        // Codes and serial numbers are unique, including archived bins, ignoring case.
        $this->as($this->admin)->putJson("/api/v1/admin/smart-bins/{$b['id']}", ['serial_number' => 'sn-77'])->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$a['id']}/archive")->assertOk();
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['bin_code' => 'bin-0001', 'latitude' => 23.9]))->assertUnprocessable()->assertJsonValidationErrors('bin_code');
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['serial_number' => 'SN-77', 'latitude' => 23.9]))->assertUnprocessable()->assertJsonValidationErrors('serial_number');
        // An empty code after an archived BIN-0001 and BIN-0002 is BIN-0003.
        $this->assertSame('BIN-0003', $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['latitude' => 23.9]))->json('data.bin_code'));

        // Restore brings it back.
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$a['id']}/restore")->assertOk()->assertJsonPath('data.archived', false);
        $this->assertTrue(AuditLog::where('entity_type', SmartBin::class)->where('entity_id', $a['id'])->where('action', 'soft_deleted')->exists());
    }

    public function test_a_bin_within_20_metres_of_another_is_a_warning_not_a_block(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields())->assertCreated();
        // ~11 m north.
        $res = $this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['latitude' => 23.7466]))->assertCreated();
        $this->assertStringContainsString('BIN-0001 is 11 m away', $res->json('meta.warnings.0'));
        // ~110 m away: no warning.
        $this->assertNull($this->as($this->admin)->postJson('/api/v1/admin/smart-bins', $this->binFields(['latitude' => 23.7475]))->json('meta'));
        $this->as($this->admin)->getJson('/api/v1/admin/smart-bins/nearby-check?latitude=23.74655&longitude=90.3760')->assertOk()->assertJsonCount(2, 'data.warnings');
    }

    // ---------------------------------------------------------------- readings

    public function test_readings_validate_and_keep_history_with_who_and_source(): void
    {
        $bin = $this->bin();
        $this->level($bin, 101)->assertUnprocessable()->assertJsonValidationErrors('fill_percentage');
        $this->level($bin, -1)->assertUnprocessable();
        $this->level($bin, 40, null, ['recorded_at' => now()->addHour()->toIso8601String()])->assertUnprocessable()->assertJsonValidationErrors('recorded_at');

        $this->level($bin, 40, null, ['note' => 'Morning round'])->assertOk()->assertJsonPath('data.applied', true)->assertJsonPath('data.bin.fill_percentage', 40);
        $reading = SmartBinReading::sole();
        $this->assertSame($this->agent->id, $reading->recorded_by);
        $this->assertSame('manual', $reading->source->value);
        $this->assertSame('Morning round', $reading->note);

        // History cannot be edited or deleted: a wrong value is corrected with a new reading.
        $this->expectException(LogicException::class);
        $reading->update(['fill_percentage' => 10]);
    }

    public function test_a_late_reading_goes_into_history_only(): void
    {
        $bin = $this->bin();
        $this->level($bin, 70)->assertOk();
        $this->level($bin, 20, null, ['recorded_at' => now()->subHours(3)->toIso8601String()])->assertOk()->assertJsonPath('data.applied', false);

        $this->assertSame(70, $bin->fresh()->current_fill_percentage);
        $this->assertSame(2, $bin->readings()->count());
        $this->assertTrue($bin->fresh()->last_reading_at->eq(now()));
    }

    public function test_readings_lock_the_bin_and_are_kept_out_of_the_audit_log(): void
    {
        $bin = $this->bin();
        $before = AuditLog::count();
        // Two readings at the same moment are both stored; the bin keeps one consistent level.
        $service = app(SmartBinReadingService::class);
        $service->record($bin, $this->agent, 30);
        $service->record($bin, $this->admin, 60);
        $this->assertSame(2, $bin->readings()->where('recorded_at', now())->count());
        $this->assertSame(60, $bin->fresh()->current_fill_percentage);
        $this->assertSame($before, AuditLog::count());
    }

    public function test_every_condition_limit(): void
    {
        $bin = $this->bin();
        foreach ([[0, 'normal'], [79, 'normal'], [80, 'almost_full'], [94, 'almost_full'], [95, 'full'], [99, 'full'], [100, 'overflowing']] as $i => [$level, $condition]) {
            Carbon::setTestNow(now()->addMinute());
            $this->level($bin, $level)->assertOk()->assertJsonPath('data.bin.condition', $condition);
        }
        // Status "full" means 100 %; condition and status are separate. The overflow that started at
        // 100 % stays open until the level drops below the full limit (95 %).
        $this->assertSame(SmartBinStatus::Full, $bin->fresh()->status);
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 96)->assertOk()->assertJsonPath('data.bin.status', 'active')->assertJsonPath('data.bin.condition', 'overflowing');
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 94)->assertOk()->assertJsonPath('data.bin.condition', 'almost_full');
        $bin2 = $this->bin();
        $this->level($bin2, 96)->assertOk()->assertJsonPath('data.bin.condition', 'full')->assertJsonPath('data.bin.status', 'active');
    }

    // ---------------------------------------------------------------- overflow

    public function test_one_event_per_overflow_fired_once_and_closed_below_full(): void
    {
        Event::fake([BinOverflowDetected::class]);
        $bin = $this->bin();
        $this->level($bin, 100)->assertOk();
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 100)->assertOk();
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 97)->assertOk(); // still full: stays open

        $this->assertSame(1, SmartBinOverflowEvent::count());
        $this->assertTrue(SmartBinOverflowEvent::sole()->isOpen());
        Event::assertDispatchedTimes(BinOverflowDetected::class, 1);

        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 60)->assertOk()->assertJsonPath('data.bin.condition', 'normal');
        $this->assertFalse(SmartBinOverflowEvent::sole()->isOpen());

        // A new overflow is a new event.
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 100)->assertOk();
        $this->assertSame(2, SmartBinOverflowEvent::count());
        Event::assertDispatchedTimes(BinOverflowDetected::class, 2);

        // The database keeps one open event per bin.
        $this->expectException(UniqueConstraintViolationException::class);
        $copy = new SmartBinOverflowEvent;
        $copy->forceFill(['smart_bin_id' => $bin->id, 'open_bin_id' => $bin->id, 'cause' => 'level', 'highest_level' => 100, 'started_at' => now()])->save();
    }

    public function test_a_reported_overflow_closes_only_when_emptied_or_resolved_by_staff(): void
    {
        Event::fake([BinOverflowDetected::class, BinProblemReported::class]);
        $bin = $this->bin();
        $this->level($bin, 50)->assertOk();
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/problem-reports", ['type' => 'overflowing', 'description' => 'Rubbish all over the pavement'])->assertCreated();
        $this->assertSame('reported', SmartBinOverflowEvent::sole()->cause->value);
        $this->assertSame('overflowing', $bin->fresh()->condition()->value);
        Event::assertDispatchedTimes(BinOverflowDetected::class, 1);

        // A lower reading does not close an event a person reported.
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 30)->assertOk()->assertJsonPath('data.bin.condition', 'overflowing');
        $this->assertTrue(SmartBinOverflowEvent::sole()->isOpen());

        // Emptying does.
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/emptied")->assertOk()->assertJsonPath('data.bin.fill_percentage', 0);
        $this->assertFalse(SmartBinOverflowEvent::sole()->isOpen());
        $this->assertNotNull($bin->fresh()->last_emptied_at);
        $this->assertSame('emptied', $bin->readings()->latest('id')->first()->source->value);

        // A staff decision also closes one.
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/problem-reports", ['type' => 'other', 'description' => 'x'])->assertCreated();
        app(SmartBinReadingService::class)->reportOverflow($bin, $this->agent);
        $event = SmartBinOverflowEvent::whereNull('resolved_at')->sole();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/overflow-events/{$event->id}/resolve", ['note' => 'False report'])->assertOk()->assertJsonPath('data.open', false);
    }

    // ---------------------------------------------------- maintenance and status

    public function test_maintenance_moves_the_bin_and_only_one_job_runs_at_a_time(): void
    {
        $bin = $this->bin();
        $this->level($bin, 90)->assertOk();
        $this->assertTrue(SmartBin::needsEmptying()->whereKey($bin->id)->exists());

        $job = $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance", ['type' => 'repair', 'notes' => 'Wheel'])->assertCreated()->json('data.id');
        $other = $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance", ['type' => 'cleaning'])->assertCreated()->json('data.id');
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$job}/start")->assertOk();
        $this->assertSame(SmartBinStatus::Maintenance, $bin->fresh()->status);
        $this->assertFalse(SmartBin::needsEmptying()->whereKey($bin->id)->exists());
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$other}/start")->assertUnprocessable();

        // A 100 % reading during maintenance does not make it "full".
        Carbon::setTestNow(now()->addMinute());
        $this->level($bin, 100)->assertOk()->assertJsonPath('data.bin.status', 'maintenance');
        $this->assertSame(0, SmartBin::needsEmptying()->count());
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/status", ['status' => 'inactive'])->assertStatus(409);

        // Finishing puts it back by level: full at 100 %.
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$job}/complete", ['cost' => 850.5])->assertOk()->assertJsonPath('data.cost', 850.5);
        $this->assertSame(SmartBinStatus::Full, $bin->fresh()->status);
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$other}/start")->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$other}/cancel", ['reason' => 'Not needed'])->assertOk();
        $this->assertSame(SmartBinStatus::Full, $bin->fresh()->status);
    }

    public function test_inactive_bins_take_no_readings_and_are_never_needs_emptying(): void
    {
        $bin = $this->bin();
        $this->level($bin, 98)->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/status", ['status' => 'inactive'])->assertOk();
        $this->assertFalse(SmartBin::needsEmptying()->whereKey($bin->id)->exists());
        $this->expectException(ValidationException::class);
        app(SmartBinReadingService::class)->record($bin->fresh(), null, 50);
    }

    public function test_an_inactive_bin_rejects_a_reading_and_a_100_percent_reading_does_not_make_it_full(): void
    {
        $bin = $this->bin(['status' => SmartBinStatus::Inactive]);
        $this->level($bin, 100)->assertNotFound(); // collectors never see inactive bins
        $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/readings", ['fill_percentage' => 100])->assertUnprocessable()->assertJsonValidationErrors('fill_percentage');
        $this->assertSame(SmartBinStatus::Inactive, $bin->fresh()->status);
        $this->assertSame(0, $bin->readings()->count());

        // Activating takes the level into account.
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/status", ['status' => 'maintenance'])->assertUnprocessable();
    }

    // -------------------------------------------------------------- problems

    public function test_the_same_open_problem_is_not_reported_twice_and_maintenance_resolves_it(): void
    {
        Event::fake([BinProblemReported::class]);
        $bin = $this->bin();
        $first = $this->as($this->agent)->post("/api/v1/collector/smart-bins/{$bin->id}/problem-reports",
            ['type' => 'lid_broken', 'description' => 'Hinge snapped', 'photo' => UploadedFile::fake()->image('lid.jpg', 400, 300)], ['Accept' => 'application/json'])->assertCreated();
        $this->assertNotNull($first->json('data.photo_url'));
        $again = $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/problem-reports", ['type' => 'lid_broken'])->assertOk();
        $this->assertFalse($again->json('data.created'));
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, SmartBinProblemReport::count());
        Event::assertDispatchedTimes(BinProblemReported::class, 1);
        // A different problem on the same bin is a new report.
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/problem-reports", ['type' => 'damaged'])->assertCreated();

        // Staff turn it into a maintenance job; finishing the job resolves the report.
        $id = $first->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/problem-reports/{$id}/maintenance", ['type' => 'repair'])->assertCreated()->assertJsonPath('data.status', 'in_progress');
        $job = SmartBinProblemReport::find($id)->maintenance;
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$job->id}/start")->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/admin/smart-bins/{$bin->id}/maintenance/{$job->id}/complete")->assertOk();
        $this->assertSame('resolved', SmartBinProblemReport::find($id)->status->value);

        // Resolved: the same problem can be reported again.
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$bin->id}/problem-reports", ['type' => 'lid_broken'])->assertCreated();
        $this->as($this->admin)->patchJson('/api/v1/admin/smart-bins/problem-reports/'.SmartBinProblemReport::latest('id')->value('id').'/status', ['status' => 'rejected'])
            ->assertUnprocessable()->assertJsonValidationErrors('resolution_note');
    }

    // ------------------------------------------------------- filters and export

    public function test_filters_summary_and_map(): void
    {
        $full = $this->bin(['district' => 'Dhaka', 'area' => 'Mirpur', 'bin_type' => 'community']);
        $normal = $this->bin(['district' => 'Chattogram', 'area' => 'Panchlaish']);
        $maint = $this->bin(['district' => 'Dhaka', 'area' => 'Banani']);
        $this->level($full, 96);
        $this->level($normal, 20);
        $this->level($maint, 99);
        $maint->forceFill(['status' => SmartBinStatus::Maintenance])->saveQuietly();
        $this->as($this->agent)->postJson("/api/v1/collector/smart-bins/{$normal->id}/problem-reports", ['type' => 'blocked']);

        $ids = fn (string $q) => collect($this->as($this->admin)->getJson("/api/v1/admin/smart-bins?{$q}")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$full->id], $ids('needs_emptying=1'));
        $this->assertEqualsCanonicalizing([$full->id, $maint->id], $ids('condition=full'));
        $this->assertSame([$normal->id], $ids('open_problems=1'));
        $this->assertSame([$normal->id], $ids('area=Panchlaish'));
        $this->assertSame([$full->id], $ids('bin_type=community'));
        $this->assertSame([$maint->id], $ids('status=maintenance'));
        $this->assertSame([$normal->id], $ids('search='.$normal->bin_code));

        $summary = $this->as($this->admin)->getJson('/api/v1/admin/smart-bins/summary')->assertOk()->json('data');
        $this->assertSame(1, $summary['needs_emptying']);
        $this->assertSame(1, $summary['open_problems']);
        $this->assertSame(1, $summary['maintenance']);
        $this->assertCount(3, $this->as($this->admin)->getJson('/api/v1/admin/smart-bins/map')->assertOk()->json('data'));

        // Collector "nearby": nearest first, within the radius.
        $near = $this->as($this->agent)->getJson("/api/v1/collector/smart-bins/nearby?latitude={$full->latitude}&longitude={$full->longitude}&radius_km=1")->assertOk()->json('data');
        $this->assertSame($full->id, $near[0]['id']);
        $this->assertSame(0, $near[0]['distance_m']);
    }

    public function test_history_export_is_filtered_and_safe_against_formula_injection(): void
    {
        $bin = $this->bin(['bin_code' => 'BIN-9001']);
        $this->level($bin, 30, null, ['recorded_at' => Carbon::parse('2027-01-01 10:00', 'Asia/Dhaka')->toIso8601String()]);
        $this->level($bin, 55, null, ['note' => '=HYPERLINK("http://evil")']);

        $csv = $this->as($this->admin)->get("/api/v1/admin/smart-bins/{$bin->id}/readings/export?from=2027-01-03&to=2027-01-04")->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('2027-01-01 10:00', $csv);
        $this->assertStringContainsString('BIN-9001', $csv);

        $page = $this->as($this->admin)->getJson("/api/v1/admin/smart-bins/{$bin->id}/readings")->assertOk()->json('data');
        $this->assertSame([55, 30], array_column($page, 'fill_percentage'));
        $this->assertSame($this->agent->name, $page[0]['recorded_by']);
    }

    public function test_the_public_map_uses_the_bins_own_location(): void
    {
        $bin = $this->bin(['name' => 'Lake bin', 'location_note' => 'Gate 4', 'area' => 'Dhanmondi', 'district' => 'Dhaka']);
        $this->forgetAuthenticatedUser();
        $point = collect($this->as($this->userWithRole(RoleSlug::Resident))->getJson('/api/v1/map/points')->assertOk()->json('data'))->firstWhere('id', 'bin-'.$bin->id);
        $this->assertSame('Gate 4, Dhanmondi, Dhaka', $point['address']);
        $this->assertNull($point['fill_percentage']); // no reading yet
        $this->assertSame(BinCondition::Normal, $bin->condition());
    }

    // --------------------------------------------------------------- real time

    public function test_changes_are_pushed_live_once_per_bin_after_commit(): void
    {
        $bin = $this->bin();
        Event::fake([SmartBinChanged::class]);

        $this->level($bin, 100)->assertOk(); // a level that also opens an overflow: one push
        Event::assertDispatchedTimes(SmartBinChanged::class, 1);
        Event::assertDispatched(SmartBinChanged::class, fn (SmartBinChanged $e) => $e->binId === $bin->id
            && in_array('level', $e->parts, true) && in_array('overflow', $e->parts, true)
            && $e->broadcastOn()->name === 'private-smart-bins' && $e->broadcastAs() === 'smart-bin.changed'
            && $e->bin['fill_percentage'] === 100 && $e->bin['condition'] === 'overflowing' && ! array_key_exists('serial_number', $e->bin));

        // A refused change (inactive bin) pushes nothing.
        $bin->forceFill(['status' => SmartBinStatus::Inactive])->saveQuietly();
        $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/readings", ['fill_percentage' => 10])->assertUnprocessable();
        Event::assertDispatchedTimes(SmartBinChanged::class, 1);

        $this->as($this->admin)->postJson("/api/v1/admin/smart-bins/{$bin->id}/problem-reports", ['type' => 'damaged'])->assertCreated();
        // STEP 16: the damaged alert it opens goes out in the same message.
        Event::assertDispatched(SmartBinChanged::class, fn (SmartBinChanged $e) => in_array('problem', $e->parts, true) && in_array('alert', $e->parts, true));
    }

    public function test_only_staff_and_collectors_can_join_the_live_channel(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's',
            'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1,
            'broadcasting.connections.reverb.options.scheme' => 'http', 'broadcasting.connections.reverb.options.useTLS' => false]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        $join = function (User $u) {
            $this->forgetAuthenticatedUser();
            Sanctum::actingAs($u);

            return $this->postJson('/api/v1/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-smart-bins']);
        };
        $join($this->agent)->assertOk();
        $join($this->admin)->assertOk();
        $join($this->userWithRole(RoleSlug::Resident))->assertForbidden();
    }
}
