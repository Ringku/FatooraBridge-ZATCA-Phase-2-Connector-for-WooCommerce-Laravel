<?php

namespace App\Support\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every failure on the app and public APIs in the standard error envelope.
 * Internal details never leave the server; they are logged with the request id instead.
 */
final class RenderApiExceptions
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => self::isApiRequest($request) || $request->expectsJson()
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! self::isApiRequest($request)) {
                return null;
            }

            return match (true) {
                $e instanceof ApiException => ApiResponse::error($e->errorCode, $e->getMessage(), $e->status, $e->details, $e->headers),
                $e instanceof ValidationException => ApiResponse::error('VALIDATION_FAILED', 'The given data was invalid.', 422, self::validationDetails($e)),
                $e instanceof AuthenticationException => ApiResponse::error('UNAUTHENTICATED', 'Authentication is required.', 401),
                $e instanceof AuthorizationException,
                $e instanceof UnauthorizedException,
                $e instanceof AccessDeniedHttpException => ApiResponse::error('FORBIDDEN', 'You are not allowed to perform this action.', 403),
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404),
                $e instanceof ThrottleRequestsException => ApiResponse::error('RATE_LIMITED', 'Too many requests. Retry later.', 429, [], $e->getHeaders()),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => ApiResponse::error('HTTP_'.$e->getStatusCode(), 'The request could not be processed.', $e->getStatusCode(), [], $e->getHeaders()),
                default => ApiResponse::error('INTERNAL_ERROR', 'An unexpected error occurred. Quote the request_id when contacting support.', 500),
            };
        });
    }

    private static function isApiRequest(Request $request): bool
    {
        return $request->is('api/*', 'app/*');
    }

    /** @return array<int, array<string, string>> */
    private static function validationDetails(ValidationException $e): array
    {
        $details = [];
        foreach ($e->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $details[] = ['field' => $field, 'message' => $message, 'severity' => 'error'];
            }
        }

        return $details;
    }
}
