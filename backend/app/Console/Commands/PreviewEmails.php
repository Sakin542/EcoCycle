<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\PickupAssignedNotification;
use App\Notifications\PickupCompletedNotification;
use App\Notifications\PickupRequestConfirmedNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Notifications\WelcomeNotification;
use Illuminate\Console\Command;

/**
 * Sends every EcoCycle email template, filled with sample data, to one address.
 * Nothing is saved to the database. Links in these samples are not valid.
 */
class PreviewEmails extends Command
{
    protected $signature = 'app:preview-emails {to : Recipient address} {--name=Amina Rahman : Name shown in the emails}';

    protected $description = 'Send all six email templates with sample data, to review the design';

    public function handle(): int
    {
        $to = (string) $this->argument('to');

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error("\"{$to}\" is not a valid email address.");

            return self::FAILURE;
        }

        // An unsaved user: only used to address and personalise the samples.
        $user = (new User)->forceFill(['id' => 0, 'name' => (string) $this->option('name'), 'email' => $to]);

        $samples = [
            'Verify email' => new VerifyEmailNotification,
            'Welcome' => new WelcomeNotification,
            'Reset password' => new ResetPasswordNotification('sample-token-not-valid'),
            'Pickup confirmed' => new PickupRequestConfirmedNotification('PU-1001', 'Thu 24 Dec 2026, 10:00', 'House 12, Road 5, Dhanmondi, Dhaka', ['Plastic', 'Paper & Cardboard', 'Glass']),
            'Pickup assigned' => new PickupAssignedNotification('PU-1001', 'Karim Uddin', 'Thu 24 Dec 2026, 10:00'),
            'Pickup completed' => new PickupCompletedNotification('PU-1001', 12.5, 125),
        ];

        foreach ($samples as $label => $notification) {
            $user->notifyNow($notification, ['mail']);
            $this->line("  sent: {$label}");
        }

        $this->info('All '.count($samples)." sample emails sent to {$to} via ".config('mail.mailers.smtp.host').'.');

        return self::SUCCESS;
    }
}
