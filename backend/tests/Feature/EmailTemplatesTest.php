<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PickupAssignedNotification;
use App\Notifications\PickupCompletedNotification;
use App\Notifications\PickupRequestConfirmedNotification;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use App\Notifications\WelcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/** Every email renders in the Editorial Paper design, as HTML and as plain text. */
class EmailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{0: object, 1: string, 2: string, 3: list<string>}> */
    private function cases(): array
    {
        return [
            [new VerifyEmailNotification, 'Verify your EcoCycle email address', 'Account notice', ['/verify-email?', 'valid for 60 minutes']],
            [new ResetPasswordNotification('tok123'), 'Reset your EcoCycle password', 'Security notice', ['/reset-password?token=tok123', 'works once']],
            [new WelcomeNotification, 'Welcome to EcoCycle', 'Welcome', ['Your account is ready, Amina.', '/dashboard']],
            [new PickupRequestConfirmedNotification('PU-1001', '24 Dec 2026, 10:00', 'House 12, Road 5', ['Plastic', 'Glass']),
                'Pickup request PU-1001 received', 'Pickup request', ['House 12, Road 5', 'Plastic, Glass']],
            [new PickupAssignedNotification('PU-1001', 'Karim Uddin', '24 Dec 2026, 10:00'),
                'A collection agent is assigned to pickup PU-1001', 'Pickup update', ['Karim Uddin', '24 Dec 2026, 10:00']],
            [new PickupCompletedNotification('PU-1001', 12.5, 125), 'Pickup PU-1001 completed', 'Collection receipt', ['12.5 kg', '+125']],
        ];
    }

    public function test_every_template_renders_html_and_plain_text(): void
    {
        $user = User::factory()->unverified()->create(['name' => 'Amina Rahman', 'email' => 'amina@example.com']);

        foreach ($this->cases() as [$notification, $subject, $label, $expected]) {
            $mail = $notification->toMail($user);
            $html = (string) $mail->render();
            $text = View::make($mail->view['text'], $mail->data())->render();

            $this->assertSame($subject, $mail->subject);
            $this->assertNotNull($mail->actionUrl, "{$subject}: action URL");

            // The shared design: paper card, header label, footer with the recipient.
            $this->assertStringContainsString('#F4F2EA', $html);
            $this->assertStringContainsString($label, $html);
            $this->assertStringContainsString('Sent to amina@example.com', $html);
            $this->assertStringContainsString(e($mail->actionUrl), $html);

            foreach ($expected as $needle) {
                $this->assertStringContainsString(e($needle), $html, "{$subject}: HTML has {$needle}");
                $this->assertStringContainsString($needle, $text, "{$subject}: text has {$needle}");
            }

            $this->assertStringNotContainsString('<', $text, "{$subject}: plain text has no HTML");
            $this->assertStringContainsString($mail->actionUrl, $text);
        }
    }

    public function test_user_supplied_values_are_escaped_in_html(): void
    {
        $user = User::factory()->create(['name' => '<script>alert(1)</script> Mallory']);

        $html = (string) (new PickupAssignedNotification('PU-1', '<img src=x onerror=alert(2)>', 'soon'))->toMail($user)->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x', $html);
    }
}
