<?php

namespace App\Services;

use App\Services\Contracts\PaymentGatewayInterface;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * Stripe SDK implementation of PaymentGatewayInterface using test/live credentials from services config.
 */
class StripePaymentService implements PaymentGatewayInterface
{
    private ?StripeClient $client = null;

    /**
     * Create a Stripe PaymentIntent using server-computed amount in cents.
     *
     * @param  array<string, string>  $metadata
     * @return array{id: string, client_secret: string, status: string}
     */
    public function createPaymentIntent(int $amountCents, string $currency, array $metadata): array
    {
        $intent = $this->client()->paymentIntents->create([
            'amount' => $amountCents,
            'currency' => $currency,
            'metadata' => $metadata,
            'automatic_payment_methods' => [
                'enabled' => true,
            ],
        ]);

        return [
            'id' => (string) $intent->id,
            'client_secret' => (string) $intent->client_secret,
            'status' => (string) $intent->status,
        ];
    }

    /**
     * Retrieve the authoritative status of an existing Stripe PaymentIntent.
     */
    public function retrievePaymentIntentStatus(string $intentId): string
    {
        $intent = $this->client()->paymentIntents->retrieve($intentId);

        return (string) $intent->status;
    }

    /**
     * Verify Stripe webhook signature header and parse the event payload.
     */
    public function constructWebhookEvent(string $payload, string $sigHeader): object
    {
        return Webhook::constructEvent(
            $payload,
            $sigHeader,
            (string) config('services.stripe.webhook_secret')
        );
    }

    private function client(): StripeClient
    {
        return $this->client ??= new StripeClient((string) config('services.stripe.secret'));
    }
}
