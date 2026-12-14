<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\HandleStripeWebhookAction;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use UnexpectedValueException;

/**
 * Handles signed Stripe webhook callbacks for asynchronous payment reconciliation.
 */
class StripeWebhookController extends Controller
{
    /**
     * Verify Stripe-Signature header and process payment_intent lifecycle events.
     */
    public function __invoke(Request $request, HandleStripeWebhookAction $handleWebhook): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = (string) $request->header('Stripe-Signature', '');

        try {
            $handleWebhook->execute($payload, $sigHeader);
        } catch (UnexpectedValueException|SignatureVerificationException) {
            return ApiResponse::errorResponse('Invalid Stripe webhook payload or signature.', 400);
        }

        return ApiResponse::successResponse([
            'received' => true,
        ]);
    }
}
