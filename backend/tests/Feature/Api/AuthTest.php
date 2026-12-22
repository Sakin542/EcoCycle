<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Amina Rahman',
            'email' => 'amina@example.com',
            'phone' => '+880 1711-000000',
            'password' => 'GreenCity2026',
            'password_confirmation' => 'GreenCity2026',
        ], $overrides);
    }

    public function test_a_resident_can_register_and_receives_a_token(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', $this->registrationPayload())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'amina@example.com')
            ->assertJsonPath('message', 'Registration successful. Please check your email to verify your address.')
            ->assertJsonPath('data.user.role', 'resident')
            ->assertJsonPath('data.user.phone', '+8801711000000')
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['success', 'message', 'data' => ['user' => ['id', 'name', 'roles', 'permissions'], 'token', 'expires_at'], 'meta']);

        $user = User::where('email', 'amina@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('GreenCity2026', $user->password), 'Password must be stored hashed.');
        $this->assertNotSame('GreenCity2026', $user->getRawOriginal('password'));
        $this->assertTrue($user->hasRole(RoleSlug::Resident));
        $this->assertStringNotContainsString('password', $response->getContent());
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);

        // The returned token works.
        $this->withToken($response->json('data.token'))->getJson('/api/v1/auth/user')->assertOk();
    }

    public function test_registration_cannot_grant_a_privileged_role(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registrationPayload(['role' => 'super_admin']))
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'resident');

        $user = User::where('email', 'amina@example.com')->firstOrFail();
        $this->assertFalse($user->hasRole(RoleSlug::SuperAdmin));
        $this->assertCount(1, $user->roles);
    }

    public function test_registration_validation_errors_use_the_standard_envelope(): void
    {
        $this->postJson('/api/v1/auth/register', ['email' => 'not-an-email', 'password' => 'short', 'password_confirmation' => 'different'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The given data was invalid.')
            ->assertJsonValidationErrors(['name', 'email', 'phone', 'password']);
    }

    public function test_registration_rejects_weak_passwords_and_invalid_phones(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registrationPayload([
            'phone' => '12ab',
            'password' => 'alllowercase1',
            'password_confirmation' => 'alllowercase1',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'password']);
    }

    public function test_registration_rejects_a_duplicate_phone_in_any_format(): void
    {
        User::factory()->create(['phone' => '+8801711000000']);

        $this->postJson('/api/v1/auth/register', $this->registrationPayload(['phone' => '+880 (1711) 000-000']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'An account with this phone number already exists.');
    }

    public function test_registration_rejects_a_duplicate_email_case_insensitively(): void
    {
        User::factory()->create(['email' => 'amina@example.com']);

        $this->postJson('/api/v1/auth/register', $this->registrationPayload(['email' => '  AMINA@example.com ']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'An account with this email already exists.');
    }

    public function test_a_user_can_log_in(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com', 'password' => 'GreenCity2026']);

        $this->postJson('/api/v1/auth/login', ['email' => 'Amina@Example.com', 'password' => 'GreenCity2026'])
            ->assertOk()
            ->assertJsonPath('message', 'Login successful')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.role', 'resident');

        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_remember_me_issues_a_longer_lived_token(): void
    {
        $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com', 'password' => 'GreenCity2026']);

        $short = $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'GreenCity2026']);
        $long = $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'GreenCity2026', 'remember' => true]);

        $this->assertTrue(now()->parse($long->json('data.expires_at'))->gt(now()->parse($short->json('data.expires_at'))));
    }

    public function test_login_with_a_wrong_password_fails_without_revealing_which_field_was_wrong(): void
    {
        $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com', 'password' => 'GreenCity2026']);

        $wrongPassword = $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'nope12345'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');

        $unknownEmail = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'nope12345'])
            ->assertUnprocessable();

        $this->assertSame($wrongPassword->json(), $unknownEmail->json());
    }

    public function test_a_suspended_user_cannot_log_in(): void
    {
        User::factory()->suspended()->withRole(RoleSlug::Resident)->create(['email' => 'amina@example.com', 'password' => 'GreenCity2026']);

        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'GreenCity2026'])
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'wrong-pass1']);
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'wrong-pass1'])
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertHeader('Retry-After');
    }

    public function test_protected_endpoints_reject_missing_or_invalid_tokens(): void
    {
        $this->getJson('/api/v1/auth/user')
            ->assertUnauthorized()
            ->assertExactJson(['success' => false, 'message' => 'Unauthenticated.']);

        $this->withToken('1|not-a-real-token')->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_the_user_endpoint_returns_the_profile_with_roles_and_permissions(): void
    {
        $admin = $this->userWithRole(RoleSlug::Admin);

        $this->withTokenFor($admin)->getJson('/api/v1/auth/user')
            ->assertOk()
            ->assertJsonPath('data.id', $admin->id)
            ->assertJsonPath('message', 'Authenticated user retrieved')
            ->assertJsonPath('data.role', 'admin')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonFragment(['users.manage'])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Logged out successfully');
        $this->assertSame(0, PersonalAccessToken::count());

        $this->forgetAuthenticatedUser();
        $this->withToken($token)->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_refresh_issues_a_new_token_and_revokes_the_old_one(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $old = $user->createToken('laptop', ['*'], now()->addDay())->plainTextToken;

        $new = $this->withToken($old)->postJson('/api/v1/auth/refresh')
            ->assertOk()
            ->json('data.token');

        $this->assertNotSame($old, $new);
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame('laptop', $user->tokens()->first()->name);

        $this->forgetAuthenticatedUser();
        $this->withToken($old)->getJson('/api/v1/auth/user')->assertUnauthorized();
        $this->forgetAuthenticatedUser();
        $this->withToken($new)->getJson('/api/v1/auth/user')->assertOk();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $token = $user->createToken('test', ['*'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_a_suspended_user_holding_a_valid_token_is_blocked(): void
    {
        $user = User::factory()->suspended()->withRole(RoleSlug::Resident)->create();

        $this->withTokenFor($user)->getJson('/api/v1/auth/user')->assertForbidden();
    }
}
