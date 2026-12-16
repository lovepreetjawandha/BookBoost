<?php

namespace App\Http\Controllers\Api;

use App\Actions\Campaigns\DispatchDailyPromotionalCampaignAction;
use App\Actions\Campaigns\RetryFailedCampaignDeliveriesAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RunCampaignBatchRequest;
use App\Http\Resources\DailyCampaignDeliveryResource;
use App\Http\Resources\DailyCampaignResource;
use App\Models\AdminActionLog;
use App\Models\DailyCampaign;
use App\Models\DailyCampaignDelivery;
use App\Services\CampaignAnalyticsService;
use App\Support\ApiResponse;
use App\Support\CsvSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exposes admin campaign BI analytics, run logs, delivery drill-down, manual test runs,
 * failed delivery retries, and formula-safe CSV exports.
 */
class AdminCampaignController extends Controller
{
    /**
     * Return KPI totals, time-series metrics, funnel pipeline stages, and subscriber health.
     */
    public function analytics(Request $request, CampaignAnalyticsService $analytics): JsonResponse
    {
        $payload = $analytics->buildAnalytics($request->only([
            'from',
            'to',
            'campaign_token',
            'run_type',
        ]));

        return ApiResponse::successResponse($payload);
    }

    /**
     * Paginate promotional campaign runs ordered newest date first.
     */
    public function index(Request $request): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);
        $runType = $request->input('run_type');

        $query = DailyCampaign::query()
            ->withCount([
                'deliveries as pending_deliveries_count' => fn (Builder $q) => $q->whereIn('status', [
                    DailyCampaignDelivery::STATUS_PENDING,
                    DailyCampaignDelivery::STATUS_PROCESSING,
                ]),
                'deliveries as ignored_deliveries_count' => fn (Builder $q) => $q
                    ->where('status', DailyCampaignDelivery::STATUS_SENT)
                    ->whereNull('opened_at')
                    ->whereNull('clicked_at')
                    ->whereNull('unsubscribed_at'),
            ])
            ->orderByDesc('campaign_date')
            ->orderByDesc('id');

        if (in_array($runType, [DailyCampaign::RUN_TYPE_DAILY, DailyCampaign::RUN_TYPE_TEST], true)) {
            $query->where('run_type', $runType);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return ApiResponse::successResponse(
            DailyCampaignResource::collection($paginator->items())->resolve($request),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    /**
     * Paginate per-recipient delivery rows for a specific campaign with status, engagement, and email filters.
     */
    public function deliveries(Request $request, DailyCampaign $campaign): JsonResponse
    {
        [$perPage, $page] = $this->resolvePagination($request);

        $query = $this->filteredDeliveriesQuery($campaign, $request)
            ->with('subscriber:id,status')
            ->orderByDesc('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return ApiResponse::successResponse(
            DailyCampaignDeliveryResource::collection($paginator->items())->resolve($request),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    /**
     * Dispatch an isolated test campaign batch without interfering with the scheduled midnight daily run.
     */
    public function run(
        RunCampaignBatchRequest $request,
        DispatchDailyPromotionalCampaignAction $dispatcher
    ): JsonResponse {
        $validated = $request->validated();
        $timezone = (string) config('bookboost.campaigns.timezone', 'UTC');
        $campaignDate = $validated['date'] ?? CarbonImmutable::now($timezone)->toDateString();
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : null;
        /** @var list<string> $testEmails */
        $testEmails = $validated['test_emails'] ?? [];
        $admin = $request->user();

        $campaign = $dispatcher->execute(
            campaignDate: $campaignDate,
            limit: $limit,
            runType: DailyCampaign::RUN_TYPE_TEST,
            testEmails: $testEmails,
            actor: $admin,
        );

        AdminActionLog::create([
            'admin_id' => $admin->id,
            'action' => 'campaign.test_run',
            'target_type' => DailyCampaign::class,
            'target_id' => $campaign->id,
            'metadata' => [
                'campaign_token' => $campaign->public_token,
                'campaign_date' => $campaign->campaign_date?->toDateString(),
                'run_type' => $campaign->run_type,
                'limit' => $limit,
                'test_emails_count' => count($testEmails),
                'total_eligible' => $campaign->total_eligible,
            ],
            'ip_address' => $request->ip(),
        ]);

        $this->loadSummaryCounts($campaign);

        return ApiResponse::successResponse(
            DailyCampaignResource::make($campaign),
            null,
            202
        );
    }

    /**
     * Re-queue failed deliveries for the given campaign onto the campaigns Redis queue.
     */
    public function retryFailed(
        Request $request,
        DailyCampaign $campaign,
        RetryFailedCampaignDeliveriesAction $retryAction
    ): JsonResponse {
        $requeuedCount = $retryAction->execute(
            $campaign,
            $request->user(),
            $request->ip()
        );

        $freshCampaign = $campaign->fresh() ?? $campaign;
        $this->loadSummaryCounts($freshCampaign);

        return ApiResponse::successResponse([
            'requeued_count' => $requeuedCount,
            'campaign' => DailyCampaignResource::make($freshCampaign),
        ]);
    }

    /**
     * Stream a formula-safe CSV summary of campaigns matching the active BI filters.
     */
    public function exportSummary(Request $request, CampaignAnalyticsService $analytics): StreamedResponse
    {
        $rows = $analytics->buildExportSummaryRows($request->only([
            'from',
            'to',
            'campaign_token',
            'run_type',
        ]));

        $filename = 'campaign-summary-'.now()->toDateString().'.csv';

        return $this->streamCsv($filename, function ($handle) use ($rows): void {
            fputcsv($handle, [
                'Date',
                'Campaign Token',
                'Run Type',
                'Status',
                'Subject',
                'Eligible',
                'Pending',
                'Sent',
                'Failed',
                'Opened',
                'Clicked',
                'Proceeded',
                'Ignored',
                'Unsubscribed',
                'Bounced',
                'Delivery Rate (%)',
                'Open Rate (%)',
                'Click Rate (%)',
                'Proceed Rate (%)',
            ]);

            foreach ($rows as $row) {
                fputcsv($handle, CsvSanitizer::sanitizeRow([
                    $row['date'],
                    $row['campaign_token'],
                    $row['run_type'],
                    $row['status'],
                    $row['subject'],
                    $row['total_eligible'],
                    $row['pending'],
                    $row['sent'],
                    $row['failed'],
                    $row['opened'],
                    $row['clicked'],
                    $row['proceeded'],
                    $row['ignored'],
                    $row['unsubscribed'],
                    $row['bounced'],
                    $row['delivery_rate'],
                    $row['open_rate'],
                    $row['click_rate'],
                    $row['proceed_rate'],
                ]));
            }
        });
    }

    /**
     * Stream a formula-safe CSV of per-reader deliveries for a specific campaign in bounded chunks.
     */
    public function exportDeliveries(Request $request, DailyCampaign $campaign): StreamedResponse
    {
        $filename = "campaign-deliveries-{$campaign->public_token}.csv";
        $query = $this->filteredDeliveriesQuery($campaign, $request)
            ->with('subscriber:id,status');

        return $this->streamCsv($filename, function ($handle) use ($query): void {
            fputcsv($handle, [
                'Delivery Token',
                'Recipient Email',
                'Subscriber Status',
                'Delivery Status',
                'Attempts',
                'Brevo Message ID',
                'Sent At',
                'Failed At',
                'Error Message',
                'Opened At',
                'Open Count',
                'Clicked At',
                'Click Count',
                'Proceeded At',
                'Unsubscribed At',
                'Bounced At',
            ]);

            $query->chunkById(500, function ($deliveries) use ($handle): void {
                foreach ($deliveries as $delivery) {
                    fputcsv($handle, CsvSanitizer::sanitizeRow([
                        $delivery->public_token,
                        $delivery->recipient_email,
                        $delivery->subscriber?->status,
                        $delivery->status,
                        $delivery->attempts,
                        $delivery->brevo_message_id,
                        $delivery->sent_at?->toISOString(),
                        $delivery->failed_at?->toISOString(),
                        $delivery->error_message,
                        $delivery->opened_at?->toISOString(),
                        $delivery->open_count,
                        $delivery->clicked_at?->toISOString(),
                        $delivery->click_count,
                        $delivery->proceeded_at?->toISOString(),
                        $delivery->unsubscribed_at?->toISOString(),
                        $delivery->bounced_at?->toISOString(),
                    ]));
                }
            });
        });
    }

    /**
     * @return Builder<DailyCampaignDelivery>
     */
    private function filteredDeliveriesQuery(DailyCampaign $campaign, Request $request): Builder
    {
        $query = DailyCampaignDelivery::query()
            ->where('campaign_id', $campaign->id);

        $status = $request->input('status');
        if (in_array($status, [
            DailyCampaignDelivery::STATUS_PENDING,
            DailyCampaignDelivery::STATUS_PROCESSING,
            DailyCampaignDelivery::STATUS_SENT,
            DailyCampaignDelivery::STATUS_FAILED,
        ], true)) {
            $query->where('status', $status);
        }

        $engagement = $request->input('engagement');
        match ($engagement) {
            'opened' => $query->whereNotNull('opened_at'),
            'clicked' => $query->whereNotNull('clicked_at'),
            'proceeded' => $query->whereNotNull('proceeded_at'),
            'ignored' => $query
                ->where('status', DailyCampaignDelivery::STATUS_SENT)
                ->whereNull('opened_at')
                ->whereNull('clicked_at')
                ->whereNull('unsubscribed_at'),
            'unsubscribed' => $query->whereNotNull('unsubscribed_at'),
            'bounced' => $query->whereNotNull('bounced_at'),
            default => null,
        };

        $search = $request->input('search');
        if (is_string($search) && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
            $query->where('recipient_email', 'like', "%{$escaped}%");
        }

        return $query;
    }

    private function loadSummaryCounts(DailyCampaign $campaign): void
    {
        $campaign->loadCount([
            'deliveries as pending_deliveries_count' => fn (Builder $q) => $q->whereIn('status', [
                DailyCampaignDelivery::STATUS_PENDING,
                DailyCampaignDelivery::STATUS_PROCESSING,
            ]),
            'deliveries as ignored_deliveries_count' => fn (Builder $q) => $q
                ->where('status', DailyCampaignDelivery::STATUS_SENT)
                ->whereNull('opened_at')
                ->whereNull('clicked_at')
                ->whereNull('unsubscribed_at'),
        ]);
    }

    /**
     * @param  callable(resource): void  $writer
     */
    private function streamCsv(string $filename, callable $writer): StreamedResponse
    {
        return response()->streamDownload(function () use ($writer): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            try {
                $writer($handle);
            } finally {
                fclose($handle);
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolvePagination(Request $request): array
    {
        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        return [$perPage, $page];
    }
}
