<?php

use App\Enums\ErrorCode;
use App\Exceptions\DomainException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Build a standardized error JSON response.
 *
 * @param  array<string, mixed>  $details
 */
$buildErrorResponse = function (
    ErrorCode $errorCode,
    string $message,
    array $details,
    string $requestId
): JsonResponse {
    $response = [
        'success' => false,
        'error' => [
            'code' => $errorCode->value,
            'message' => $message,
        ],
        'request_id' => $requestId,
    ];

    if (! empty($details)) {
        $response['error']['details'] = $details;
    }

    return response()
        ->json($response, $errorCode->httpStatus())
        ->header('X-Request-ID', $requestId);
};

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        \App\Console\Commands\VerifyConsistencyCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        // API middleware configuration
        // CRITICAL ORDER: RequestId → ForceJson → TestAuth
        // Note: Idempotency is applied per-route AFTER auth:sanctum (needs user_id)
        $middleware->api(prepend: [
            \App\Http\Middleware\RequestIdMiddleware::class,
            \App\Http\Middleware\ForceJsonResponseMiddleware::class,
            \App\Http\Middleware\TestAuthMiddleware::class,
        ]);

        // Register throttle middleware aliases for rate limiting
        // Idempotency middleware is applied per-route after auth:sanctum
        $middleware->alias([
            'throttle.reserve' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':reserve',
            'throttle.cancel' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':cancel',
            'throttle.read' => \Illuminate\Routing\Middleware\ThrottleRequests::class.':read',
            'idempotency' => \App\Http\Middleware\IdempotencyMiddleware::class,
        ]);

        // CRITICAL: Set middleware priority to ensure idempotency runs BEFORE throttle
        // This ensures cached replays don't consume rate limit quota
        $middleware->priority([
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\IdempotencyMiddleware::class, // Idempotency BEFORE Throttle
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($buildErrorResponse) {
        // Render all exceptions as JSON for API requests
        $exceptions->render(function (Throwable $e, Request $request) use ($buildErrorResponse): ?JsonResponse {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            // CRITICAL: Always get request_id (with fallback UUID if middleware didn't run)
            $requestId = $request->attributes->get('request_id') ?? Str::uuid()->toString();

            // Handle domain exceptions
            if ($e instanceof DomainException) {
                return $buildErrorResponse(
                    $e->getErrorCode(),
                    $e->getMessage(),
                    $e->getDetails(),
                    $requestId
                );
            }

            // Handle validation exceptions
            if ($e instanceof ValidationException) {
                return $buildErrorResponse(
                    ErrorCode::VALIDATION_ERROR,
                    $e->getMessage(),
                    ['errors' => $e->errors()],
                    $requestId
                );
            }

            // Handle authentication exceptions
            if ($e instanceof AuthenticationException) {
                return $buildErrorResponse(
                    ErrorCode::UNAUTHORIZED,
                    ErrorCode::UNAUTHORIZED->defaultMessage(),
                    [],
                    $requestId
                );
            }

            // Handle rate limiting
            if ($e instanceof TooManyRequestsHttpException) {
                $retryAfter = $e->getHeaders()['Retry-After'] ?? 60;

                $response = [
                    'success' => false,
                    'error' => [
                        'code' => ErrorCode::RATE_LIMITED->value,
                        'message' => ErrorCode::RATE_LIMITED->defaultMessage(),
                        'details' => [
                            'retry_after_seconds' => (int) $retryAfter,
                        ],
                    ],
                    'request_id' => $requestId,
                ];

                return response()
                    ->json($response, 429)
                    ->header('X-Request-ID', $requestId)
                    ->header('Retry-After', $retryAfter);
            }

            // Handle 404 Not Found
            if ($e instanceof NotFoundHttpException) {
                return $buildErrorResponse(
                    ErrorCode::EVENT_NOT_FOUND,
                    'Resource not found',
                    [],
                    $requestId
                );
            }

            // Handle other HTTP exceptions
            if ($e instanceof HttpException) {
                $errorCode = match ($e->getStatusCode()) {
                    403 => ErrorCode::FORBIDDEN,
                    404 => ErrorCode::EVENT_NOT_FOUND,
                    422 => ErrorCode::VALIDATION_ERROR,
                    429 => ErrorCode::RATE_LIMITED,
                    503 => ErrorCode::SERVICE_UNHEALTHY,
                    default => ErrorCode::INTERNAL_ERROR,
                };

                return $buildErrorResponse(
                    $errorCode,
                    $e->getMessage() ?: $errorCode->defaultMessage(),
                    [],
                    $requestId
                );
            }

            // Handle all other exceptions as internal errors
            $details = [];
            if (config('app.debug')) {
                $details['exception'] = get_class($e);
                $details['trace'] = $e->getTraceAsString();
            }

            return $buildErrorResponse(
                ErrorCode::INTERNAL_ERROR,
                config('app.debug') ? $e->getMessage() : ErrorCode::INTERNAL_ERROR->defaultMessage(),
                $details,
                $requestId
            );
        });
    })->create();
