<?php

namespace Tests\Feature\Console;

use App\Enums\RoleSlug;
use App\Models\RecyclingCenter;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\User;
use App\Models\WasteCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** STEP 18, Part C: vision:export-grading-data. */
class ExportGradingDataTest extends TestCase
{
    use RefreshDatabase;

    private function submission(User $resident, RecyclingCenter $center, string $status): RecyclingSubmission
    {
        static $n = 0;

        return RecyclingSubmission::forceCreate(['submission_code' => 'RS-TEST-'.(++$n), 'user_id' => $resident->id, 'recycling_center_id' => $center->id,
            'method' => 'drop_off', 'planned_date' => '2027-01-05', 'status' => $status]);
    }

    private function item(RecyclingSubmission $s, WasteCategory $c, ?string $grade, bool $influenced = false): RecyclingSubmissionItem
    {
        return RecyclingSubmissionItem::forceCreate(['recycling_submission_id' => $s->id, 'waste_category_id' => $c->id, 'grade' => $grade,
            'received_weight_kg' => 2, 'accepted_weight_kg' => $grade === 'rejected' ? 0 : 2, 'rejected_weight_kg' => $grade === 'rejected' ? 2 : 0,
            'ai_suggestion_shown' => $influenced, 'ai_shown_before_choice' => $influenced]);
    }

    private function photo(RecyclingSubmissionItem $item, string $by): void
    {
        $path = "recycling/{$item->recycling_submission_id}/{$item->id}/".uniqid().'.jpg';
        Storage::disk('local')->put($path, 'jpeg-bytes');
        RecyclingItemPhoto::forceCreate(['recycling_submission_item_id' => $item->id, 'taken_by' => $by, 'path' => $path, 'size_bytes' => 10]);
    }

    public function test_exports_only_graded_center_photos_of_completed_submissions_without_personal_data(): void
    {
        Storage::fake('local');
        $resident = $this->userWithRole(RoleSlug::Resident, ['name' => 'Rahima Akter', 'email' => 'rahima@example.test']);
        $center = RecyclingCenter::factory()->create(['name' => 'Secret Depot']);
        $plastic = WasteCategory::factory()->create(['slug' => 'plastic']);

        $done = $this->submission($resident, $center, 'completed');
        $a = $this->item($done, $plastic, 'A');
        $this->photo($a, 'center');
        $this->photo($a, 'center');
        $this->photo($a, 'resident');                                   // resident photo: never exported
        $this->photo($this->item($done, $plastic, 'rejected'), 'center'); // rejected: not a training grade
        $this->photo($this->item($done, $plastic, 'B', true), 'center');  // AI shown before choice: left out
        $this->photo($this->item($this->submission($resident, $center, 'received'), $plastic, 'C'), 'center'); // not completed

        $this->artisan('vision:export-grading-data')->assertSuccessful();

        $files = collect(Storage::disk('local')->allFiles('grading-export'))->reject(fn ($f) => str_ends_with($f, 'labels.csv'))->values();
        $this->assertCount(2, $files);
        $files->each(fn ($f) => $this->assertStringStartsWith('grading-export/plastic/A/', $f));
        $groups = $files->map(fn ($f) => explode('_', basename($f))[0])->unique();
        $this->assertCount(1, $groups, 'all photos of one submission share one group id');

        $csv = Storage::disk('local')->get('grading-export/labels.csv');
        $this->assertStringContainsString('file,material,grade,group,suggestion_seen_before_choice,place', $csv);
        $this->assertMatchesRegularExpression('/,no,p[a-p]{8}\r?\n/', $csv, 'an anonymous place code per center, letters only');
        foreach (['Rahima', 'rahima@example.test', 'Secret Depot', 'RS-TEST', '2027-01-05', (string) $resident->id] as $private) {
            $this->assertStringNotContainsString($private, $csv);
        }

        // With --include-influenced the B photo comes too, marked.
        $this->artisan('vision:export-grading-data', ['--dir' => 'with-influenced', '--include-influenced' => true])->assertSuccessful();
        $this->assertStringContainsString(',plastic,B,', Storage::disk('local')->get('with-influenced/labels.csv'));
        $this->assertStringContainsString(',yes', Storage::disk('local')->get('with-influenced/labels.csv'));
    }
}
