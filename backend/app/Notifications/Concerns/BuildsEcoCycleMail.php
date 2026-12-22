<?php

namespace App\Notifications\Concerns;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

/**
 * Builds a MailMessage from the "Editorial Paper" templates in
 * resources/views/emails (HTML) and resources/views/emails/text (plain text).
 * The action URL is also set on the message, so tests and clients can read it.
 */
trait BuildsEcoCycleMail
{
    /** @param array<string, mixed> $data */
    protected function ecoCycleMail(object $notifiable, string $subject, string $template, array $data, ?string $actionText = null, ?string $actionUrl = null): MailMessage
    {
        $message = (new MailMessage)
            ->subject($subject)
            ->view(
                ['html' => "emails.{$template}", 'text' => "emails.text.{$template}"],
                $data + [
                    'name' => $notifiable->name ?? 'there',
                    'firstName' => Str::of($notifiable->name ?? 'there')->trim()->before(' ')->toString(),
                    'email' => $notifiable->email ?? null,
                ],
            );

        if ($actionText !== null && $actionUrl !== null) {
            $message->action($actionText, $actionUrl);
        }

        return $message;
    }

    protected function frontendUrl(string $path = ''): string
    {
        return config('ecocycle.frontend_app_url').$path;
    }
}
