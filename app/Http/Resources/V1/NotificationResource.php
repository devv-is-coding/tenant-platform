<?php

namespace App\Http\Resources\V1;

use App\Models\Booking;
use App\Models\Notification;
use Illuminate\Http\Request;

/**
 * An entry in the customer's notification feed. A booking's news names the
 * booking, so the app can open it. Load `subject` with it.
 *
 * @mixin Notification
 */
class NotificationResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => self::enumValue($this->notification_type),
            'title' => $this->title,
            'message' => $this->message,
            'booking_reference' => $this->subject instanceof Booking ? $this->subject->reference : null,
            'read' => $this->is_read,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
