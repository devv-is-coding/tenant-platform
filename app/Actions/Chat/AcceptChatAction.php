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
 * A member of staff taking a waiting chat (CP-16). When two take it at once,
 * one wins: the change only applies while the chat is still waiting, a
 * conditional update the database decides (a row lock would not hold on
 * SQLite, ROADMAP F1), and the other is told someone else took it.
 */
class AcceptChatAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $staff, ChatRequest $chat): ChatRequest
    {
        Gate::forUser($staff)->authorize('accept', $chat);

        $taken = ChatRequest::query()
            ->whereKey($chat->id)
            ->where('status', ChatRequestStatus::Waiting)
            ->update([
                'status' => ChatRequestStatus::Active,
                'accepted_by' => $staff->id,
                'accepted_at' => now(),
            ]);

        if ($taken !== 1) {
            throw ValidationException::withMessages(['chat' => __('Someone else took this chat.')]);
        }

        $chat->refresh();

        $this->auditRecorder->recordTenantEvent(AuditAction::ChatAccepted, $staff, __(':name took the chat.', ['name' => $staff->full_name]), subject: $chat);

        SyncChatHeader::dispatch($chat)->afterCommit();

        return $chat;
    }
}
