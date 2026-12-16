<?php

namespace App\Services;

use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Models\NewsletterSubscriber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes bounded SQL-aggregated campaign KPIs, daily time-series, delivery funnel stages,
 * and subscriber pool health metrics for the Admin BI Analytics dashboard and CSV summary export.
 */
class CampaignAnalyticsService
{
    /**
     * Build the full analytics payload for the given filter slicers.
     *
     * @param  array{from?: mixed, to?: mixed, campaign_token?: mixed, run_type?: mixed}  $rawFilters
     * @return array{
     *     filters: array{from: ?string, to: ?string, campaign_token: ?string, run_type: string},
     *     kpis: array<string, int|float>,
     *     daily_series: list<array<string, int|string>>,
     *     pipeline: array<string, int>,
     *     subscriber_health: array<string, int>
     * }
     */
    public function buildAnalytics(array $rawFilters = []): array
    {
        $filters = $this->normalizeFilters($rawFilters);
        $rows = $this->queryCampaignSummaryRows($filters);

        $totals = [
            'total_campaigns' => $rows->count(),
            'total_eligible' => 0,
            'pending_count' => 0,
            'sent_count' => 0,
            'failed_count' => 0,
            'opened_count' => 0,
            'clicked_count' => 0,
            'proceeded_count' => 0,
            'ignored_count' => 0,
            'unsubscribed_count' => 0,
            'bounced_count' => 0,
        ];

        $dailySeries = [];

        foreach ($rows as $row) {
            $metrics = $this->extractCampaignMetrics($row);

            $totals['total_eligible'] += $metrics['total_eligible'];
            $totals['pending_count'] += $metrics['pending'];
            $totals['sent_count'] += $metrics['sent'];
            $totals['failed_count'] += $metrics['failed'];
            $totals['opened_count'] += $metrics['opened'];
            $totals['clicked_count'] += $metrics['clicked'];
            $totals['proceeded_count'] += $metrics['proceeded'];
            $totals['ignored_count'] += $metrics['ignored'];
            $totals['unsubscribed_count'] += $metrics['unsubscribed'];
            $totals['bounced_count'] += $metrics['bounced'];

            $dailySeries[] = [
                'date' => $this->normalizeDateValue($row->campaign_date),
                'campaign_token' => (string) $row->public_token,
                'run_type' => (string) $row->run_type,
                'status' => (string) $row->status,
                'subject' => (string) $row->subject,
                'total_eligible' => $metrics['total_eligible'],
                'pending' => $metrics['pending'],
                'sent' => $metrics['sent'],
                'failed' => $metrics['failed'],
                'opened' => $metrics['opened'],
                'clicked' => $metrics['clicked'],
                'proceeded' => $metrics['proceeded'],
                'ignored' => $metrics['ignored'],
                'unsubscribed' => $metrics['unsubscribed'],
                'bounced' => $metrics['bounced'],
            ];
        }

        $eligible = $totals['total_eligible'];
        $sent = $totals['sent_count'];

        $kpis = array_merge($totals, [
            'delivery_rate' => $this->percentage($sent, $eligible),
            'open_rate' => $this->percentage($totals['opened_count'], $sent),
            'click_rate' => $this->percentage($totals['clicked_count'], $sent),
            'proceed_rate' => $this->percentage($totals['proceeded_count'], $sent),
            'ignored_rate' => $this->percentage($totals['ignored_count'], $sent),
            'unsubscribe_rate' => $this->percentage($totals['unsubscribed_count'], $sent),
            'bounce_rate' => $this->percentage($totals['bounced_count'], $eligible),
        ]);

        $pipeline = [
            'eligible' => $eligible,
            'queued_pending' => $totals['pending_count'],
            'sent' => $sent,
            'opened' => $totals['opened_count'],
            'interested' => $totals['clicked_count'],
            'proceeded' => $totals['proceeded_count'],
            'failed' => $totals['failed_count'],
            'ignored' => $totals['ignored_count'],
            'unsubscribed' => $totals['unsubscribed_count'],
            'bounced' => $totals['bounced_count'],
        ];

        return [
            'filters' => $filters,
            'kpis' => $kpis,
            'daily_series' => $dailySeries,
            'pipeline' => $pipeline,
            'subscriber_health' => $this->querySubscriberHealth(),
        ];
    }

