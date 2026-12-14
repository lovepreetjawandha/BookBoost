<?php

namespace App\Services;

use App\Exceptions\BrevoDeliveryException;
use App\Models\ContactInquiry;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends transactional inquiry reply emails through the Brevo v3 SMTP HTTP API.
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
        $apiKey = trim((string) config('services.brevo.api_key'));
        if ($apiKey === '') {
            throw new BrevoDeliveryException('Brevo API key is not configured.');
        }

        $senderEmail = trim((string) config('mail.from.address'));
        $senderName = trim((string) config('mail.from.name'));

        if ($senderEmail === '') {
            throw new BrevoDeliveryException('Sender email address is not configured.');
        }

        $subject = 'Re: Your BookBoost Inquiry';
        $textContent = $this->buildTextContent($inquiry, $replyMessage);
        $htmlContent = $this->buildHtmlContent($inquiry, $replyMessage);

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
                            'email' => $inquiry->email,
                            'name' => $inquiry->name,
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
                'Unexpected error while sending reply email.',
                0,
                $exception
            );
        }

        if (! $response->successful()) {
            throw new BrevoDeliveryException(
                'Email delivery service rejected the reply request.'
            );
        }
    }

    private function buildTextContent(ContactInquiry $inquiry, string $replyMessage): string
    {
        return implode("\n\n", [
            "Hello {$inquiry->name},",
            $replyMessage,
            "---\nYour original message:\n{$inquiry->message}",
            'Best regards,',
            'BookBoost Team',
        ]);
    }

    private function buildHtmlContent(ContactInquiry $inquiry, string $replyMessage): string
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
}
