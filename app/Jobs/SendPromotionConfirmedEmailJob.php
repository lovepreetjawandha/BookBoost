<?php

namespace App\Jobs;

use App\Models\PromotionOrder;
use App\Services\BrevoMailerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job that delivers a Brevo promotion confirmation receipt after order payment commits.
 */
class SendPromotionConfirmedEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $orderId) {}

    /**
     * Deliver the promotion receipt email unless running locally/in tests with a placeholder key.
     */
    public function handle(BrevoMailerService $mailer): void
    {
        $apiKey = trim((string) config('services.brevo.api_key'));
        if (app()->environment(['local', 'testing']) && ($apiKey === '' || $apiKey === 'test_brevo_key')) {
            return;
        }

        $order = PromotionOrder::with(['user', 'book', 'plan'])->find($this->orderId);

        if (! $order || $order->status !== PromotionOrder::STATUS_PAID) {
            return;
        }

        $mailer->sendPromotionReceipt($order);
    }
}
