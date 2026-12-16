<?php

namespace App\Services;

use App\Exceptions\BrevoDeliveryException;
use App\Exceptions\BrevoPermanentException;
use App\Exceptions\BrevoRecipientBounceException;
use App\Exceptions\BrevoTransientException;
use App\Models\ContactInquiry;
use App\Models\DailyCampaign;
use App\Models\PromotionOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends transactional and promotional campaign emails through the Brevo v3 SMTP HTTP API.
 */
class BrevoMailerService
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    /**
     * Send an inquiry reply email via Brevo and throw BrevoDeliveryException on failure.
     *
     * @throws BrevoDeliveryException
     */
    public function sendInquiryReply(ContactInquiry $inquiry, string $replyMessage): void
    {
        $this->sendEmail(
            toEmail: $inquiry->email,
            toName: $inquiry->name,
            subject: 'Re: Your BookBoost Inquiry',
            textContent: $this->buildInquiryTextContent($inquiry, $replyMessage),
            htmlContent: $this->buildInquiryHtmlContent($inquiry, $replyMessage),
            failureContext: 'reply email',
        );
    }

    /**
     * Send a promotion payment confirmation receipt via Brevo and throw BrevoDeliveryException on failure.
     *
     * @throws BrevoDeliveryException
     */
    public function sendPromotionReceipt(PromotionOrder $order): void
    {
        $order->loadMissing(['user', 'book', 'plan']);

        $user = $order->user;
        $book = $order->book;
        $plan = $order->plan;

        if (! $user || trim((string) $user->email) === '') {
            throw new BrevoDeliveryException('Promotion order recipient email is missing.');
        }

        $bookTitle = $book?->title ?? "Book #{$order->book_id}";
        $planName = $plan?->name ?? "Plan #{$order->plan_id}";
        $formattedAmount = '$'.number_format((float) $order->amount, 2);
        $startDate = $order->promotion_date?->toDateString() ?? 'N/A';
        $endDate = $order->promotion_ends_at?->toDateString() ?? 'N/A';

        $this->sendEmail(
            toEmail: $user->email,
            toName: $user->name ?? 'Author',
            subject: "Your BookBoost Promotion Receipt: {$bookTitle}",
            textContent: $this->buildReceiptTextContent(
                $user->name ?? 'Author',
                $bookTitle,
                $planName,
                $formattedAmount,
                $startDate,
                $endDate,
                $order->id,
            ),
            htmlContent: $this->buildReceiptHtmlContent(
                $user->name ?? 'Author',
                $bookTitle,
                $planName,
                $formattedAmount,
                $startDate,
                $endDate,
                $order->id,
            ),
            failureContext: 'promotion receipt email',
        );
    }

    /**
     * Send a single personalized daily campaign email via Brevo and return its messageId.
     *
     * @throws BrevoTransientException
     * @throws BrevoRecipientBounceException
     * @throws BrevoPermanentException
     */
    public function sendCampaignEmail(
        string $toEmail,
        string $subject,
        string $textContent,
        string $htmlContent,
        string $campaignDate,
        string $unsubscribeUrl,
    ): ?string {
        return $this->sendEmail(
            toEmail: $toEmail,
            toName: $toEmail,
            subject: $subject,
            textContent: $textContent,
            htmlContent: $htmlContent,
            failureContext: 'campaign email',
            tags: ["daily-campaign-{$campaignDate}"],
            headers: ['List-Unsubscribe' => "<{$unsubscribeUrl}>"],
        );
    }

    /**
     * Send a post-run campaign analytics summary email to an admin recipient via Brevo.
     *
     * @param  array<string, int|float|string>  $analyticsSummary
     *
     * @throws BrevoDeliveryException
     */
    public function sendAdminCampaignSummary(
        string $toEmail,
        string $toName,
        DailyCampaign $campaign,
        array $analyticsSummary = [],
    ): void {
        $campaignDate = $campaign->campaign_date?->toDateString() ?? now()->toDateString();
        $eligible = (int) ($analyticsSummary['total_eligible'] ?? $campaign->total_eligible);
        $sent = (int) ($analyticsSummary['sent_count'] ?? $campaign->sent_count);
        $opened = (int) ($analyticsSummary['opened_count'] ?? $campaign->opened_count);
        $clicked = (int) ($analyticsSummary['clicked_count'] ?? $campaign->clicked_count);
        $proceeded = (int) ($analyticsSummary['proceeded_count'] ?? $campaign->proceeded_count);

        $metrics = [
            'total_eligible' => $eligible,
            'sent_count' => $sent,
            'failed_count' => (int) ($analyticsSummary['failed_count'] ?? $campaign->failed_count),
            'opened_count' => $opened,
            'clicked_count' => $clicked,
            'proceeded_count' => $proceeded,
            'ignored_count' => (int) ($analyticsSummary['ignored_count'] ?? max(0, $sent - $opened)),
            'unsubscribed_count' => (int) ($analyticsSummary['unsubscribed_count'] ?? $campaign->unsubscribed_count),
            'bounced_count' => (int) ($analyticsSummary['bounced_count'] ?? $campaign->bounced_count),
        ];

        $rates = [
            'delivery_rate' => number_format((float) ($analyticsSummary['delivery_rate'] ?? ($eligible > 0 ? ($sent / $eligible) * 100 : 0)), 1),
            'open_rate' => number_format((float) ($analyticsSummary['open_rate'] ?? ($sent > 0 ? ($opened / $sent) * 100 : 0)), 1),
            'interest_rate' => number_format((float) ($analyticsSummary['interest_rate'] ?? ($sent > 0 ? ($clicked / $sent) * 100 : 0)), 1),
            'proceed_rate' => number_format((float) ($analyticsSummary['proceed_rate'] ?? ($sent > 0 ? ($proceeded / $sent) * 100 : 0)), 1),
        ];

        $viewData = [
            'recipientName' => $toName !== '' ? $toName : 'Admin',
            'campaignDate' => $campaignDate,
            'runType' => (string) $campaign->run_type,
            'statusLabel' => str_replace('_', ' ', ucfirst((string) $campaign->status)),
            'campaignSubject' => (string) $campaign->subject,
            'metrics' => $metrics,
            'rates' => $rates,
            'dashboardUrl' => rtrim((string) config('app.url'), '/').'/admin/campaigns',
        ];

        $this->sendEmail(
            toEmail: $toEmail,
            toName: $toName,
            subject: "BookBoost Campaign Summary ({$campaignDate})",
            textContent: view('emails.campaign-admin-summary-text', $viewData)->render(),
            htmlContent: view('emails.campaign-admin-summary', $viewData)->render(),
            failureContext: 'admin campaign summary email',
            tags: ["daily-campaign-summary-{$campaignDate}"],
        );
    }

    /**
     * Dispatch an email payload via Brevo's v3 SMTP HTTP endpoint and classify any failures.
     *
     * @param  list<string>  $tags
     * @param  array<string, string>  $headers
     *
     * @throws BrevoDeliveryException
     */
    private function sendEmail(
        string $toEmail,
        string $toName,
        string $subject,
        string $textContent,
        string $htmlContent,
        string $failureContext,
        array $tags = [],
        array $headers = [],
    ): ?string {
        $apiKey = trim((string) config('services.brevo.api_key'));
        if ($apiKey === '') {
            throw new BrevoPermanentException('Brevo API key is not configured.');
        }

        $senderEmail = trim((string) config('mail.from.address'));
        $senderName = trim((string) config('mail.from.name'));

        if ($senderEmail === '') {
            throw new BrevoPermanentException('Sender email address is not configured.');
        }

        $payload = [
            'sender' => [
                'name' => $senderName !== '' ? $senderName : 'BookBoost',
                'email' => $senderEmail,
            ],
            'to' => [
                [
                    'email' => $toEmail,
                    'name' => $toName !== '' ? $toName : $toEmail,
                ],
            ],
            'subject' => $subject,
            'textContent' => $textContent,
            'htmlContent' => $htmlContent,
        ];

        if ($tags !== []) {
            $payload['tags'] = $tags;
        }

        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        try {
            $response = Http::withHeaders([
                'api-key' => $apiKey,
                'Accept' => 'application/json',
            ])
                ->connectTimeout(3)
                ->timeout(10)
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $exception) {
            throw new BrevoTransientException(
                'Unable to reach the email delivery service.',
                0,
                $exception
            );
        } catch (Throwable $exception) {
            throw new BrevoDeliveryException(
                "Unexpected error while sending {$failureContext}.",
                0,
                $exception
            );
        }

        if (! $response->successful()) {
            $this->throwClassifiedFailure($response, $failureContext);
        }

        $messageId = $response->json('messageId');

        return is_string($messageId) && trim($messageId) !== '' ? trim($messageId) : null;
    }

    /**
     * Translate non-2xx Brevo responses into transient, bounce, or permanent exceptions.
     *
     * @throws BrevoTransientException
     * @throws BrevoRecipientBounceException
     * @throws BrevoPermanentException
     */
    private function throwClassifiedFailure(Response $response, string $failureContext): never
    {
        $status = $response->status();
        $detail = $this->extractBrevoErrorDetail($response);
        $suffix = $detail !== '' ? ": {$detail}" : '.';

        if ($status === 429 || $status >= 500) {
            throw new BrevoTransientException(
                "Email delivery service temporarily unavailable ({$status}) while sending {$failureContext}{$suffix}"
            );
        }

        if ($status === 400) {
            throw new BrevoRecipientBounceException(
                "Recipient rejected by email delivery service ({$status}) while sending {$failureContext}{$suffix}"
            );
        }

        throw new BrevoPermanentException(
            "Email delivery service rejected {$failureContext} ({$status}){$suffix}"
        );
    }

    private function extractBrevoErrorDetail(Response $response): string
    {
        $decoded = $response->json();
        if (! is_array($decoded)) {
            return '';
        }

        $parts = array_filter([
            is_string($decoded['code'] ?? null) ? trim($decoded['code']) : '',
            is_string($decoded['message'] ?? null) ? trim($decoded['message']) : '',
        ]);

        return implode(' - ', $parts);
    }

    private function buildInquiryTextContent(ContactInquiry $inquiry, string $replyMessage): string
    {
        return implode("\n\n", [
            "Hello {$inquiry->name},",
            $replyMessage,
            "---\nYour original message:\n{$inquiry->message}",
            'Best regards,',
            'BookBoost Team',
        ]);
    }

    private function buildInquiryHtmlContent(ContactInquiry $inquiry, string $replyMessage): string
    {
        $escapedName = e($inquiry->name);
        $escapedReply = nl2br(e($replyMessage));
        $escapedOriginal = nl2br(e($inquiry->message));

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<body style="font-family: Georgia, serif; color: #1f2421; line-height: 1.6; max-width: 600px; margin: 0 auto; padding: 24px;">
    <p>Hello {$escapedName},</p>
    <p>{$escapedReply}</p>
    <hr style="border: none; border-top: 1px solid #e5e0d8; margin: 24px 0;">
    <p style="font-size: 13px; color: #6b655e;"><strong>Your original message:</strong><br>{$escapedOriginal}</p>
    <p style="margin-top: 24px;">Best regards,<br>BookBoost Team</p>
</body>
</html>
HTML;
    }

    private function buildReceiptTextContent(
        string $authorName,
        string $bookTitle,
        string $planName,
        string $formattedAmount,
        string $startDate,
        string $endDate,
        int $orderId,
    ): string {
        return implode("\n\n", [
            "Hello {$authorName},",
            "Thank you for boosting \"{$bookTitle}\" on BookBoost. Your promotion payment is confirmed.",
            "Order #{$orderId}\nBook: {$bookTitle}\nPlan: {$planName}\nAmount Paid: {$formattedAmount}\nPromotion Window: {$startDate} to {$endDate}",
            'Best regards,',
            'BookBoost Team',
        ]);
    }

    private function buildReceiptHtmlContent(
        string $authorName,
        string $bookTitle,
        string $planName,
        string $formattedAmount,
        string $startDate,
        string $endDate,
        int $orderId,
    ): string {
        $escapedName = e($authorName);
        $escapedBook = e($bookTitle);
        $escapedPlan = e($planName);
        $escapedAmount = e($formattedAmount);
        $escapedStart = e($startDate);
        $escapedEnd = e($endDate);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<body style="font-family: Georgia, serif; color: #1f2421; line-height: 1.6; max-width: 600px; margin: 0 auto; padding: 24px;">
    <p>Hello {$escapedName},</p>
    <p>Thank you for promoting <strong>{$escapedBook}</strong> on BookBoost. Your payment has been confirmed.</p>
    <table style="width: 100%; border-collapse: collapse; margin: 20px 0; font-size: 14px;">
        <tr><td style="padding: 8px 0; color: #6b655e;">Order</td><td style="padding: 8px 0; text-align: right;">#{$orderId}</td></tr>
        <tr><td style="padding: 8px 0; color: #6b655e;">Book</td><td style="padding: 8px 0; text-align: right;">{$escapedBook}</td></tr>
        <tr><td style="padding: 8px 0; color: #6b655e;">Plan</td><td style="padding: 8px 0; text-align: right;">{$escapedPlan}</td></tr>
        <tr><td style="padding: 8px 0; color: #6b655e;">Amount Paid</td><td style="padding: 8px 0; text-align: right;"><strong>{$escapedAmount}</strong></td></tr>
        <tr><td style="padding: 8px 0; color: #6b655e;">Promotion Window</td><td style="padding: 8px 0; text-align: right;">{$escapedStart} to {$escapedEnd}</td></tr>
    </table>
    <p style="margin-top: 24px;">Best regards,<br>BookBoost Team</p>
</body>
</html>
HTML;
    }
}
