<?php

namespace App\Actions\Inquiries;

use App\Exceptions\BrevoDeliveryException;
use App\Models\AdminActionLog;
use App\Models\ContactInquiry;
use App\Models\User;
use App\Services\BrevoMailerService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Dispatches an admin reply to a pending contact inquiry via Brevo and logs the action atomically.
 */
class ReplyToInquiryAction
{
    public function __construct(private readonly BrevoMailerService $brevoMailer) {}

    /**
     * Send the Brevo reply first, then persist the inquiry reply state and audit log in a transaction.
     *
     * @throws HttpException
     * @throws BrevoDeliveryException
     */
    public function execute(
        ContactInquiry $inquiry,
        User $admin,
        string $replyMessage,
        ?string $ipAddress = null
    ): ContactInquiry {
        if ($inquiry->status === ContactInquiry::STATUS_REPLIED) {
            throw new HttpException(409, 'Already replied to this inquiry.');
        }

        // Send externally before mutating DB state so failed deliveries leave the inquiry pending.
        $this->brevoMailer->sendInquiryReply($inquiry, $replyMessage);

        return DB::transaction(function () use ($inquiry, $admin, $replyMessage, $ipAddress): ContactInquiry {
            $lockedInquiry = ContactInquiry::query()
                ->whereKey($inquiry->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInquiry->status === ContactInquiry::STATUS_REPLIED) {
                throw new HttpException(409, 'Already replied to this inquiry.');
            }

            $lockedInquiry->forceFill([
                'status' => ContactInquiry::STATUS_REPLIED,
                'reply_message' => $replyMessage,
                'replied_at' => now(),
                'replied_by' => $admin->id,
            ])->save();

            AdminActionLog::create([
                'admin_id' => $admin->id,
                'action' => 'inquiry.replied',
                'target_type' => ContactInquiry::class,
                'target_id' => $lockedInquiry->id,
                'metadata' => [
                    'recipient_email' => $lockedInquiry->email,
                    'recipient_name' => $lockedInquiry->name,
                    'reply_preview' => mb_substr($replyMessage, 0, 120),
                ],
                'ip_address' => $ipAddress,
            ]);

            return $lockedInquiry->load('repliedBy:id,name,email');
        });
    }
}
