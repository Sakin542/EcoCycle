<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Checks the mail setup end to end: php artisan app:send-test-email you@example.com */
class SendTestEmail extends Command
{
    protected $signature = 'app:send-test-email {to : Recipient address}';

    protected $description = 'Send a test email using the current MAIL_* settings';

    public function handle(): int
    {
        $to = (string) $this->argument('to');

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error("\"{$to}\" is not a valid email address.");

            return self::FAILURE;
        }

        $mailer = config('mail.default');
        $host = config("mail.mailers.{$mailer}.host");
        $port = config("mail.mailers.{$mailer}.port");
        $this->line("Sending via {$mailer} ({$host}:{$port}) from ".config('mail.from.address').'...');

        try {
            Mail::raw(
                "This is a test email from EcoCycle.\n\nIf you can read this, outgoing mail is configured correctly.\n\nSent ".now()->toDayDateTimeString().' (UTC).',
                fn ($message) => $message->to($to)->subject(config('app.name').' mail test'),
            );
        } catch (Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Test email sent to {$to}.");

        return self::SUCCESS;
    }
}
