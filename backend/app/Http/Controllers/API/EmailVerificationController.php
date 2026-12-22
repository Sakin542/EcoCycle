<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    /** Sends (or re-sends) the verification email to the signed-in user. */
    public function send(Request $request): JsonResponse
    {
        $sent = $this->auth->resendVerification($request->user());

        return ApiResponse::success(
            ['email_verified' => ! $sent],
            $sent ? 'Verification link sent. Please check your inbox.' : 'Your email address is already verified.',
        );
    }

    /**
     * Opened from the email link (via the React /verify-email page). The
     * `signed:relative` middleware rejects tampered or expired links with 403.
     */
    public function verify(int $id, string $hash): JsonResponse
    {
        $verified = $this->auth->verifyEmail($id, $hash);

        return ApiResponse::success(
            ['email_verified' => true],
            $verified ? 'Email verified successfully. Welcome to EcoCycle!' : 'Your email address is already verified.',
        );
    }
}