    /**
     * Return summary rows with computed rates for CSV export, bounded to O(1) SQL queries.
     *
     * @param  array{from?: mixed, to?: mixed, campaign_token?: mixed, run_type?: mixed}  $rawFilters
     * @return list<array<string, int|float|string>>
     */
    public function buildExportSummaryRows(array $rawFilters = []): array
    {
        $filters = $this->normalizeFilters($rawFilters);
        $rows = $this->queryCampaignSummaryRows($filters);

        $exportRows = [];

        foreach ($rows as $row) {
            $metrics = $this->extractCampaignMetrics($row);
            $eligible = $metrics['total_eligible'];
            $sent = $metrics['sent'];

            $exportRows[] = [
                'date' => $this->normalizeDateValue($row->campaign_date),
                'campaign_token' => (string) $row->public_token,
                'run_type' => (string) $row->run_type,
                'status' => (string) $row->status,
                'subject' => (string) $row->subject,
                'total_eligible' => $eligible,
                'pending' => $metrics['pending'],
                'sent' => $sent,
                'failed' => $metrics['failed'],
                'opened' => $metrics['opened'],
                'clicked' => $metrics['clicked'],
                'proceeded' => $metrics['proceeded'],
                'ignored' => $metrics['ignored'],
                'unsubscribed' => $metrics['unsubscribed'],
                'bounced' => $metrics['bounced'],
                'delivery_rate' => $this->percentage($sent, $eligible),
                'open_rate' => $this->percentage($metrics['opened'], $sent),
                'click_rate' => $this->percentage($metrics['clicked'], $sent),
                'proceed_rate' => $this->percentage($metrics['proceeded'], $sent),
            ];
        }

        return $exportRows;
    }

    /**
     * @param  array{from?: mixed, to?: mixed, campaign_token?: mixed, run_type?: mixed}  $rawFilters
     * @return array{from: ?string, to: ?string, campaign_token: ?string, run_type: string}
     */
    public function normalizeFilters(array $rawFilters): array
    {
        $from = $this->parseDate($rawFilters['from'] ?? null);
        $to = $this->parseDate($rawFilters['to'] ?? null);

        $rawToken = $rawFilters['campaign_token'] ?? null;
        $campaignToken = is_string($rawToken) && trim($rawToken) !== '' ? trim($rawToken) : null;

        $rawRunType = $rawFilters['run_type'] ?? 'all';
        $runType = in_array($rawRunType, [DailyCampaign::RUN_TYPE_DAILY, DailyCampaign::RUN_TYPE_TEST], true)
            ? $rawRunType
            : 'all';

        return [
            'from' => $from,
            'to' => $to,
            'campaign_token' => $campaignToken,
            'run_type' => $runType,
        ];
    }

    /**
     * @param  array{from: ?string, to: ?string, campaign_token: ?string, run_type: string}  $filters
     * @return Collection<int, object>
     */
    private function queryCampaignSummaryRows(array $filters): Collection
    {
        $deliveryAggregates = DB::table('daily_campaign_deliveries as dcd')
            ->join('daily_campaigns as dc_filter', 'dc_filter.id', '=', 'dcd.campaign_id')
            ->tap(fn (Builder $q) => $this->applyCampaignFilters($q, $filters, 'dc_filter'))
            ->select('dcd.campaign_id')
            ->selectRaw('COUNT(*) as delivery_rows')
            ->selectRaw('SUM(CASE WHEN dcd.status IN (?, ?) THEN 1 ELSE 0 END) as pending_count', [
                DailyCampaignDelivery::STATUS_PENDING,
                DailyCampaignDelivery::STATUS_PROCESSING,
            ])
            ->selectRaw('SUM(CASE WHEN dcd.status = ? THEN 1 ELSE 0 END) as sent_count', [
                DailyCampaignDelivery::STATUS_SENT,
            ])
            ->selectRaw('SUM(CASE WHEN dcd.status = ? THEN 1 ELSE 0 END) as failed_count', [
                DailyCampaignDelivery::STATUS_FAILED,
            ])
            ->selectRaw('SUM(CASE WHEN dcd.opened_at IS NOT NULL THEN 1 ELSE 0 END) as opened_count')
            ->selectRaw('SUM(CASE WHEN dcd.clicked_at IS NOT NULL THEN 1 ELSE 0 END) as clicked_count')
            ->selectRaw('SUM(CASE WHEN dcd.proceeded_at IS NOT NULL THEN 1 ELSE 0 END) as proceeded_count')
            ->selectRaw('SUM(CASE WHEN dcd.status = ? AND dcd.opened_at IS NULL AND dcd.clicked_at IS NULL AND dcd.unsubscribed_at IS NULL THEN 1 ELSE 0 END) as ignored_count', [
                DailyCampaignDelivery::STATUS_SENT,
            ])
            ->selectRaw('SUM(CASE WHEN dcd.unsubscribed_at IS NOT NULL THEN 1 ELSE 0 END) as unsubscribed_count')
            ->selectRaw('SUM(CASE WHEN dcd.bounced_at IS NOT NULL THEN 1 ELSE 0 END) as bounced_count')
            ->groupBy('dcd.campaign_id');

        return DB::table('daily_campaigns as dc')
            ->leftJoinSub($deliveryAggregates, 'del', 'del.campaign_id', '=', 'dc.id')
            ->select([
                'dc.id',
                'dc.public_token',
                'dc.campaign_date',
                'dc.run_type',
                'dc.status',
                'dc.subject',
                'dc.total_eligible',
                'dc.sent_count',
                'dc.failed_count',
                'dc.opened_count',
                'dc.clicked_count',
                'dc.proceeded_count',
                'dc.unsubscribed_count',
                'dc.bounced_count',
            ])
            ->selectRaw('COALESCE(del.delivery_rows, 0) as del_rows')
            ->selectRaw('COALESCE(del.pending_count, 0) as del_pending_count')
            ->selectRaw('COALESCE(del.sent_count, 0) as del_sent_count')
            ->selectRaw('COALESCE(del.failed_count, 0) as del_failed_count')
            ->selectRaw('COALESCE(del.opened_count, 0) as del_opened_count')
            ->selectRaw('COALESCE(del.clicked_count, 0) as del_clicked_count')
            ->selectRaw('COALESCE(del.proceeded_count, 0) as del_proceeded_count')
            ->selectRaw('COALESCE(del.ignored_count, 0) as del_ignored_count')
            ->selectRaw('COALESCE(del.unsubscribed_count, 0) as del_unsubscribed_count')
            ->selectRaw('COALESCE(del.bounced_count, 0) as del_bounced_count')
            ->tap(fn (Builder $q) => $this->applyCampaignFilters($q, $filters, 'dc'))
            ->orderBy('dc.campaign_date')
            ->orderBy('dc.id')
            ->get();
    }

