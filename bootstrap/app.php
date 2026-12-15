<?php

use App\Exceptions\BrevoDeliveryException;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->prepend(SecurityHeadersMiddleware::class);
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $shouldRenderApiJson = fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($shouldRenderApiJson);

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Unauthenticated.', 401);
        });

        $exceptions->render(function (ValidationException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage(), 422, $e->errors());
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Forbidden.', 403);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Resource not found.', 404);
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Too Many Attempts.', 429)
                ->withHeaders($e->getHeaders());
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Request failed.', $e->getStatusCode())
                ->withHeaders($e->getHeaders());
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($shouldRenderApiJson) {
            if (
                ! $shouldRenderApiJson($request)
                || $e instanceof BrevoDeliveryException
                || $e instanceof HttpResponseException
            ) {
                return null;
            }

            return ApiResponse::errorResponse(
                config('app.debug') ? ($e->getMessage() ?: 'Internal server error.') : 'Internal server error.',
                500
            );
        });
    })->create();
