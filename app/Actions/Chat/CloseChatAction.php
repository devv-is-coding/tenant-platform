<?php

namespace App\Actions\Chat;

use App\Enums\AuditAction;
use App\Enums\ChatRequestStatus;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Ending an open chat (CP-16): by the customer, the member of staff who took
 * it, or a Manager or the Admin. Its open slot is freed, so the customer can
 * ask again, and Firestore stops taking messages once the header follows.
 * The messages stay, readable.
 */
class CloseChatAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, ChatRequest $chat): ChatRequest
    {
        Gate::forUser($actor)->authorize('close', $chat);

        $closed = ChatRequest::query()
            ->whereKey($chat->id)
            ->whereIn('status', [ChatRequestStatus::Waiting, ChatRequestStatus::Active])
            ->update([
                'status' => ChatRequestStatus::Closed,
                'open_for_customer_id' => null,
                'closed_by' => $actor->id,
                'closed_at' => now(),
            ]);

        if ($closed !== 1) {
            throw ValidationException::withMessages(['chat' => __('This chat has already ended.')]);
        }

        $chat->refresh();

        $this->auditRecorder->recordTenantEvent(AuditAction::ChatClosed, $actor, __(':name ended the chat.', ['name' => $actor->full_name]), subject: $chat);

        SyncChatHeader::dispatch($chat)->afterCommit();

        return $chat;
    }
}
