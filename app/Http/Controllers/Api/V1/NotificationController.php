<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\ResolvesCustomerBookings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListRequest;
use App\Http\Resources\V1\NotificationResource;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The customer's notification feed in the app (CU-9): what happened to their
 * bookings, refunds and account, written by WriteNotifications. The feed is
 * this agency's own, so a customer who moved here sees this agency's news
 * only.
 */
class NotificationController extends Controller
{
    use ResolvesCustomerBookings;

    /**
     * The feed, newest first, with the unread count in `meta.unread_count`.
     */
    public function index(ListRequest $request): AnonymousResourceCollection
    {
        $feed = $this->feedOf($this->customer($request));

        return NotificationResource::collection((clone $feed)->with('subject')->latest('id')->paginate($request->perPage()))
            ->additional(['meta' => ['unread_count' => $feed->unread()->count()]]);
    }

    public function read(Request $request, int $notification): NotificationResource
    {
        $entry = $this->feedOf($this->customer($request))->with('subject')->findOrFail($notification);

        if (! $entry->is_read) {
            $entry->forceFill(['is_read' => true, 'read_at' => now()])->save();
        }

        return NotificationResource::make($entry);
    }

    public function readAll(Request $request): Response
    {
        $this->feedOf($this->customer($request))->unread()->update(['is_read' => true, 'read_at' => now()]);

        return response()->noContent();
    }

    /**
     * @return Builder<Notification>
     */
    private function feedOf(User $customer): Builder
    {
        return Notification::query()->where('user_id', $customer->id);
    }
}
