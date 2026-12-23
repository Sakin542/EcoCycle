<?php

namespace App\Exceptions;

use App\Http\Responses\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns any exception raised under /api into the standard error envelope.
 * Internal details (SQL, stack traces, file paths) are never sent; with
 * APP_DEBUG=true the exception message is added under "debug" for local work.
 */
final class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null; // Let Laravel handle web routes normally.
        }

        $response = match (true) {
            $e instanceof ValidationException => ApiResponse::error(
                'The given data was invalid.', 422, $e->errors()
            ),
            $e instanceof AuthenticationException => ApiResponse::error('Unauthenticated.', 401),
            // Policies may deny as 404 (Response::denyAsNotFound) so ids can't be probed.
            $e instanceof AuthorizationException && $e->status() === 404 => ApiResponse::error('The requested resource was not found.', 404),
            // Laravel converts AuthorizationException to AccessDeniedHttpException before rendering.
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => ApiResponse::error(
                $this->forbiddenMessage($e), 403
            ),
            $e instanceof ConfirmationRequiredException => ApiResponse::error($e->getMessage(), 409)
                ->setData(['success' => false, 'message' => $e->getMessage(), 'requires_confirmation' => true, 'details' => $e->details]),
            $e instanceof ApiException => ApiResponse::error($e->getMessage(), $e->status()),
            $e instanceof ModelNotFoundException => ApiResponse::error('The requested resource was not found.', 404),
            $e instanceof ThrottleRequestsException => ApiResponse::error(
                'Too many requests. Please slow down and try again shortly.', 429
            )->withHeaders($e->getHeaders()),
            $e instanceof NotFoundHttpException => ApiResponse::error('The requested resource was not found.', 404),
            $e instanceof HttpExceptionInterface => ApiResponse::error(
                $this->httpMessage($e), $e->getStatusCode()
            )->withHeaders($e->getHeaders()),
            default => null,
        };

        if ($response !== null) {
            return $response;
        }

        // Already logged by Laravel's reporter before rendering.
        $body = ApiResponse::error('An unexpected server error occurred.', 500);

        if (config('app.debug')) {
            $data = $body->getData(true);
            $data['debug'] = ['exception' => $e::class, 'message' => $e->getMessage()];
            $body->setData($data);
        }

        return $body;
    }

    /**
     * Policies and the `verified` middleware give specific, safe reasons
     * ("Your email address is not verified."); keep those, but replace
     * Laravel's generic default with ours.
     */
    private function forbiddenMessage(Throwable $e): string
    {
        $message = $e->getMessage();

        return $message === '' || $message === 'This action is unauthorized.'
            ? 'You are not allowed to perform this action.'
            : $message;
    }

    private function httpMessage(HttpExceptionInterface $e): string
    {
        $message = $e instanceof Throwable ? $e->getMessage() : '';

        if ($e->getStatusCode() === 404) {
            return 'The requested resource was not found.';
        }

        return $message !== '' && $message !== 'This action is unauthorized.' ? $message : match ($e->getStatusCode()) {
            403 => 'You are not allowed to perform this action.',
            405 => 'This HTTP method is not supported for this endpoint.',
            503 => 'The service is temporarily unavailable.',
            default => 'The request could not be completed.',
        };
    }
}
