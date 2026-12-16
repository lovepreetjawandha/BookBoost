<?php

use App\Exceptions\BrevoPermanentException;
use App\Exceptions\BrevoRecipientBounceException;
use App\Exceptions\BrevoTransientException;
use App\Models\DailyCampaign;
use App\Services\BrevoMailerService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('services.brevo.api_key', 'test-brevo-key-campaign');
    config()->set('mail.from.address', 'hello@bookboost.test');
    config()->set('mail.from.name', 'BookBoost');
});

test('sendCampaignEmail returns parsed messageId on 201 and sets tags, List-Unsubscribe header, and timeouts', function () {
    $capturedOptions = [];

    Http::fake(function (Request $request, array $options) use (&$capturedOptions) {
        $capturedOptions = $options;

        return Http::response([
            'messageId' => '<daily-campaign-001@smtp-relay.brevo.com>',
        ], 201);
    });

    $mailer = app(BrevoMailerService::class);

    $messageId = $mailer->sendCampaignEmail(
        toEmail: 'reader@bookboost.test',
        subject: 'Today on BookBoost',
        textContent: 'Plain text content',
        htmlContent: '<p>HTML content</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/abc123token?delivery=del456',
    );

    expect($messageId)->toBe('<daily-campaign-001@smtp-relay.brevo.com>')
        ->and($capturedOptions['connect_timeout'] ?? null)->toBe(3)
        ->and($capturedOptions['timeout'] ?? null)->toBe(10);

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();

        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->hasHeader('api-key', 'test-brevo-key-campaign')
            && ($data['to'][0]['email'] ?? null) === 'reader@bookboost.test'
            && ($data['tags'] ?? null) === ['daily-campaign-2026-12-16']
            && ($data['headers'] ?? null) === [
                'List-Unsubscribe' => '<https://bookboost.example.org/unsubscribe/abc123token?delivery=del456>',
            ];
    });
});

test('sendCampaignEmail throws BrevoTransientException on 429, 500, 502, 503, and ConnectionException', function (int $statusCode) {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'message' => 'Upstream temporary failure',
        ], $statusCode),
    ]);

    $mailer = app(BrevoMailerService::class);

    expect(fn () => $mailer->sendCampaignEmail(
        toEmail: 'reader@bookboost.test',
        subject: 'Daily Picks',
        textContent: 'Text',
        htmlContent: '<p>HTML</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/tok',
    ))->toThrow(BrevoTransientException::class);
})->with([429, 500, 502, 503]);

test('sendCampaignEmail throws BrevoTransientException on ConnectionException', function () {
    Http::fake(function (): void {
        throw new ConnectionException('Connection timed out');
    });

    $mailer = app(BrevoMailerService::class);

    expect(fn () => $mailer->sendCampaignEmail(
        toEmail: 'reader@bookboost.test',
        subject: 'Daily Picks',
        textContent: 'Text',
        htmlContent: '<p>HTML</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/tok',
    ))->toThrow(BrevoTransientException::class);
});

test('sendCampaignEmail throws BrevoRecipientBounceException on 400 invalid, blocked, or blacklisted recipient errors', function (array $payload) {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response($payload, 400),
    ]);

    $mailer = app(BrevoMailerService::class);

    expect(fn () => $mailer->sendCampaignEmail(
        toEmail: 'bounced@invalid.test',
        subject: 'Daily Picks',
        textContent: 'Text',
        htmlContent: '<p>HTML</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/tok',
    ))->toThrow(BrevoRecipientBounceException::class);
})->with([
    'invalid email' => [['code' => 'invalid_parameter', 'message' => 'email is not valid in to']],
    'blocked recipient' => [['code' => 'invalid_parameter', 'message' => 'Recipient email is blocked']],
    'blacklisted recipient' => [['code' => 'invalid_parameter', 'message' => 'Contact is blacklisted']],
]);

