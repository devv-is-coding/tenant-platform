<?php

namespace App\Events;

use App\Models\ChatRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer asked to chat with the agency's staff. Dispatched once the
 * transaction it happened in commits, so a request that rolls back notifies
 * nobody. WriteNotifications tells the agency's active staff.
 */
class ChatRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public ChatRequest $chat) {}
}
