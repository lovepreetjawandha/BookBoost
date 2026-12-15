<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies defensive HTTP security headers to all responses.
 */
class SecurityHeadersMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy());

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        $isDev = app()->environment(['local', 'testing']);

        $viteHttpOrigins = $isDev ? ' http://127.0.0.1:5173 http://localhost:5173' : '';
        $viteWsOrigins = $isDev ? ' ws://127.0.0.1:5173 ws://localhost:5173' : '';
        $devScriptUnsafeInline = $isDev ? " 'unsafe-inline'" : '';

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' https://js.stripe.com{$devScriptUnsafeInline}{$viteHttpOrigins}",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://fonts.bunny.net{$viteHttpOrigins}",
            "font-src 'self' https://fonts.gstatic.com https://fonts.bunny.net data:",
            "img-src 'self' data: blob:",
            'frame-src https://js.stripe.com https://hooks.stripe.com',
            "connect-src 'self' https://api.stripe.com{$viteHttpOrigins}{$viteWsOrigins}",
        ]);
    }
}
