<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\NewAccessToken;

/**
 * The user plus a freshly issued Bearer token. The plain-text token exists
 * only in this response; the database stores a SHA-256 hash of it.
 *
 * @property NewAccessToken $resource
 */
class AuthTokenResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $token = $this->resource->accessToken;

        return [
            'user' => (new UserResource($token->tokenable->loadMissing('roles.permissions')))
                ->withPermissions()
                ->resolve($request),
            'token' => $this->resource->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at?->toIso8601String(),
        ];
    }
}
