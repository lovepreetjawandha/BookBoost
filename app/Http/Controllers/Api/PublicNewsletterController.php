<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreNewsletterRequest;
use App\Models\NewsletterSubscriber;
use App\Support\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;

/**
 * Handles idempotent public newsletter subscriptions.
 */
class PublicNewsletterController extends Controller
{
    /**
     * Subscribe an email address to the BookBoost newsletter idempotently.
     */
    public function __invoke(StoreNewsletterRequest $request): JsonResponse
    {
        $email = $request->validated()['email'];

        $existing = NewsletterSubscriber::where('email', $email)->first();
        if ($existing) {
            if ($existing->status === NewsletterSubscriber::STATUS_UNSUBSCRIBED) {
                $existing->status = NewsletterSubscriber::STATUS_SUBSCRIBED;
                $existing->unsubscribed_at = null;
                $existing->subscribed_at = now();
                $existing->save();

                return ApiResponse::successResponse([
                    'subscribed' => true,
                    'already_subscribed' => false,
                    'email' => $existing->email,
                    'message' => 'Thank you for subscribing to the BookBoost newsletter.',
                ]);
            }

            return ApiResponse::successResponse([
                'subscribed' => true,
                'already_subscribed' => true,
                'email' => $existing->email,
                'message' => 'You are already subscribed to our newsletter.',
            ]);
        }

        try {
            $subscriber = NewsletterSubscriber::create([
                'email' => $email,
                'subscribed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::successResponse([
                'subscribed' => true,
                'already_subscribed' => true,
                'email' => $email,
                'message' => 'You are already subscribed to our newsletter.',
            ]);
        }

        return ApiResponse::successResponse([
            'subscribed' => true,
            'already_subscribed' => false,
            'email' => $subscriber->email,
            'message' => 'Thank you for subscribing to the BookBoost newsletter.',
        ], null, 201);
    }
}
