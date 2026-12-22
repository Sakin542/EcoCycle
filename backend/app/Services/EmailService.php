<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\WelcomeNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * Sends account emails. A mail outage must never break registration or leak
 * information, so failures are logged and reported as `false`, not thrown.
 * Local development delivers to Mailpit (http://127.0.0.1:8025).
 */
class EmailService
{
    public function sendVerification(User $user): bool
    {
        return $this->attempt('verification', $user->id, fn () => $user->sendEmailVerificationNotification());
    }

    public function sendWelcome(User $user): bool
    {
        return $this->attempt('welcome', $user->id, fn () => $user->notify(new WelcomeNotification));
    }

    /**
     * Emails a reset link if the account exists. Returns the broker status for
     * logging only: callers must answer the client the same way regardless.
     */
    public function sendPasswordResetLink(string $email): ?string
    {
        $status = null;

        $this->attempt('password-reset', null, function () use ($email, &$status) {
            $status = Password::sendResetLink(['email' => $email]);
        });

        return $status;
    }

    private function attempt(string $type, ?int $userId, callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            Log::error("Failed to send {$type} email", ['user_id' => $userId, 'exception' => $e::class, 'message' => $e->getMessage()]);

            return false;
        }
    }
}
