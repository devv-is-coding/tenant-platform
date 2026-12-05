<?php

namespace App\Events;

use App\Models\Booking;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The booking was called off, with the reason given if any. Dispatched by
 * BookingService::cancel() (CP-9).
 *
 * Dispatched once the transaction it happened in commits, so a change that
 * rolls back notifies nobody. WriteNotifications turns it into the feed.
 */
class BookingCancelled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Booking $booking, public ?string $reason = null) {}
}
