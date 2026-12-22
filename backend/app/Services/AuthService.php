<?php

namespace App\Services;

use App\Enums\RoleSlug;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private readonly EmailService $emails) {}

    /**
     * Creates a Resident account and its first token in one transaction, so a
     * failure never leaves a user without a role. The verification email is
     * sent after the commit; if mail is down the account still exists and the
     * user can ask for a new link.
     *
     * @param  array{name: string, email: string, phone: string, password: string}  $data
     */
    public function register(array $data, ?string $deviceName = null): NewAccessToken
    {
        $token = DB::transaction(function () use ($data, $deviceName) {
            $user = new User([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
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

        $this->emails->sendVerification($token->accessToken->tokenable);

        return $token;
    }

    /**
     * Email verification policy: unverified users may sign in, manage their
     * profile and request a new link; routes marked `verified` stay closed.
     */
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

    /** Revokes every token the user holds, on all devices. Returns how many. */
    public function logoutEverywhere(User $user): int
    {
        return $user->tokens()->delete();
    }

    /**
     * Swaps the current token for a new one with the same lifetime. The old
     * token stops working immediately. Expired tokens cannot be refreshed.
     */
    public function refresh(User $user): NewAccessToken
    {
        $current = $this->currentToken($user);

        $ttl = $current->expires_at
            ? max(1, (int) round($current->created_at->diffInMinutes($current->expires_at)))
            : config('ecocycle.auth.token_ttl');

        return DB::transaction(function () use ($user, $current, $ttl) {
            $current->delete();

            return $this->issueToken($user, $current->name, $ttl);
        });
    }

    /** @return Collection<int, PersonalAccessToken> */
    public function tokens(User $user): Collection
    {
        return $user->tokens()->orderByDesc('last_used_at')->orderByDesc('id')->get();
    }

    public function revokeToken(User $user, int $tokenId): void
    {
        // Scoped to the user's own tokens: another user's id is simply "not found".
        $user->tokens()->whereKey($tokenId)->firstOrFail()->delete();
    }

    /** @param array{name?: string, phone?: string} $data */
    public function updateProfile(User $user, array $data): User
    {
        $user->fill(array_intersect_key($data, array_flip(['name', 'phone'])))->save();

        return $user->refresh()->load('roles.permissions');
    }

    /** Changes the password and signs out every other device. */
    public function changePassword(User $user, string $newPassword): void
    {
        DB::transaction(function () use ($user, $newPassword) {
            $user->forceFill(['password' => $newPassword, 'remember_token' => Str::random(60)])->save();

            $current = $user->currentAccessToken();
            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->id))
                ->delete();
        });
    }

    /** @return bool true if a link was sent, false if the email was already verified */
    public function resendVerification(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            return false;
        }

        if (! $this->emails->sendVerification($user)) {
            throw new ApiException('We could not send the verification email right now. Please try again shortly.', 503);
        }

        return true;
    }

    /**
     * Verifies the email from a signed link (signature checked by middleware).
     * The hash must match the account's current email, so a link stops working
     * if the email changes.
     *
     * @return bool true if newly verified, false if it was already verified
     */
    public function verifyEmail(int $id, string $hash): bool
    {
        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw ApiException::forbidden('This verification link is invalid.');
        }

        if ($user->hasVerifiedEmail()) {
            return false;
        }

        $user->markEmailAsVerified();
        event(new Verified($user));
        $this->emails->sendWelcome($user);

        return true;
    }

    public function sendPasswordResetLink(string $email): void
    {
        $this->emails->sendPasswordResetLink($email);
    }

    /**
     * Resets the password with a token from the reset email. Tokens are stored
     * hashed, expire after 60 minutes and work once. Every existing API token
     * is revoked, so a stolen session cannot outlive the reset.
     *
     * @param  array{email: string, token: string, password: string, password_confirmation: string}  $data
     */
    public function resetPassword(array $data): void
    {
        $status = Password::reset($data, function (User $user, string $password) {
            DB::transaction(function () use ($user, $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                $user->tokens()->delete();
            });

            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            // INVALID_USER and INVALID_TOKEN get the same message, so the
            // endpoint cannot be used to discover registered emails.
            throw ValidationException::withMessages([
                'email' => ['This password reset link is invalid or has expired.'],
            ]);
        }
    }

    private function currentToken(User $user): PersonalAccessToken
    {
        $current = $user->currentAccessToken();

        if (! $current instanceof PersonalAccessToken) {
            throw ApiException::forbidden('Only API tokens can be refreshed.');
        }

        return $current;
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
