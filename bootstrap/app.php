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
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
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

            return ApiResponse::errorResponse('Please sign in to continue.', 401);
        });

        $exceptions->render(function (ValidationException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse($e->getMessage() ?: 'Please check the highlighted fields.', 422, $e->errors());
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            $message = trim($e->getMessage());
            $safeMessage = ($message === '' || $message === 'This action is unauthorized.')
                ? 'You do not have permission to perform this action.'
                : $message;

            return ApiResponse::errorResponse($safeMessage, 403);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse('Resource not found.', 404);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse('Method not allowed.', 405)
                ->withHeaders($e->getHeaders());
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            return ApiResponse::errorResponse('Too many requests. Please slow down and try again shortly.', 429)
                ->withHeaders($e->getHeaders());
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($shouldRenderApiJson) {
            if (! $shouldRenderApiJson($request)) {
                return null;
            }

            $status = $e->getStatusCode();
            $safeMessage = match (true) {
                $status === 419 => 'Your security session expired. Please refresh the page and try again.',
                $status >= 500 => 'Service is temporarily unavailable. Please try again shortly.',
                default => trim($e->getMessage()) !== '' ? $e->getMessage() : 'Request failed.',
            };

            return ApiResponse::errorResponse($safeMessage, $status)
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
