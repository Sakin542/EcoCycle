<?php

namespace App\Services\Moderation;

/**
 * The result of the automatic text check: allow, review or block, with the rules that matched.
 * Rule names and samples are for staff only; users get userMessage().
 */
final class TextCheck
{
    public const ALLOW = 'allow';

    public const REVIEW = 'review';

    public const BLOCK = 'block';

    /** @param list<array{rule: string, points: int, block: bool, sample: string}> $rules */
    public function __construct(
        public readonly string $decision,
        public readonly int $points,
        public readonly array $rules,
        public readonly string $checker,
        public readonly ?string $error = null,
    ) {}

    public static function failed(string $checker, string $error): self
    {
        return new self(self::REVIEW, 0, [], $checker, mb_substr($error, 0, 255));
    }

    public function blocked(): bool
    {
        return $this->decision === self::BLOCK;
    }

    public function needsReview(): bool
    {
        return $this->decision === self::REVIEW;
    }

    /** @return list<string> */
    public function ruleNames(): array
    {
        return array_values(array_unique(array_column($this->rules, 'rule')));
    }

    /** What the user sees: simple, without details that help to get around a rule. */
    public function userMessage(): ?string
    {
        return match ($this->decision) {
            self::BLOCK => 'This text cannot be posted. Please remove contact details, links or payment requests and keep to the marketplace rules.',
            self::REVIEW => 'We are checking your post. It becomes visible once it is checked.',
            default => null,
        };
    }
}
