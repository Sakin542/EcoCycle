<?php

namespace Tests\Feature\Api;

use App\Contracts\TextModerator;
use App\Models\User;
use App\Services\Moderation\RuleTextModerator;
use App\Services\Moderation\TextCheck;
use App\Services\Moderation\TextCheckService;
use App\Services\Moderation\TextNormalizer;
use Database\Seeders\ModerationWordSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** STEP 20 Part A: the "Automatic text check" (rules and word lists, not AI). */
class TextCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ModerationWordSeeder::class);
    }

    private function check(string $text, string $kind = 'listing', bool $free = false): TextCheck
    {
        return app(RuleTextModerator::class)->check($text, ['kind' => $kind, 'free' => $free]);
    }

    private function assertRule(string $rule, string $text, string $kind = 'listing', bool $free = false): void
    {
        $this->assertContains($rule, $this->check($text, $kind, $free)->ruleNames(), "Expected rule {$rule} for: {$text}");
    }

    public function test_normalizer_cleans_unicode_case_invisible_characters_and_bangla_digits(): void
    {
        $this->assertSame('017 12', TextNormalizer::clean("  ০১৭\u{200B}   ১২ "));
        $this->assertSame('bkash', TextNormalizer::clean('ＢＫＡＳＨ')); // full-width letters (NFKC)
        $this->assertSame('fuck', TextNormalizer::squeeze('FUUUUCK'));
    }

    public function test_contact_rule_in_english_bangla_and_banglish(): void
    {
        $this->assertRule('contact', 'Call 01712-345678 for details');
        $this->assertRule('contact', 'যোগাযোগ: ০১৭১২ ৩৪৫৬৭৮');           // Bangla digits
        $this->assertRule('contact', 'mail me at rahim.seller@gmail.com');
        $this->assertRule('contact', 'amar number e call korun');      // Banglish
        $this->assertRule('contact', 'whatsapp e knock din');
        $this->assertRule('contact', 'আমার নম্বর নিয়ে নিন');
    }

    public function test_link_payment_and_code_rules(): void
    {
        $this->assertRule('link', 'See photos at www.example-shop.com');
        $this->assertRule('asks_payment', 'Pay advance payment first');
        $this->assertRule('asks_payment', 'বিকাশ নম্বর দিচ্ছি, অগ্রিম দিন');
        $this->assertRule('asks_payment', 'agrim taka pathan');
        // Asking for a code in a chat is blocked; elsewhere it is a small hint.
        $chat = $this->check('Please send me the OTP code', 'message');
        $this->assertSame(TextCheck::BLOCK, $chat->decision);
        $this->assertSame(TextCheck::BLOCK, $this->check('ওটিপি কোড টা দিন', 'message')->decision);
        $this->assertSame(TextCheck::BLOCK, $this->check('pin ta dao', 'message')->decision);
        $this->assertNotSame(TextCheck::BLOCK, $this->check('Submission code is on the bag', 'listing')->decision);
    }

    public function test_price_in_a_free_post_forbidden_items_offensive_and_script(): void
    {
        $this->assertRule('price_in_free_post', 'Sofa, only 500 tk', 'reuse', true);
        $this->assertRule('price_in_free_post', 'চেয়ার ৩০০ টাকা', 'reuse', true);
        $this->assertRule('price_in_free_post', 'dam kom', 'reuse', true);
        $this->assertNotContains('price_in_free_post', $this->check('Sofa, only 500 tk', 'listing')->ruleNames()); // marketplace may have prices
        $this->assertRule('forbidden_item', 'selling a pistol cheap');
        $this->assertRule('forbidden_item', 'ইয়াবা পাওয়া যায়');
        $this->assertRule('forbidden_item', 'ganja ache');
        $this->assertRule('offensive', 'you idiot bastard');
        $this->assertRule('offensive', 'tui ekta harami');
        $this->assertRule('offensive', 'কুত্তা কোথাকার');
        $script = $this->check('<script>alert(1)</script> nice bottles');
        $this->assertSame(TextCheck::BLOCK, $script->decision);
        $this->assertContains('script', $script->ruleNames());
    }

    public function test_whole_words_only_and_negations_are_not_flagged(): void
    {
        foreach ([
            'TV remote without battery, works fine',                // "battery" negated / not "loose battery"
            'Remote, ব্যাটারি ছাড়া',
            'Glass jars from a class party, assorted sizes',        // "ass" inside other words
            'Shipping boxes, cardboard, good condition',            // "pin" in "shipping"
            'Old dam photos? No: damp-free paper stack',            // "dam" in a non-free post is fine
            'Clean PET bottles, 40 kg, caps removed',
            'পরিষ্কার প্লাস্টিকের বোতল, ২০ কেজি',
            'Purano boi, bhalo obostha',                             // Banglish, normal
            'Aluminium cans pressed, ready for pickup',
        ] as $text) {
            $c = $this->check($text);
            $this->assertSame(TextCheck::ALLOW, $c->decision, "Should pass: {$text} (".implode(',', $c->ruleNames()).')');
        }
        // Negated forbidden word passes, but the same item said plainly is flagged.
        $this->assertNotContains('forbidden_item', $this->check('remote without battery')->ruleNames());
        $this->assertContains('forbidden_item', $this->check('loose battery for sale')->ruleNames());
    }

    public function test_duplicates_bursts_and_shouting(): void
    {
        $svc = app(TextCheckService::class);
        $u1 = User::factory()->create()->id;
        $u2 = User::factory()->create()->id;
        $text = 'Clean PET bottles available in Dhanmondi area today';
        $first = $svc->check($text, ['kind' => 'listing', 'user_id' => $u1]);
        $svc->record($first, 'listing', 1, $u1, 'listing', $text);
        $this->assertContains('duplicate', $svc->check($text, ['kind' => 'listing', 'user_id' => $u1])->ruleNames());
        for ($i = 2; $i <= 6; $i++) {
            $svc->record($svc->check("Different post number {$i} about paper", ['kind' => 'listing', 'user_id' => $u2]), 'listing', $i, $u2, 'listing', "Different post number {$i} about paper");
        }
        $this->assertContains('burst', $svc->check('Yet another unrelated post about cans', ['kind' => 'listing', 'user_id' => $u2])->ruleNames());
        $this->assertContains('shouting', $this->check('BUY MY BOTTLES NOW VERY CHEAP')->ruleNames());
    }

    public function test_a_failing_checker_sends_the_text_to_review_and_loses_nothing(): void
    {
        $this->app->bind(TextModerator::class, fn () => new class implements TextModerator
        {
            public function name(): string
            {
                return 'broken';
            }

            public function check(string $text, array $context): TextCheck
            {
                throw new RuntimeException('word list unavailable');
            }
        });
        $c = app(TextCheckService::class)->check('Clean bottles', ['kind' => 'listing']);
        $this->assertSame(TextCheck::REVIEW, $c->decision);
        $this->assertStringContainsString('word list unavailable', (string) $c->error);
        $this->assertSame('We are checking your post. It becomes visible once it is checked.', $c->userMessage());
    }
}
