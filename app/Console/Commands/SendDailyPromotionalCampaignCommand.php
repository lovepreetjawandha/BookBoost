<?php

namespace App\Console\Commands;

use App\Actions\Campaigns\DispatchDailyPromotionalCampaignAction;
use App\Models\DailyCampaign;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Artisan command that launches the daily promotional email campaign or an isolated test batch.
 */
class SendDailyPromotionalCampaignCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'campaigns:send-daily
                            {--date= : Campaign date YYYY-MM-DD in configured timezone}
                            {--limit= : Optional reader cap}
                            {--test : Run as isolated test batch}
                            {--sync : Dispatch/execute synchronously if requested}';

    /**
     * @var string
     */
    protected $description = 'Dispatch the daily promotional email campaign to eligible newsletter subscribers.';

    /**
     * Execute the console command.
     */
    public function handle(DispatchDailyPromotionalCampaignAction $action): int
    {
        $timezone = (string) config('bookboost.campaigns.timezone', 'UTC');
        $rawDate = $this->option('date');

        if (is_string($rawDate) && trim($rawDate) !== '') {
            $trimmedDate = trim($rawDate);
            $parsed = CarbonImmutable::createFromFormat('Y-m-d', $trimmedDate, $timezone);

            if ($parsed === false || $parsed->format('Y-m-d') !== $trimmedDate) {
                $this->error('Invalid --date format. Expected YYYY-MM-DD.');

                return self::FAILURE;
            }

            $campaignDate = $parsed->toDateString();
        } else {
            $campaignDate = CarbonImmutable::now($timezone)->toDateString();
        }

        $rawLimit = $this->option('limit');
        $limit = null;

        if ($rawLimit !== null && $rawLimit !== '') {
            if (! ctype_digit((string) $rawLimit) || (int) $rawLimit < 1) {
                $this->error('The --limit option must be a positive integer.');

                return self::FAILURE;
            }

            $limit = (int) $rawLimit;
        }

        $runType = $this->option('test')
            ? DailyCampaign::RUN_TYPE_TEST
            : DailyCampaign::RUN_TYPE_DAILY;

        $campaign = $action->execute(
            campaignDate: $campaignDate,
            limit: $limit,
            runType: $runType,
            sync: (bool) $this->option('sync'),
        );

        $this->info(sprintf(
            'Campaign %s (%s, %s) status=%s eligible=%d',
            $campaign->public_token,
            $campaign->run_type,
            $campaignDate,
            $campaign->status,
            $campaign->total_eligible,
        ));

        return self::SUCCESS;
    }
}
