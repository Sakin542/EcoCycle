<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

/**
 * Email verification. The link opens the React page /verify-email, which
 * calls GET /api/v1/auth/email/verify/{id}/{hash}?expires=&signature=.
 * The signature is relative (path + query), so it stays valid whichever
 * host serves the API (host machine or Docker container).
 */
class VerifyEmailNotification extends VerifyEmail
{
    use BuildsEcoCycleMail;

    protected function verificationUrl($notifiable): string
    {
        $signed = URL::temporarySignedRoute(
            'api.v1.auth.verification.verify',
            now()->addMinutes(config('ecocycle.auth.verification_link_ttl')),
            ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
            absolute: false,
        );

        parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

        return config('ecocycle.frontend_app_url').'/verify-email?'.http_build_query([
            'id' => $notifiable->getKey(),
            'hash' => sha1($notifiable->getEmailForVerification()),
            'expires' => $query['expires'],
            'signature' => $query['signature'],
        ]);
    }

    public function toMail($notifiable): MailMessage
    {
        $url = $this->verificationUrl($notifiable);

        return $this->ecoCycleMail($notifiable, 'Verify your EcoCycle email address', 'verify-email', [
            'url' => $url,
            'minutes' => config('ecocycle.auth.verification_link_ttl'),
        ], 'Confirm my email', $url);
    }
}
