<?php

namespace App\Services\Moderation;

use App\Contracts\TextModerator;
use App\Models\ModerationWord;
use App\Models\TextCheckResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * STEP 20: the automatic text check, done with named rules and word lists (English, Bangla and
 * Banglish, kept in moderation_words). It is not AI and is never called that.
 *
 * Rules (name: points):
 *  - contact (3): a phone number, an email address or a social / messenger account
 *  - link (2): a web link
 *  - asks_payment (3): advance payment, bKash or Nagad transfer words
 *  - asks_code (block in chat, 1 elsewhere): asking for an OTP, PIN or code
 *  - price_in_free_post (3): a price in a post that must be free (reuse board)
 *  - forbidden_item (3): forbidden or dangerous items ("without battery" does not count)
 *  - offensive (3): offensive words
 *  - duplicate (2): the same text from the same person again within 24 hours
 *  - burst (2): many posts in a short time
 *  - shouting (1): mostly capitals or symbols
 *  - script (block): HTML script or JavaScript
 * Words match as whole words only (Bangla letters and vowel signs count as letters), so "class"
 * never matches "ass" and "remote without battery" is not a loose battery.
 * Decision: block when a block rule matched; review at >= ecocycle.moderation.text_review_points;
 * otherwise allow.
 */
class RuleTextModerator implements TextModerator
{
    private const NEGATIONS = ['without', 'no', 'not', 'excluding', 'minus', 'bina', 'বিনা', 'ছাড়া', 'chara', 'chhara', 'sara'];

    private const REQUEST_WORDS = ['send', 'give', 'share', 'tell', 'forward', 'dao', 'den', 'din', 'diben', 'dite', 'bolen', 'bolun', 'pathan', 'pathao', 'দিন', 'দাও', 'দেন', 'দিবেন', 'পাঠান', 'পাঠাও', 'বলুন', 'বলেন', 'শেয়ার'];

    private const SOCIAL = ['facebook', 'fb', 'whatsapp', 'whats app', 'imo', 'telegram', 'viber', 'instagram', 'messenger', 'insta', 'wa.me', 't.me', 'fb.com', 'm.me', 'হোয়াটসঅ্যাপ', 'ফেসবুক', 'ইমো'];

    public function name(): string
    {
        return 'rules-v1';
    }

    public function check(string $text, array $context): TextCheck
    {
        $kind = (string) ($context['kind'] ?? 'listing');
        $clean = TextNormalizer::clean($text);
        $squeezed = TextNormalizer::squeeze($text);
        $hits = [];
        $add = function (string $rule, int $points, string $sample, bool $block = false) use (&$hits) {
            $hits[] = ['rule' => $rule, 'points' => $points, 'block' => $block, 'sample' => mb_substr($sample, 0, 60)];
        };

        // script: HTML or JavaScript that could run in a page.
        if (preg_match('/<\s*\/?\s*(script|iframe|object|embed)\b|javascript\s*:|\bon(error|load|click|mouseover)\s*=/iu', $clean, $m)) {
            $add('script', 5, $m[0], true);
        }

        // contact: phone, email or social account.
        if (preg_match('/(?:\+?\s*8\s*8[\s.\-]*)?0[\s.\-]*1[\s.\-]*[3-9](?:[\s.\-]*\d){8}/u', $clean, $m)) {
            $add('contact', 3, 'phone number');
        } elseif (preg_match('/[\p{L}0-9._%+\-]+\s*(?:@|\(at\)|\[at\])\s*[\p{L}0-9.\-]+\s*(?:\.|\(dot\)|\[dot\])\s*[a-z]{2,}/u', $clean)) {
            $add('contact', 3, 'email address');
        } elseif ($w = $this->firstWord($squeezed, [...self::SOCIAL, ...$this->words('contact')->pluck('term')->all()])) {
            $add('contact', 3, $w);
        }

        // link
        if (preg_match('/https?:\/\/|\bwww\.|\b[a-z0-9\-]{2,}\.(?:com|net|org|bd|xyz|info|io|me|ly|link|shop|top)\b/iu', $clean, $m)) {
            $add('link', 2, $m[0]);
        }

        // asks_payment: advance, bKash / Nagad transfer.
        if ($w = $this->firstWord($squeezed, $this->words('payment')->pluck('term')->all())) {
            $add('asks_payment', $this->pointsOf('payment', $w, 3), $w);
        }

        // asks_code: OTP / PIN / code. Blocked in chat when someone asks for it.
        if ($w = $this->firstWord($squeezed, $this->words('code')->pluck('term')->all())) {
            $asks = $this->firstWord($squeezed, self::REQUEST_WORDS) !== null;
            if ($kind === 'message' && $asks) {
                $add('asks_code', 5, $w, true);
            } else {
                $add('asks_code', 1, $w);
            }
        }

        // price_in_free_post: the reuse board is always free.
        if (! empty($context['free'])) {
            if (preg_match('/\d+(?:[.,]\d+)?\s*(?:tk|taka|bdt|৳|টাকা|টাকায়)|(?:tk|taka|bdt|৳)\s*\.?\s*\d+/u', $clean, $m)) {
                $add('price_in_free_post', 3, $m[0]);
            } elseif ($w = $this->firstWord($squeezed, $this->words('price')->pluck('term')->all())) {
                $add('price_in_free_post', 3, $w);
            }
        }

        // forbidden_item, unless negated ("remote without battery", "ব্যাটারি ছাড়া").
        foreach ($this->words('forbidden') as $word) {
            if ($this->matchesNotNegated($squeezed, $word->term)) {
                $add('forbidden_item', (int) $word->points ?: 3, $word->term);
                break;
            }
        }

        // offensive
        if ($w = $this->firstWord($squeezed, $this->words('offensive')->pluck('term')->all())) {
            $add('offensive', $this->pointsOf('offensive', $w, 3), $w);
        }

        // duplicate and burst (need the person).
        $userId = $context['user_id'] ?? null;
        if ($userId) {
            if (mb_strlen($squeezed) >= 20 && TextCheckResult::query()->where('user_id', $userId)->where('text_hash', self::hash($text))
                ->where('created_at', '>=', now()->subHours((int) config('ecocycle.moderation.duplicate_hours', 24)))->exists()) {
                $add('duplicate', 2, 'same text again');
            }
            if ($kind !== 'message' && TextCheckResult::query()->where('user_id', $userId)->where('kind', $kind)
                ->where('created_at', '>=', now()->subMinutes((int) config('ecocycle.moderation.burst_minutes', 10)))->count() >= (int) config('ecocycle.moderation.burst_posts', 5)) {
                $add('burst', 2, 'many posts in a short time');
            }
        }

        // shouting: mostly capitals (Latin) or symbols.
        $letters = preg_match_all('/[A-Za-z]/', $text);
        $upper = preg_match_all('/[A-Z]/', $text);
        $symbols = preg_match_all('/[^\p{L}\p{M}\p{N}\s]/u', $text);
        $len = mb_strlen(preg_replace('/\s+/u', '', $text) ?? '');
        if (($letters >= 12 && $upper / max(1, $letters) > 0.7) || ($len >= 12 && $symbols / max(1, $len) > 0.5)) {
            $add('shouting', 1, 'capitals or symbols');
        }

        $points = array_sum(array_column($hits, 'points'));
        $decision = collect($hits)->contains('block', true) ? TextCheck::BLOCK
            : ($points >= (int) config('ecocycle.moderation.text_review_points', 2) ? TextCheck::REVIEW : TextCheck::ALLOW);

        return new TextCheck($decision, $points, $hits, $this->name());
    }

