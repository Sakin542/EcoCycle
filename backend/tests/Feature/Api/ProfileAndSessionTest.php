<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProfileAndSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_update_their_own_name_and_phone_but_not_email_or_role(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['email' => 'amina@example.com']);

        $this->withTokenFor($user)->patchJson('/api/v1/auth/user', [
            'name' => 'Amina R.', 'phone' => '+880 1811 222333', 'email' => 'evil@example.com', 'roles' => ['admin'],
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Amina R.')
            ->assertJsonPath('data.phone', '+8801811222333')
            ->assertJsonPath('data.email', 'amina@example.com')
            ->assertJsonPath('data.role', 'resident');
    }

    public function test_changing_the_password_requires_the_current_one_and_signs_out_other_devices(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident, ['password' => 'OldPassword1']);
        $phone = $user->createToken('phone')->plainTextToken;
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->withToken($laptop)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong', 'password' => 'NewPassword2', 'password_confirmation' => 'NewPassword2',
        ])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Your current password is incorrect.');

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'OldPassword1', 'password' => 'NewPassword2', 'password_confirmation' => 'NewPassword2',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPassword2', $user->fresh()->password));
        $this->assertSame(['laptop'], $user->tokens()->pluck('name')->all());

        $this->forgetAuthenticatedUser();
        $this->withToken($phone)->getJson('/api/v1/auth/user')->assertUnauthorized();
    }

    public function test_users_can_list_and_revoke_their_own_sessions_only(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $other = $this->userWithRole(RoleSlug::Resident);
        $otherToken = $other->createToken('theirs');
        $phone = $user->createToken('phone');
        $laptop = $user->createToken('laptop')->plainTextToken;

        $sessions = $this->withToken($laptop)->getJson('/api/v1/auth/tokens')->assertOk()->json('data');
        $this->assertCount(2, $sessions);
        $this->assertSame([true], collect($sessions)->where('name', 'laptop')->pluck('current')->all());
        $this->assertStringNotContainsString($phone->plainTextToken, json_encode($sessions));

        $this->deleteJson("/api/v1/auth/tokens/{$otherToken->accessToken->id}")->assertNotFound();
        $this->deleteJson("/api/v1/auth/tokens/{$phone->accessToken->id}")->assertOk();
        $this->assertSame(['laptop'], $user->tokens()->pluck('name')->all());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = $this->userWithRole(RoleSlug::Resident);
        $user->createToken('phone');
        $token = $user->createToken('laptop')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout-all')
            ->assertOk()
            ->assertJsonPath('data.revoked_tokens', 2);

        $this->assertSame(0, $user->tokens()->count());
    }
}
