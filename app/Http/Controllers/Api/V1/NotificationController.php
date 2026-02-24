<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexUserNotificationsRequest;
use App\Http\Resources\Api\V1\UserNotificationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class NotificationController extends Controller
{
    public function index(IndexUserNotificationsRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $validated = $request->validated();
        $query = $user->notifications()->orderByDesc('created_at');
        $status = (string) ($validated['status'] ?? 'all');

        if ($status === 'unread') {
            $query->whereNull('read_at');
        }

        if ($status === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query
            ->paginate(max(1, min((int) ($validated['per_page'] ?? 20), 100)))
            ->appends($request->query());

        return UserNotificationResource::collection($notifications);
    }

    public function unreadCount(IndexUserNotificationsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        return response()->json([
            'data' => [
                'unread_count' => (int) $user->unreadNotifications()->count(),
            ],
        ]);
    }

    public function markRead(IndexUserNotificationsRequest $request, string $notification): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $entry = $user->notifications()
            ->whereKey($notification)
            ->firstOrFail();

        if ($entry->read_at === null) {
            $entry->markAsRead();
            $entry->refresh();
        }

        return response()->json([
            'data' => (new UserNotificationResource($entry))->toArray($request),
        ]);
    }

    public function markAllRead(IndexUserNotificationsRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $markedRead = $user->unreadNotifications()->update([
            'read_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'marked_read' => (int) $markedRead,
                'unread_count' => (int) $user->unreadNotifications()->count(),
            ],
        ]);
    }
}
