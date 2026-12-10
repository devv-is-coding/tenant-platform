<?php

namespace App\Actions\Chat;

use App\Actions\Customers\CustomerAccountSync;
use App\Enums\AuditAction;
use App\Enums\ChatRequestStatus;
use App\Events\ChatRequested;
use App\Exceptions\ApiException;
use App\Exceptions\FirebaseUnavailableException;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * A customer asking to chat with the agency's staff (CP-16).
 *
 * Staff need to know who they are talking to and how to call back, so the
 * customer's name and contact number must be filled in first. One open chat
 * per customer: the table's unique open slot holds that even when two
 * requests race. The customer's Firebase user is made first if they have
 * none, since Firestore lets them into the chat by it.
 */
class RequestChatAction
{
    public function __construct(
        private AuditRecorder $auditRecorder,
        private CustomerAccountSync $accounts,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ApiException
     * @throws FirebaseUnavailableException
     */
    public function handle(User $customer, string $message): ChatRequest
    {
        Gate::forUser($customer)->authorize('create', ChatRequest::class);

        $missing = array_keys(array_filter([
            'first_name' => blank($customer->first_name),
            'last_name' => blank($customer->last_name),
            'contact_number' => blank($customer->contact_number),
        ]));

        if ($missing !== []) {
            throw new ApiException(422, 'profile_incomplete', __('Add your name and contact number to your profile first, so the agency knows who they are talking to.'), ['missing' => $missing]);
        }

        if (ChatRequest::query()->open()->where('customer_id', $customer->id)->exists()) {
            throw $this->alreadyOpen();
        }

        $this->accounts->ensureFirebaseUser($customer);

        try {
            $chat = DB::transaction(function () use ($customer, $message): ChatRequest {
                $chat = ChatRequest::query()->create([
                    'customer_id' => $customer->id,
                    'open_for_customer_id' => $customer->id,
                    'opening_message' => trim($message),
                    'status' => ChatRequestStatus::Waiting,
                ]);

                $this->auditRecorder->recordTenantEvent(AuditAction::ChatRequested, $customer, __(':name asked to chat.', ['name' => $customer->full_name]), subject: $chat);

                return $chat;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->alreadyOpen();
        }

        ChatRequested::dispatch($chat);
        SyncChatHeader::dispatch($chat)->afterCommit();

        return $chat;
    }

    private function alreadyOpen(): ApiException
    {
        return new ApiException(409, 'chat_already_open', __('You already have a chat open with the agency.'));
    }
}
