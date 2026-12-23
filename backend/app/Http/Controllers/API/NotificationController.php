<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Notification;
use App\Services\NotificationBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's in-app notifications (table user_notifications). Built in STEP 08 for waste report updates. */
class NotificationController extends Controller
{
    public function __construct(private readonly NotificationBroadcaster $broadcaster) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $request->user();
        $page = $user->appNotifications()
            ->when($request->boolean('unread'), fn ($q) => $q->unread())
            ->latest('created_at')->latest('id')
            ->paginate($validated['per_page'] ?? 15);

        return ApiResponse::success(
            $page->getCollection()->map(fn (Notification $n) => $n->present())->values(),
            'Notifications retrieved successfully',
            meta: [
                'unread_count' => $user->appNotifications()->unread()->count(),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ],
        );
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = $request->user()->appNotifications()->findOrFail($id);
        if (! $notification->isRead()) {
            $notification->markAsRead();
            $this->broadcaster->read($request->user()->id, [$notification->id]);
        }

        return ApiResponse::success($notification->present(), 'Notification marked as read');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $count = $request->user()->appNotifications()->unread()->update(['read_at' => now()]);
        if ($count > 0) {
            $this->broadcaster->read($request->user()->id, null);
        }

        return ApiResponse::success(['marked' => $count], 'All notifications marked as read');
    }
}