    /**
     * @param  array{from: ?string, to: ?string, campaign_token: ?string, run_type: string}  $filters
     */
    private function applyCampaignFilters(Builder $query, array $filters, string $alias): void
    {
        if ($filters['from'] !== null) {
            $query->where("{$alias}.campaign_date", '>=', $filters['from']);
        }

        if ($filters['to'] !== null) {
            $query->where("{$alias}.campaign_date", '<=', $filters['to']);
        }

        if ($filters['campaign_token'] !== null) {
            $query->where("{$alias}.public_token", $filters['campaign_token']);
        }

        if ($filters['run_type'] !== 'all') {
            $query->where("{$alias}.run_type", $filters['run_type']);
        }
    }

    /**
     * @return array<string, int>
     */
    private function extractCampaignMetrics(object $row): array
    {
        if ((int) $row->del_rows > 0) {
            return [
                'total_eligible' => (int) $row->del_rows,
                'pending' => (int) $row->del_pending_count,
                'sent' => (int) $row->del_sent_count,
                'failed' => (int) $row->del_failed_count,
                'opened' => (int) $row->del_opened_count,
                'clicked' => (int) $row->del_clicked_count,
                'proceeded' => (int) $row->del_proceeded_count,
                'ignored' => (int) $row->del_ignored_count,
                'unsubscribed' => (int) $row->del_unsubscribed_count,
                'bounced' => (int) $row->del_bounced_count,
            ];
        }

        $eligible = (int) $row->total_eligible;
        $sent = (int) $row->sent_count;
        $failed = (int) $row->failed_count;
        $opened = (int) $row->opened_count;
        $clicked = (int) $row->clicked_count;
        $unsubscribed = (int) $row->unsubscribed_count;

        return [
            'total_eligible' => $eligible,
            'pending' => max(0, $eligible - $sent - $failed),
            'sent' => $sent,
            'failed' => $failed,
            'opened' => $opened,
            'clicked' => $clicked,
            'proceeded' => (int) $row->proceeded_count,
            'ignored' => max(0, $sent - max($opened, $clicked) - $unsubscribed),
            'unsubscribed' => $unsubscribed,
            'bounced' => (int) $row->bounced_count,
        ];
    }

    /**
     * @return array{subscribed: int, unsubscribed: int, bounced: int, total: int}
     */
    private function querySubscriberHealth(): array
    {
        $health = DB::table('newsletter_subscribers')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as subscribed', [
                NewsletterSubscriber::STATUS_SUBSCRIBED,
            ])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as unsubscribed', [
                NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            ])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as bounced', [
                NewsletterSubscriber::STATUS_BOUNCED,
            ])
            ->first();

        return [
            'subscribed' => (int) ($health->subscribed ?? 0),
            'unsubscribed' => (int) ($health->unsubscribed ?? 0),
            'bounced' => (int) ($health->bounced ?? 0),
            'total' => (int) ($health->total ?? 0),
        ];
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}\z/', $trimmed) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $trimmed)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeDateValue(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    private function percentage(int $numerator, int $denominator): float
    {
        if ($denominator <= 0) {
            return 0.0;
        }

        return round(($numerator / $denominator) * 100, 2);
    }
}
