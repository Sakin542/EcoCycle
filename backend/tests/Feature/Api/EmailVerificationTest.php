<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Notifications\WelcomeNotification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function unverifiedResident(): User
    {
        return User::factory()->unverified()->withRole(RoleSlug::Resident)->create(['email' => 'amina@example.com']);
    }

    /** Turns the React link from the email into the API call the page makes. */
    private function apiPathFromEmail(User $user): string
    {
        $link = null;
        Notification::assertSentTo($user, VerifyEmailNotification::class, function ($n) use ($user, &$link) {
            $link = $n->toMail($user)->actionUrl;

            return true;
        });

        $this->assertStringStartsWith('http://localhost:5173/verify-email?', $link);
        parse_str(parse_url($link, PHP_URL_QUERY), $q);

        return "/api/v1/auth/email/verify/{$q['id']}/{$q['hash']}?".http_build_query(['expires' => $q['expires'], 'signature' => $q['signature']]);
    }

    public function test_the_emailed_link_verifies_the_account_and_sends_a_welcome_email(): void
    {
        Notification::fake();
        Event::fake([Verified::class]);
        $user = $this->unverifiedResident();

        $this->withTokenFor($user)->postJson('/api/v1/auth/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('message', 'Verification link sent. Please check your inbox.');

        // The link works without a token: users often open it on another device.
        $this->forgetAuthenticatedUser();
        $this->withHeaders(['Authorization' => ''])->getJson($this->apiPathFromEmail($user))
            ->assertOk()
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonPath('message', 'Email verified successfully. Welcome to EcoCycle!');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Event::assertDispatched(Verified::class);
        Notification::assertSentTo($user, WelcomeNotification::class);
    }

    public function test_using_the_link_twice_is_harmless_and_sends_no_second_welcome(): void
    {
        Notification::fake();
        $user = $this->unverifiedResident();
        $user->sendEmailVerificationNotification();
        $path = $this->apiPathFromEmail($user);

        $this->getJson($path)->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('message', 'Your email address is already verified.');

        Notification::assertSentToTimes($user, WelcomeNotification::class, 1);
    }

    public function test_a_tampered_signature_is_rejected(): void
    {
        Notification::fake();
        $user = $this->unverifiedResident();
        $user->sendEmailVerificationNotification();

        $this->getJson($this->apiPathFromEmail($user).'x')->assertForbidden()->assertJsonPath('success', false);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_signed_link_cannot_be_reused_for_another_user(): void
    {
        Notification::fake();
        $user = $this->unverifiedResident();
        $other = User::factory()->unverified()->withRole(RoleSlug::Resident)->create();
        $user->sendEmailVerificationNotification();

        // Swapping the id invalidates the signature.
        $path = preg_replace('#/verify/\d+/#', "/verify/{$other->id}/", $this->apiPathFromEmail($user));
        $this->getJson($path)->assertForbidden();
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    public function test_the_link_stops_working_if_the_email_changes(): void
    {
        Notification::fake();
        $user = $this->unverifiedResident();
        $user->sendEmailVerificationNotification();
        $path = $this->apiPathFromEmail($user);

        $user->forceFill(['email' => 'new@example.com'])->save();

        $this->getJson($path)->assertForbidden()->assertJsonPath('message', 'This verification link is invalid.');
    }

    public function test_an_expired_link_is_rejected(): void
    {
        Notification::fake();
        $user = $this->unverifiedResident();
        $user->sendEmailVerificationNotification();
        $path = $this->apiPathFromEmail($user);

        $this->travel(config('ecocycle.auth.verification_link_ttl') + 1)->minutes();

        $this->getJson($path)->assertForbidden();
    }

    public function test_already_verified_users_are_not_sent_another_link(): void
    {
        Notification::fake();
        $user = $this->userWithRole(RoleSlug::Resident); // factory users are verified

        $this->withTokenFor($user)->postJson('/api/v1/auth/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('message', 'Your email address is already verified.');

        Notification::assertNothingSent();
    }

    public function test_resending_is_rate_limited(): void
    {
        Notification::fake();
        $this->withTokenFor($this->unverifiedResident());

        foreach (range(1, config('ecocycle.rate_limits.verification')) as $_) {
            $this->postJson('/api/v1/auth/email/verification-notification')->assertOk();
        }

        $this->postJson('/api/v1/auth/email/verification-notification')->assertStatus(429);
    }

    public function test_unverified_users_can_sign_in_but_verified_only_routes_are_closed(): void
    {
        $user = User::factory()->unverified()->withRole(RoleSlug::Resident)->create(['password' => 'GreenCity2026']);

        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'GreenCity2026'])
            ->assertOk()
            ->assertJsonPath('data.user.email_verified', false)
            ->json('data.token');

        $this->withToken($token);
        $this->getJson('/api/v1/auth/user')->assertOk();
        $this->getJson('/api/v1/dashboard')->assertOk();
        $this->getJson('/api/v1/waste-categories')->assertOk();
        $this->getJson('/api/v1/rewards')
            ->assertForbidden()
            ->assertJsonPath('message', 'Your email address is not verified.');
    }
}
