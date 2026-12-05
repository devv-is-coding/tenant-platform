<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A user's password was changed. Dispatched by ResetUserPassword (a reset
 * through the forgotten-password link) and, once it exists, by the customer
 * API's password endpoint (CP-9).
 *
 * Dispatched once the transaction it happened in commits, so a change that
 * rolls back notifies nobody. WriteNotifications turns it into the feed,
 * which exists only inside an agency.
 */
class PasswordChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public User $user) {}
}
