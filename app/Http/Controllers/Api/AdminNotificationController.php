<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminNotificationResource;
use App\Models\AdminNotification;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Exposes admin in-app notification feeds and read-acknowledgement endpoints.
 */
class AdminNotificationController extends Controller
{
    /**
     * List recent admin notifications with unread count in meta.
     */
    public function index(Request $request): JsonResponse
    {
        $rawPerPage = $request->input('per_page');
        $perPage = is_numeric($rawPerPage) ? max(1, min(50, (int) $rawPerPage)) : 12;
        $page = max(1, (int) $request->input('page', 1));

        $query = AdminNotification::query()
            ->latest('created_at')
            ->latest('id');

        if ($request->boolean('unread_only')) {
            $query->unread();
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $unreadCount = AdminNotification::query()->unread()->count();

        return ApiResponse::successResponse(
            AdminNotificationResource::collection($paginator->items())->resolve($request),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'unread_count' => $unreadCount,
            ]
        );
    }

    /**
     * Mark a notification as read idempotently by its opaque public_token.
     */
    public function markRead(AdminNotification $notification): JsonResponse
    {
        if ($notification->read_at === null) {
            $notification->forceFill([
                'read_at' => now(),
            ])->save();
        }

        $unreadCount = AdminNotification::query()->unread()->count();

        return ApiResponse::successResponse(
            AdminNotificationResource::make($notification->fresh() ?? $notification),
            [
                'unread_count' => $unreadCount,
            ]
        );
    }
}
