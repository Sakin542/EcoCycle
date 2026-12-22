<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/** Password reset. The link opens the React page /reset-password?token=&email=. */
class ResetPasswordNotification extends ResetPassword
{
    use BuildsEcoCycleMail;

    protected function resetUrl($notifiable): string
    {
        return config('ecocycle.frontend_app_url').'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }

    public function toMail($notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);

        return $this->ecoCycleMail($notifiable, 'Reset your EcoCycle password', 'reset-password', [
            'url' => $url,
            'minutes' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
        ], 'Choose a new password', $url);
    }
}
