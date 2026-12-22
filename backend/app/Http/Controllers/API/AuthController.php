<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\AuthTokenResource;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $token = $this->auth->register($request->validated(), $request->validated('device_name'));

        return ApiResponse::success(
            new AuthTokenResource($token),
            'Registration successful. Please check your email to verify your address.',
            201,
        );
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $token = $this->auth->login(
            $request->validated('email'),
            $request->validated('password'),
            $request->boolean('remember'),
            $request->validated('device_name'),
        );

        return ApiResponse::success(new AuthTokenResource($token), 'Login successful');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user());

        return ApiResponse::success(null, 'Logged out successfully');
    }

    public function logoutEverywhere(Request $request): JsonResponse
    {
        $count = $this->auth->logoutEverywhere($request->user());

        return ApiResponse::success(['revoked_tokens' => $count], 'Logged out of all devices');
    }

    public function user(Request $request): JsonResponse
    {
        $user = $request->user()->load('roles.permissions');

        return ApiResponse::success((new UserResource($user))->withPermissions(), 'Authenticated user retrieved');
    }

    public function refresh(Request $request): JsonResponse
    {
        $token = $this->auth->refresh($request->user());

        return ApiResponse::success(new AuthTokenResource($token), 'Token refreshed successfully');
    }
}
