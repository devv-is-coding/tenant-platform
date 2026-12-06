<?php

namespace App\Events;

use App\Models\Booking;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The booking's Stripe invoice was emailed to the address given (CP-9).
 * Dispatched by CP-13's "email the invoice to the guest" (StripeGateway).
 *
 * Dispatched once the transaction it happened in commits, so a change that
 * rolls back notifies nobody. WriteNotifications turns it into the feed.
 */
class InvoiceSent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Booking $booking, public string $email) {}
}
