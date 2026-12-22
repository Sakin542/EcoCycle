<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const GENERIC = 'If an account exists for that email, a password reset link has been sent.';

    private function requestResetToken(User $user): string
    {
        Notification::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($n) use ($user, &$token) {
            $token = $n->token;
            $link = $n->toMail($user)->actionUrl;
            $this->assertStringStartsWith('http://localhost:5173/reset-password?token=', $link);
            $this->assertStringContainsString('email='.urlencode($user->email), $link);

            return true;
        });

        return (string) $token;
    }

    public function test_forgot_password_sends_a_reset_link_to_the_frontend(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);

        $token = $this->requestResetToken($user);

        $this->assertNotEmpty($token);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        // The token is stored hashed, never in plain text.
        $this->assertDatabaseMissing('password_reset_tokens', ['token' => $token]);
    }

    public function test_a_second_reset_email_within_a_minute_is_suppressed(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $this->requestResetToken($user);

        Notification::fake();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', self::GENERIC);

        Notification::assertNothingSent();
    }

    public function test_forgot_password_does_not_reveal_whether_an_email_exists(): void
    {
        Notification::fake();
        $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'amina@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();

        $this->assertSame($known, $unknown);
        $this->assertSame(self::GENERIC, $known['message']);
    }

    public function test_forgot_password_validates_the_email(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_a_valid_token_resets_the_password_and_signs_out_every_device(): void
    {
        Event::fake([PasswordReset::class]);
        $user = $this->userWithRole(RoleSlug::Resident, ['password' => 'OldPassword1']);
        $oldToken = $user->createToken('laptop')->plainTextToken;
        $resetToken = $this->requestResetToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'NewPassword2',
            'password_confirmation' => 'NewPassword2',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('NewPassword2', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        Event::assertDispatched(PasswordReset::class);

        $this->withToken($oldToken)->getJson('/api/v1/auth/user')->assertUnauthorized();
        $this->forgetAuthenticatedUser();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'NewPassword2'])->assertOk();
    }

    public function test_a_reset_token_works_only_once(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $token = $this->requestResetToken($user);
        $payload = ['token' => $token, 'email' => $user->email, 'password' => 'NewPassword2', 'password_confirmation' => 'NewPassword2'];

        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();
        $this->postJson('/api/v1/auth/reset-password', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'This password reset link is invalid or has expired.');
    }

    public function test_expired_and_invalid_tokens_are_rejected_with_the_same_message(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['password' => 'OldPassword1']);
        $token = $this->requestResetToken($user);
        $payload = fn ($t, $email) => ['token' => $t, 'email' => $email, 'password' => 'NewPassword2', 'password_confirmation' => 'NewPassword2'];

        $wrong = $this->postJson('/api/v1/auth/reset-password', $payload('wrong-token', $user->email))->assertUnprocessable()->json();
        $unknown = $this->postJson('/api/v1/auth/reset-password', $payload($token, 'nobody@example.com'))->assertUnprocessable()->json();
        $this->assertSame($wrong, $unknown);

        $this->travel(61)->minutes();
        $this->postJson('/api/v1/auth/reset-password', $payload($token, $user->email))->assertUnprocessable();

        $this->assertTrue(Hash::check('OldPassword1', $user->fresh()->password));
    }

    public function test_reset_requires_a_strong_confirmed_password(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $token = $this->requestResetToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => $user->email, 'password' => 'weak', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        Notification::fake();

        foreach (range(1, config('ecocycle.rate_limits.password_reset')) as $_) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'amina@example.com'])->assertOk();
        }

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'amina@example.com'])->assertStatus(429);
    }
}
