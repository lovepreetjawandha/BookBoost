<?php

namespace App\Services\Contracts;

use Stripe\Exception\SignatureVerificationException;

/**
 * Payment gateway abstraction for test-mode PaymentIntent creation, status retrieval, and webhook verification.
 */
interface PaymentGatewayInterface
{
    /**
     * Create a payment intent for the given integer amount in cents and return id/client_secret metadata.
     *
     * @param  array<string, string>  $metadata
     * @return array{id: string, client_secret: string, status: string}
     */
    public function createPaymentIntent(int $amountCents, string $currency, array $metadata): array;

    /**
     * Retrieve the authoritative current status of a PaymentIntent from the payment provider.
     */
    public function retrievePaymentIntentStatus(string $intentId): string;

    /**
     * Cancel an uncaptured PaymentIntent with the payment provider.
     */
    public function cancelPaymentIntent(string $intentId): void;

    /**
     * Verify the webhook signature and construct the parsed event object.
     *
     * @throws \UnexpectedValueException
     * @throws SignatureVerificationException
     */
    public function constructWebhookEvent(string $payload, string $sigHeader): object;
}
