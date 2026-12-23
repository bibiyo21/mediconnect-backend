<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Http\Requests\ListNotificationsRequest;
use App\Modules\Notifications\Http\Requests\MarkAllReadRequest;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Services\NotificationInbox;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
     * How many of my notifications are unread.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return ApiResponse::success(['unread_count' => $this->inbox->unreadCount((string) $request->user()?->getAuthIdentifier())]);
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
     * Mark `up_to_id` and every older notification read. Newer ones stay unread. Repeating it changes nothing.
     * 422 when the id is not one of your notifications: read the list again.
     */
    public function readAll(MarkAllReadRequest $request): JsonResponse
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        if (! $this->inbox->markReadUpTo($userId, (string) $request->validated('up_to_id'))) {
            throw ValidationException::withMessages(['up_to_id' => 'That notification is not in your list.']);
        }

        return ApiResponse::success(['unread_count' => $this->inbox->unreadCount($userId)]);
    }
}
