<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\ContentFlag;
use App\Models\MarketplaceListing;
use App\Models\ModerationAction;
use App\Models\ModerationWord;
use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MarketplaceFixtures;
use Tests\TestCase;

/** STEP 20 Part A: reports, automatic hiding, staff decisions, appeals, suspensions, blocks, word lists. */
class MarketplaceModerationTest extends TestCase
{
    use MarketplaceFixtures, RefreshDatabase;

    private int $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMarketplace();
        $this->listing = $this->postListing($this->seller)->json('data.id');
    }

    private function report($user, string $reason = 'fake')
    {
        return $this->as($user)->postJson('/api/v1/marketplace/reports', ['type' => 'listing', 'id' => $this->listing, 'reason' => $reason, 'detail' => 'Looks copied']);
    }

    public function test_one_report_per_person_and_never_your_own(): void
    {
        $this->report($this->buyer)->assertCreated();
        $this->report($this->buyer)->assertStatus(409);
        $this->report($this->seller)->assertStatus(422);
        $this->as($this->buyer)->postJson('/api/v1/marketplace/reports', ['type' => 'listing', 'id' => $this->listing, 'reason' => 'nonsense'])->assertStatus(422);
        $this->assertSame(1, ContentFlag::where('source', 'user')->count());
    }

    public function test_three_different_older_accounts_hide_a_post_but_new_accounts_do_not_count(): void
    {
        $new = fn () => $this->userWithRole(RoleSlug::Resident, ['created_at' => now()->subDays(2)]);
        $old = fn () => $this->userWithRole(RoleSlug::Resident, ['created_at' => now()->subDays(20)]);
        foreach ([$new(), $new(), $new(), $old(), $old()] as $u) {
            $this->report($u)->assertCreated();
        }
        $this->assertNull(MarketplaceListing::find($this->listing)->hidden_at); // 3 new + 2 old = only 2 count
        $this->report($old())->assertCreated();
        $this->assertNotNull(MarketplaceListing::find($this->listing)->hidden_at);
        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$this->listing}")->assertNotFound();
        $this->as($this->seller)->getJson("/api/v1/marketplace/listings/{$this->listing}")->assertOk()->assertJsonPath('data.hidden', true);
        $this->assertTrue($this->seller->appNotifications()->where('data->dedupe_key', "moderation:listing:{$this->listing}:auto-hidden")->exists());
    }

    public function test_staff_queue_and_decisions_tell_the_owner_the_reason_but_never_the_reporter(): void
    {
        $this->report($this->buyer);
        $q = $this->as($this->admin)->getJson('/api/v1/admin/moderation/queue')->assertOk()->json('data');
        $this->assertSame($this->listing, $q[0]['id']);
        $item = $this->as($this->admin)->getJson("/api/v1/admin/moderation/items/listing/{$this->listing}")->assertOk()->json('data');
        $this->assertSame($this->buyer->name, $item['flags'][0]['reporter']['name']); // staff see who reported
        $this->assertArrayHasKey('owner_history', $item);

        $this->as($this->admin)->postJson("/api/v1/admin/moderation/items/listing/{$this->listing}/decide", ['action' => 'remove', 'reason' => 'Photos copied from another seller'])->assertOk();
        $this->assertSame('removed', MarketplaceListing::find($this->listing)->status->value);
        $this->assertSame('confirmed', ContentFlag::where('flaggable_id', $this->listing)->value('status'));
        $note = Notification::where('user_id', $this->seller->id)->where('data->event', 'moderation')->latest('id')->first();
        $this->assertStringContainsString('Photos copied from another seller', $note->message);
        $this->assertStringNotContainsString($this->buyer->name, json_encode($note->toArray()));
        $me = $this->as($this->seller)->getJson('/api/v1/marketplace/me')->assertOk()->json('data.actions.0');
        $this->assertNull($me['by']);
        $this->assertTrue($me['can_appeal']);
        // Staff never moderate their own content.
        $own = $this->postListing($this->admin, ['title' => 'Admin bottles for sale', 'description' => 'Clean bottles, 10 kg'])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/items/listing/{$own}/decide", ['action' => 'hide', 'reason' => 'Test'])->assertForbidden();
    }

    public function test_one_appeal_decided_by_another_staff_member_or_recorded_when_alone(): void
    {
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/items/listing/{$this->listing}/decide", ['action' => 'hide', 'reason' => 'Unclear material'])->assertOk();
        $action = ModerationAction::sole();
        $this->as($this->seller)->postJson("/api/v1/marketplace/actions/{$action->id}/appeal", ['text' => 'These are my own photos, taken today.'])->assertCreated();
        $this->as($this->seller)->postJson("/api/v1/marketplace/actions/{$action->id}/appeal", ['text' => 'Again please, look again.'])->assertStatus(409);
        $this->as($this->buyer)->postJson("/api/v1/marketplace/actions/{$action->id}/appeal", ['text' => 'Not my action at all here.'])->assertNotFound();
        $appeal = $action->appeal()->first();
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/appeals/{$appeal->id}/decide", ['overturn' => true, 'note' => 'Looks fine'])->assertForbidden(); // same staff, another exists
        $this->as($this->admin2)->postJson("/api/v1/admin/moderation/appeals/{$appeal->id}/decide", ['overturn' => true, 'note' => 'Photos are original'])->assertOk()
            ->assertJsonPath('data.result', 'overturned')->assertJsonPath('data.same_staff', false);
        $this->assertNull(MarketplaceListing::find($this->listing)->hidden_at);
    }

    public function test_a_single_staff_member_may_decide_the_appeal_and_it_is_recorded(): void
    {
        $this->admin2->roles()->detach();
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/items/listing/{$this->listing}/decide", ['action' => 'hide', 'reason' => 'Unclear'])->assertOk();
        $action = ModerationAction::sole();
        $this->as($this->seller)->postJson("/api/v1/marketplace/actions/{$action->id}/appeal", ['text' => 'Please look again at my photos.'])->assertCreated();
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/appeals/{$action->appeal()->value('id')}/decide", ['overturn' => false, 'note' => 'Still unclear'])->assertOk()
            ->assertJsonPath('data.same_staff', true);
    }

    public function test_a_suspended_user_reads_but_cannot_post_and_blocks_hide_listings(): void
    {
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/items/user/{$this->seller->id}/decide", ['action' => 'suspend', 'reason' => 'Repeated fake posts', 'suspend_days' => 7])->assertOk();
        $this->as($this->seller)->getJson('/api/v1/marketplace/listings')->assertOk();
        $this->as($this->seller)->getJson('/api/v1/marketplace/me')->assertJsonPath('data.can_post', false);
        $this->postListing($this->seller, ['title' => 'Another lot of PET bottles'])->assertForbidden();
        $this->assertSame('active', $this->seller->fresh()->status->value); // the account itself is not suspended

        $other = $this->postListing($this->admin2, ['title' => 'Cans from the office', 'description' => 'Aluminium cans, 12 kg'])->json('data.id');
        $this->as($this->buyer)->postJson("/api/v1/marketplace/blocks/{$this->admin2->id}")->assertOk();
        $this->assertNotContains($other, collect($this->as($this->buyer)->getJson('/api/v1/marketplace/listings')->json('data'))->pluck('id'));
        $this->as($this->buyer)->getJson("/api/v1/marketplace/listings/{$other}")->assertNotFound();
        $this->as($this->admin2)->getJson("/api/v1/marketplace/listings/{$other}")->assertOk();
    }

    public function test_word_lists_test_text_and_rule_results(): void
    {
        $this->as($this->admin)->postJson('/api/v1/admin/moderation/words', ['term' => 'scrap gold', 'language' => 'en', 'category' => 'forbidden', 'points' => 3])->assertCreated();
        $this->as($this->admin)->postJson('/api/v1/admin/moderation/text-check', ['text' => 'selling scrap gold'])->assertOk()
            ->assertJsonPath('data.decision', 'review')->assertJsonPath('data.rules.0.rule', 'forbidden_item');
        $word = ModerationWord::where('term', 'scrap gold')->first();
        $this->as($this->admin)->putJson("/api/v1/admin/moderation/words/{$word->id}", ['active' => false])->assertOk();
        $this->as($this->admin)->postJson('/api/v1/admin/moderation/text-check', ['text' => 'selling scrap gold'])->assertJsonPath('data.decision', 'allow');
        $this->assertGreaterThan(0, collect($this->as($this->admin)->getJson('/api/v1/admin/moderation/words')->json('data'))->where('needs_review', true)->count());

        $id = $this->postListing($this->seller, ['title' => 'Bottles', 'description' => 'call 01812345678'])->json('data.id');
        $flag = ContentFlag::where('flaggable_id', $id)->where('rule', 'contact')->sole();
        $this->as($this->admin)->postJson("/api/v1/admin/moderation/flags/{$flag->id}/review", ['confirm' => true])->assertOk();
        $rules = collect($this->as($this->admin)->getJson('/api/v1/admin/moderation/rules')->json('data.rules'))->keyBy('rule');
        $this->assertSame(1, $rules['contact']['confirmed']);
        $this->assertSame(100, $rules['contact']['confirmed_percent']);
        $this->as($this->seller)->getJson('/api/v1/admin/moderation/rules')->assertForbidden();
    }
}
