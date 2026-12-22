<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Http\Requests\ListNotificationsRequest;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Services\NotificationInbox;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own in-app notifications. Another user's id answers 404, as a missing one does. */
final class NotificationsController
{
    public function __construct(private readonly NotificationInbox $inbox) {}

    /**
     * List my notifications, newest first, 20 a page. `meta.unread_count` counts all unread ones, whatever the filter.
     */
    public function index(ListNotificationsRequest $request): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $page = $this->inbox->page($userId, $request->unreadOnly());

        return ApiResponse::success(
            NotificationResource::collection($page->items()),
            ['next_cursor' => $page->nextCursor()?->encode(), 'unread_count' => $this->inbox->unreadCount($userId)],
        );
    }

    /**
     * Mark one notification read. Repeating it changes nothing.
     */
    public function read(Request $request, string $notificationId): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $row = $this->inbox->markRead($userId, $notificationId) ?? throw new ModelNotFoundException;

        return ApiResponse::success(new NotificationResource($row), ['unread_count' => $this->inbox->unreadCount($userId)]);
    }

    /**
     * Mark every notification read. Repeating it changes nothing.
     */
    public function readAll(Request $request): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $this->inbox->markAllRead($userId);

        return ApiResponse::success(['unread_count' => $this->inbox->unreadCount($userId)]);
    }
}
