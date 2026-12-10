<?php

namespace App\Jobs;

use App\Models\ChatRequest;
use App\Services\Chat\FirestoreChats;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Copies a chat's header to Firestore after it changes (CP-16), so its
 * security rules let the right people read and post.
 *
 * Queued after the change commits, so accepting or closing a chat never
 * waits on Firestore, nor fails when it is down: the job retries instead.
 * It reads the chat as it stands when it runs, so one pending copy per chat
 * is enough; a change made while one runs queues the next. Dispatched inside
 * the agency, which the queue restores (QueueTenancyBootstrapper).
 */
class SyncChatHeader implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 5;

    /**
     * The seconds to wait before each retry.
     *
     * @var list<int>
     */
    public array $backoff = [10, 30, 60, 120];

    /**
     * A chat deleted before its turn has no header left to copy.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public ChatRequest $chat) {}

    /**
     * One pending copy per chat.
     */
    public function uniqueId(): string
    {
        return $this->chat->public_id;
    }

    public function handle(FirestoreChats $firestore): void
    {
        if (! $firestore->isConfigured()) {
            return;
        }

        $firestore->writeHeader($this->chat->refresh());
    }
}
