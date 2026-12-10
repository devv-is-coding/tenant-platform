<?php

namespace App\Actions\Chat;

use App\Enums\AuditAction;
use App\Enums\ChatRequestStatus;
use App\Exceptions\ApiException;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * A customer withdrawing a chat request nobody has taken yet (CP-16). Once
 * someone has, it is closed instead. Its open slot is freed.
 */
class CancelChatAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * @throws AuthorizationException
     * @throws ApiException
     */
    public function handle(User $customer, ChatRequest $chat): ChatRequest
    {
        Gate::forUser($customer)->authorize('cancel', $chat);

        $cancelled = ChatRequest::query()
            ->whereKey($chat->id)
            ->where('status', ChatRequestStatus::Waiting)
            ->update([
                'status' => ChatRequestStatus::Cancelled,
                'open_for_customer_id' => null,
                'closed_by' => $customer->id,
                'closed_at' => now(),
            ]);

        if ($cancelled !== 1) {
            throw new ApiException(409, 'chat_already_taken', __('Someone at the agency has just taken this chat. Close it instead.'));
        }

        $chat->refresh();

        $this->auditRecorder->recordTenantEvent(AuditAction::ChatCancelled, $customer, __(':name withdrew their chat request.', ['name' => $customer->full_name]), subject: $chat);

        SyncChatHeader::dispatch($chat)->afterCommit();

        return $chat;
    }
}
