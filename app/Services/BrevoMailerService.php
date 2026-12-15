<?php

namespace App\Services;

use App\Exceptions\BrevoDeliveryException;
use App\Models\ContactInquiry;
use App\Models\PromotionOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends transactional inquiry reply and promotion receipt emails through the Brevo v3 SMTP HTTP API.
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
     * Dispatch a transactional email payload via Brevo's v3 SMTP HTTP endpoint.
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
    ): void {
        $apiKey = trim((string) config('services.brevo.api_key'));
        if ($apiKey === '') {
            throw new BrevoDeliveryException('Brevo API key is not configured.');
        }

        $senderEmail = trim((string) config('mail.from.address'));
        $senderName = trim((string) config('mail.from.name'));

        if ($senderEmail === '') {
            throw new BrevoDeliveryException('Sender email address is not configured.');
        }

        try {
            $response = Http::withHeaders([
                'api-key' => $apiKey,
                'Accept' => 'application/json',
            ])
                ->timeout(10)
                ->post(self::ENDPOINT, [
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
                ]);
        } catch (ConnectionException $exception) {
            throw new BrevoDeliveryException(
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
            throw new BrevoDeliveryException(
                "Email delivery service rejected the {$failureContext} request."
            );
        }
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
