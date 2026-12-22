<?php

namespace Tests\Feature\Api;

use App\Enums\RoleSlug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sessions (tokens). Profile and password tests live in ProfileTest. */
class ProfileAndSessionTest extends TestCase
{
    use RefreshDatabase;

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
