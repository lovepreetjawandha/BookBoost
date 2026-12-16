<?php

namespace App\Jobs;

use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\User;
use App\Services\BrevoMailerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Emails all BookBoost administrators a post-run campaign summary via Brevo on the default queue.
 */
class SendAdminCampaignSummaryNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 60];

    public int $timeout = 30;

    public function __construct(public readonly int $campaignId)
    {
        $this->onQueue('default');
    }

    /**
     * Send campaign summary emails to all admin accounts unless using local/testing placeholder credentials.
     */
    public function handle(BrevoMailerService $mailer): void
    {
        $apiKey = trim((string) config('services.brevo.api_key'));
        if (app()->environment(['local', 'testing']) && ($apiKey === '' || $apiKey === 'test_brevo_key')) {
            return;
        }

        $campaign = DailyCampaign::query()->find($this->campaignId);
        if (! $campaign) {
            return;
        }

        $admins = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->orderBy('id')
            ->get();

        if ($admins->isEmpty()) {
            return;
        }

        $ignoredCount = DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id)
            ->where('status', DailyCampaignDelivery::STATUS_SENT)
            ->whereNull('opened_at')
            ->whereNull('clicked_at')
            ->whereNull('unsubscribed_at')
            ->count();

        $analyticsSummary = [
            'ignored_count' => $ignoredCount,
        ];

        foreach ($admins as $admin) {
            $email = trim((string) $admin->email);
            if ($email === '') {
                continue;
            }

            $mailer->sendAdminCampaignSummary(
                toEmail: $email,
                toName: trim((string) $admin->name) !== '' ? (string) $admin->name : 'Admin',
                campaign: $campaign,
                analyticsSummary: $analyticsSummary,
            );
        }
    }
}
