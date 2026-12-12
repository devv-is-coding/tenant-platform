<?php

namespace App\Concerns;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * For the customer API's controllers: the signed-in customer, and their own
 * bookings by reference. Another customer's reference is not found, so
 * nothing is revealed about it.
 */
trait ResolvesCustomerBookings
{
    protected function customer(Request $request): User
    {
        $customer = $request->user();
        abort_unless($customer instanceof User, 401);

        return $customer;
    }

    protected function ownBooking(Request $request, string $reference): Booking
    {
        return $this->ownBookings($this->customer($request))->where('reference', $reference)->firstOrFail();
    }

    /**
     * @return Builder<Booking>
     */
    protected function ownBookings(User $customer): Builder
    {
        return Booking::query()->where('customer_id', $customer->id);
    }
}