    /** The same text from the same person (after cleaning). */
    public static function hash(string $text): string
    {
        return sha1(TextNormalizer::squeeze($text));
    }

    /** @return Collection<int, ModerationWord> */
    private function words(string $category): Collection
    {
        // Cached for a minute; ModerationWord changes clear it.
        return Cache::remember("moderation-words:{$category}", 60, fn () => ModerationWord::query()->where('category', $category)->where('active', true)
            ->orderByRaw('CHAR_LENGTH(term) DESC')->get(['id', 'term', 'points']));
    }

    private function pointsOf(string $category, string $term, int $default): int
    {
        return (int) ($this->words($category)->first(fn ($w) => TextNormalizer::squeeze($w->term) === $term)?->points ?: $default);
    }

    /** The first listed word found as a whole word in the text (already squeezed). @param list<string> $terms */
    private function firstWord(string $text, array $terms): ?string
    {
        foreach ($terms as $term) {
            $t = TextNormalizer::squeeze((string) $term);
            if ($t !== '' && preg_match($this->pattern($t), $text)) {
                return $t;
            }
        }

        return null;
    }

    private function matchesNotNegated(string $text, string $term): bool
    {
        $t = TextNormalizer::squeeze($term);
        if ($t === '' || ! preg_match_all($this->pattern($t), $text, $all, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $neg = implode('|', array_map(fn ($n) => preg_quote(TextNormalizer::squeeze($n), '/'), self::NEGATIONS));
        foreach ($all[0] as [$found, $offset]) {
            // Offsets are bytes: turn them into characters so a Bangla letter is never cut in half.
            $at = mb_strlen(substr($text, 0, $offset));
            $before = mb_substr($text, max(0, $at - 30), min(30, $at));
            $after = mb_substr($text, $at + mb_strlen($found), 20);
            $negatedBefore = preg_match('/(?<![\p{L}\p{M}\p{N}])(?:'.$neg.')(?![\p{L}\p{M}\p{N}])(?:\s+[\p{L}\p{M}]+){0,2}\s*$/u', $before);
            $negatedAfter = preg_match('/^\s*(?:'.$neg.')(?![\p{L}\p{M}\p{N}])/u', $after);
            if (! $negatedBefore && ! $negatedAfter) {
                return true;
            }
        }

        return false;
    }

    /** Whole word: no letter, vowel sign or digit right before or after (works for Bangla). */
    private function pattern(string $term): string
    {
        $body = implode('\s+', array_map(fn ($p) => preg_quote($p, '/'), preg_split('/\s+/u', $term) ?: [$term]));

        return '/(?<![\p{L}\p{M}\p{N}])'.$body.'(?![\p{L}\p{M}\p{N}])/u';
    }
}
