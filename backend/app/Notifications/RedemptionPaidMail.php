<?php

namespace App\Notifications;

use App\Notifications\Concerns\BuildsEcoCycleMail;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * STEP 19: the only waste bank email, "your payout was paid". It carries the code, the amount
 * and the method, never the wallet or bank details.
 */
class RedemptionPaidMail extends Notification
{
    use BuildsEcoCycleMail, Queueable;

    public function __construct(
        public readonly string $code,
        public readonly string $amount,
        public readonly string $method,
        public readonly ?CarbonInterface $paidAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = $this->frontendUrl('/dashboard/waste-bank');

        return $this->ecoCycleMail($notifiable, "Payout {$this->code} paid", 'redemption-paid', [
            'code' => $this->code,
            'amount' => $this->amount,
            'method' => $this->method,
            'paidAt' => $this->paidAt?->setTimezone(config('ecocycle.waste_bank.timezone'))->format('j M Y, H:i'),
            'bankUrl' => $url,
        ], 'Open my waste bank', $url);
    }
}
