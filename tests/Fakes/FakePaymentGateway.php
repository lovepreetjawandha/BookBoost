<?php

namespace Tests\Fakes;

use App\Services\Contracts\PaymentGatewayInterface;
use Illuminate\Support\Str;
use JsonException;
use Stripe\Exception\SignatureVerificationException;
use UnexpectedValueException;

/**
 * Deterministic in-memory payment gateway fake for Pest feature and security tests.
 */
class FakePaymentGateway implements PaymentGatewayInterface
{
    /** @var array<string, string> */
    private array $intentStatuses = [];

    private string $defaultStatus = 'succeeded';

    private bool $shouldFailSignature = false;

    /** @var list<array{id: string, amount_cents: int, currency: string, metadata: array<string, string>}> */
    private array $createdIntents = [];

    /** @var list<string> */
    private array $cancelledIntents = [];

    public function setIntentStatus(string $intentId, string $status): self
    {
        $this->intentStatuses[$intentId] = $status;

        return $this;
    }

    public function setDefaultStatus(string $status): self
    {
        $this->defaultStatus = $status;

        return $this;
    }

    public function failSignatureVerification(bool $fail = true): self
    {
        $this->shouldFailSignature = $fail;

        return $this;
    }

    /**
     * @return list<array{id: string, amount_cents: int, currency: string, metadata: array<string, string>}>
     */
    public function getCreatedIntents(): array
    {
        return $this->createdIntents;
    }

    /**
     * @return list<string>
     */
    public function getCancelledIntents(): array
    {
        return $this->cancelledIntents;
    }

    /**
     * @param  array<string, string>  $metadata
     * @return array{id: string, client_secret: string, status: string}
     */
    public function createPaymentIntent(int $amountCents, string $currency, array $metadata): array
    {
        $intentId = 'pi_fake_'.str_replace('-', '', (string) Str::uuid());

        $this->createdIntents[] = [
            'id' => $intentId,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'metadata' => $metadata,
        ];

        $this->intentStatuses[$intentId] ??= $this->defaultStatus;

        return [
            'id' => $intentId,
            'client_secret' => $intentId.'_secret_fake',
            'status' => 'requires_payment_method',
        ];
    }

    public function retrievePaymentIntentStatus(string $intentId): string
    {
        return $this->intentStatuses[$intentId] ?? $this->defaultStatus;
    }

    public function cancelPaymentIntent(string $intentId): void
    {
        $this->cancelledIntents[] = $intentId;
        $this->setIntentStatus($intentId, 'canceled');
    }

    /**
     * @throws UnexpectedValueException
     * @throws SignatureVerificationException
     */
    public function constructWebhookEvent(string $payload, string $sigHeader): object
    {
        if ($this->shouldFailSignature || $sigHeader === '' || $sigHeader === 'invalid') {
            throw SignatureVerificationException::factory(
                'Unable to verify webhook signature.',
                $payload,
                $sigHeader
            );
        }

        try {
            $decoded = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('Invalid JSON payload.', 0, $e);
        }

        if (! is_object($decoded)) {
            throw new UnexpectedValueException('Webhook payload must decode to an object.');
        }

        return $decoded;
    }
}
