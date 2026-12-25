<?php

namespace App\Contracts;

use App\Services\Moderation\TextCheck;

/**
 * STEP 20: checks a user's text (titles, descriptions, offer notes, chat messages, reviews,
 * requests). The working version is RuleTextModerator (named rules and word lists, never called
 * "AI" or "NLP"). A trained model can be added later behind this same interface (Steps 34-37).
 *
 * @phpstan-type Context array{kind: string, user_id?: int|null, free?: bool}
 */
interface TextModerator
{
    /** A short name saved with every result ("rules-v1"). */
    public function name(): string;

    /** @param array<string, mixed> $context kind (listing, reuse, offer, message, review, request), user_id, free */
    public function check(string $text, array $context): TextCheck;
}
