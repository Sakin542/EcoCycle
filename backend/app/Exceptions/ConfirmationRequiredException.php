<?php

namespace App\Exceptions;

/**
 * The action is allowed, but staff must confirm it first (for example replacing a vehicle's
 * collector, or starting maintenance on a vehicle with upcoming work). Answers 409 with
 * `requires_confirmation: true` and the details to show; send the request again with
 * `confirm: true` to go ahead.
 */
class ConfirmationRequiredException extends ApiException
{
    /** @param array<string, mixed> $details */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message, 409);
    }
}
