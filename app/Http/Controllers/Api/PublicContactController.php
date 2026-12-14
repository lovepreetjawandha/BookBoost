<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreContactRequest;
use App\Models\ContactInquiry;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Handles public contact inquiry submissions.
 */
class PublicContactController extends Controller
{
    /**
     * Persist a sanitized public contact inquiry with pending status.
     */
    public function __invoke(StoreContactRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $inquiry = new ContactInquiry([
            'name' => trim(strip_tags($validated['name'])),
            'email' => mb_strtolower(trim($validated['email'])),
            'message' => trim(strip_tags($validated['message'])),
        ]);
        $inquiry->status = ContactInquiry::STATUS_PENDING;
        $inquiry->save();

        return ApiResponse::successResponse([
            'inquiry' => [
                'id' => $inquiry->id,
                'name' => $inquiry->name,
                'email' => $inquiry->email,
                'message' => $inquiry->message,
                'status' => $inquiry->status,
                'created_at' => $inquiry->created_at?->toISOString(),
            ],
            'message' => 'Your message has been received. We will respond shortly.',
        ], null, 201);
    }
}