test('sendCampaignEmail throws BrevoPermanentException on 401, 403, 404, and missing api key', function (int $statusCode) {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'message' => 'Unauthorized or endpoint not found',
        ], $statusCode),
    ]);

    $mailer = app(BrevoMailerService::class);

    expect(fn () => $mailer->sendCampaignEmail(
        toEmail: 'reader@bookboost.test',
        subject: 'Daily Picks',
        textContent: 'Text',
        htmlContent: '<p>HTML</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/tok',
    ))->toThrow(BrevoPermanentException::class);
})->with([401, 403, 404]);

test('sendCampaignEmail throws BrevoPermanentException when brevo api key is missing', function () {
    config()->set('services.brevo.api_key', '');
    Http::fake();

    $mailer = app(BrevoMailerService::class);

    expect(fn () => $mailer->sendCampaignEmail(
        toEmail: 'reader@bookboost.test',
        subject: 'Daily Picks',
        textContent: 'Text',
        htmlContent: '<p>HTML</p>',
        campaignDate: '2026-12-16',
        unsubscribeUrl: 'https://bookboost.example.org/unsubscribe/tok',
    ))->toThrow(BrevoPermanentException::class);

    Http::assertNothingSent();
});

test('sendAdminCampaignSummary posts crisp daily campaign summary email to Brevo', function () {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'messageId' => '<admin-summary-001@smtp-relay.brevo.com>',
        ], 201),
    ]);

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-16',
        'run_type' => DailyCampaign::RUN_TYPE_DAILY,
        'unique_daily_key' => 'daily:2026-12-16',
        'status' => DailyCampaign::STATUS_COMPLETED,
        'subject' => 'Daily Picks — Dec 16, 2026',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
        'total_eligible' => 5000,
        'sent_count' => 4950,
        'failed_count' => 50,
        'opened_count' => 2100,
        'clicked_count' => 640,
        'proceeded_count' => 190,
        'unsubscribed_count' => 12,
        'bounced_count' => 25,
    ]);

    $analyticsSummary = [
        'ignored_count' => 2850,
        'delivery_rate' => 99.0,
        'open_rate' => 42.4,
        'interest_rate' => 12.9,
        'proceed_rate' => 3.8,
    ];

    $mailer = app(BrevoMailerService::class);
    $mailer->sendAdminCampaignSummary('admin@bookboost.test', 'BookBoost Admin', $campaign, $analyticsSummary);

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();
        $html = $data['htmlContent'] ?? '';
        $text = $data['textContent'] ?? '';

        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && ($data['to'][0]['email'] ?? null) === 'admin@bookboost.test'
            && ($data['to'][0]['name'] ?? null) === 'BookBoost Admin'
            && str_contains((string) ($data['subject'] ?? ''), '2026-12-16')
            && str_contains($html, '4,950')
            && str_contains($html, '2,100')
            && str_contains($html, '640')
            && str_contains($html, '190')
            && str_contains($text, '4,950')
            && str_contains($text, '2,850');
    });
});

test('sendAdminCampaignSummary derives fallback summary rates from campaign model when analyticsSummary is omitted', function () {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'messageId' => '<admin-summary-002@smtp-relay.brevo.com>',
        ], 201),
    ]);

    $campaign = DailyCampaign::create([
        'campaign_date' => '2026-12-17',
        'run_type' => DailyCampaign::RUN_TYPE_TEST,
        'unique_daily_key' => null,
        'status' => DailyCampaign::STATUS_COMPLETED_WITH_FAILURES,
        'subject' => 'Test Batch — Dec 17, 2026',
        'rendered_html' => '<p>HTML</p>',
        'rendered_text' => 'Text',
        'total_eligible' => 10,
        'sent_count' => 8,
        'failed_count' => 2,
        'opened_count' => 4,
        'clicked_count' => 2,
        'proceeded_count' => 1,
        'unsubscribed_count' => 0,
        'bounced_count' => 1,
    ]);

    $mailer = app(BrevoMailerService::class);
    $mailer->sendAdminCampaignSummary('admin@bookboost.test', 'Admin', $campaign);

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();
        $text = $data['textContent'] ?? '';

        return str_contains((string) ($data['subject'] ?? ''), '2026-12-17')
            && str_contains($text, 'Sent: 8 (80.0%)')
            && str_contains($text, 'Opened: 4 (50.0%)')
            && str_contains($text, 'Ignored: 4');
    });
});
