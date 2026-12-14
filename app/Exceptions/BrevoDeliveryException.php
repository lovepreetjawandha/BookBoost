<?php

namespace App\Exceptions;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Raised when outbound transactional email delivery via Brevo fails or is misconfigured.
 */
class BrevoDeliveryException extends RuntimeException
{
    /**
     * Render the delivery failure as a 502 Bad Gateway API JSON envelope.
     */
    public function render(Request $request): ?JsonResponse
    {
        if (! ($request->is('api/*') || $request->expectsJson())) {
            return null;
        }

        return ApiResponse::errorResponse(
            $this->getMessage() ?: 'Email delivery provider failed.',
            502
        );
    }
}
