<?php

namespace App\Services\Moderation;

use App\Contracts\TextModerator;
use App\Models\ContentFlag;
use App\Models\TextCheckResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * STEP 20: runs the "Automatic text check" (the bound TextModerator) and records what it found.
 * If the checker fails, the text goes to review (never lost, never published unchecked).
 */
class TextCheckService
{
    /** Which reason a staff member sees for each rule. */
    public const RULE_REASON = [
        'contact' => 'spam', 'link' => 'spam', 'asks_payment' => 'asks_money', 'asks_code' => 'asks_money',
        'price_in_free_post' => 'not_allowed', 'forbidden_item' => 'unsafe', 'offensive' => 'offensive',
        'duplicate' => 'spam', 'burst' => 'spam', 'shouting' => 'spam', 'script' => 'spam', 'check_failed' => 'other',
    ];

    /** The checker is looked up each time, so a newly bound one (a later model) is used at once. */
    private function moderator(): TextModerator
    {
        return app(TextModerator::class);
    }

    /** @param array<string, mixed> $context kind, user_id, free */
    public function check(string $text, array $context): TextCheck
    {
        if (trim($text) === '') {
            return new TextCheck(TextCheck::ALLOW, 0, [], $this->moderator()->name());
        }
        try {
            return $this->moderator()->check($text, $context);
        } catch (Throwable $e) {
            Log::warning('Automatic text check failed: '.$e->getMessage());

            return TextCheck::failed($this->moderator()->name(), $e->getMessage());
        }
    }

    /**
     * Saves the result for a thing (listing 12, message 40, ...) and, unless it was allowed,
     * one open flag per matched rule (source text_rules) for the staff queue.
     */
    public function record(TextCheck $check, string $type, int $id, ?int $userId, string $kind, string $text, ?int $ownerId = null, bool $flags = true): void
    {
        $r = new TextCheckResult;
        $r->forceFill([
            'checkable_type' => $type, 'checkable_id' => $id, 'user_id' => $userId, 'kind' => $kind,
            'text_hash' => trim($text) !== '' ? RuleTextModerator::hash($text) : null,
            'decision' => $check->decision, 'points' => $check->points, 'rules' => $check->rules,
            'checker' => $check->checker, 'error' => $check->error,
        ])->save();

        if ($check->decision === TextCheck::ALLOW || ! $flags) {
            return;
        }
        $rules = $check->rules ?: [['rule' => 'check_failed', 'points' => 0, 'block' => false, 'sample' => (string) $check->error]];
        foreach ($rules as $hit) {
            $exists = ContentFlag::query()->where('flaggable_type', $type)->where('flaggable_id', $id)->where('source', 'text_rules')
                ->where('rule', $hit['rule'])->where('status', 'open')->exists();
            if ($exists) {
                continue;
            }
            $f = new ContentFlag;
            $f->forceFill([
                'flaggable_type' => $type, 'flaggable_id' => $id, 'owner_id' => $ownerId ?? $userId, 'source' => 'text_rules',
                'reason' => self::RULE_REASON[$hit['rule']] ?? 'other', 'rule' => $hit['rule'],
                'detail' => "Automatic text check: rule \"{$hit['rule']}\" matched (".($hit['sample'] ?? '').').',
                'score' => $hit['points'], 'status' => 'open',
            ])->save();
        }
    }
}
