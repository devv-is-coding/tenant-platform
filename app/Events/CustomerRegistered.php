<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer signed up in the agency's app: dispatched by CustomerAccountSync
 * for an API sign-up, or the first sign-in of a Firebase or Google account.
 *
 * Dispatched once the transaction it happened in commits, so a change that
 * rolls back notifies nobody. WriteNotifications turns it into the feed.
 */
class CustomerRegistered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public User $customer) {}
}
