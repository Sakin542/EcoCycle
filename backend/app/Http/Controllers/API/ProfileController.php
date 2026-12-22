<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdatePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserProfileResource;
use App\Http\Responses\ApiResponse;
use App\Services\ProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own profile, image and password. */
class ProfileController extends Controller
{
    public function __construct(private readonly ProfileService $profiles) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load(['roles.permissions', 'addresses']);

        return ApiResponse::success(new UserProfileResource($user), 'Profile retrieved successfully');
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $this->profiles->update(
            $request->user(),
            $request->safe()->only(['name', 'phone']),
            $request->file('profile_image'),
            $request->boolean('remove_profile_image'),
        );

        return ApiResponse::success(new UserProfileResource($user), 'Profile updated successfully');
    }

    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $this->profiles->changePassword($request->user(), $request->validated('new_password'));

        return ApiResponse::success(null, 'Password changed. Other devices have been signed out.');
    }
}
