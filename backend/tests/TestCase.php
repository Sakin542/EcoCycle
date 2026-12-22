<?php

namespace Tests;

use App\Enums\RoleSlug;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Seed roles and permissions after RefreshDatabase migrates. */
    protected bool $seed = true;

    protected string $seeder = RolePermissionSeeder::class;

    protected function userWithRole(RoleSlug $role, array $attributes = []): User
    {
        return User::factory()->withRole($role)->create($attributes);
    }

    /** Authenticates following requests with a real Sanctum token. */
    protected function withTokenFor(User $user): static
    {
        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    /** Clears the resolved user so the next request re-authenticates from its token. */
    protected function forgetAuthenticatedUser(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
