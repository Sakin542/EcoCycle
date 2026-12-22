<?php

namespace App\Services;

use App\Enums\RoleSlug;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    /**
     * Creates a Resident account and its first token in one transaction,
     * so a failure never leaves a user without a role.
     *
     * @param  array{name: string, email: string, password: string, phone?: string|null}  $data
     */
    public function register(array $data, ?string $deviceName = null): NewAccessToken
    {
        return DB::transaction(function () use ($data, $deviceName) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);
            $user->status = UserStatus::Active;
            $user->last_login_at = now();
            $user->save();

            $user->roles()->attach(
                Role::where('slug', RoleSlug::default()->value)->firstOrFail(),
                ['assigned_at' => now()],
            );

            return $this->issueToken($user, $deviceName, config('ecocycle.auth.token_ttl'));
        });
    }

    public function login(string $email, string $password, bool $remember = false, ?string $deviceName = null): NewAccessToken
    {
        $user = User::where('email', $email)->first();

        // Hash even when the user is missing, so response time does not reveal which emails exist.
        $valid = Hash::check($password, $user?->password ?? '$2y$12$'.str_repeat('a', 53));

        if (! $user || ! $valid) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        if (! $user->isActive()) {
            throw ApiException::forbidden('This account has been suspended. Please contact support.');
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $ttl = $remember ? config('ecocycle.auth.remember_token_ttl') : config('ecocycle.auth.token_ttl');

        return $this->issueToken($user, $deviceName, $ttl);
    }

    /** Revokes only the token used for this request; other devices stay signed in. */
    public function logout(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    /**
     * Swaps the current token for a new one with the same lifetime. The old
     * token stops working immediately. Expired tokens cannot be refreshed.
     */
    public function refresh(User $user): NewAccessToken
    {
        $current = $user->currentAccessToken();

        if (! $current instanceof PersonalAccessToken) {
            throw ApiException::forbidden('Only API tokens can be refreshed.');
        }

        $ttl = $current->expires_at
            ? max(1, (int) round($current->created_at->diffInMinutes($current->expires_at)))
            : config('ecocycle.auth.token_ttl');

        return DB::transaction(function () use ($user, $current, $ttl) {
            $current->delete();

            return $this->issueToken($user, $current->name, $ttl);
        });
    }

    private function issueToken(User $user, ?string $deviceName, int $ttlMinutes): NewAccessToken
    {
        return $user->createToken(
            $deviceName ?: 'api',
            ['*'],
            now()->addMinutes($ttlMinutes),
        );
    }
}
