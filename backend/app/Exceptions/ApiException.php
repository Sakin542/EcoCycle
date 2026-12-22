<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business-rule failure whose message is safe to show the client,
 * e.g. "This account has been suspended." Rendered by ApiExceptionRenderer.
 */
class ApiException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 400)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public static function forbidden(string $message = 'You are not allowed to perform this action.'): self
    {
        return new self($message, 403);
    }
}
