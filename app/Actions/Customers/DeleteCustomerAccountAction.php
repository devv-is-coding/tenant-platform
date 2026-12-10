<?php

namespace App\Actions\Customers;

use App\Actions\Chat\CloseChatAction;
use App\Enums\AuditAction;
use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Firebase\FirebaseAccounts;
use Throwable;

/**
 * A customer deleting their own account from the agency's app.
 *
 * The account is soft-deleted, as every deletion is, so its email cannot sign
 * up again until the row is purged; every token it holds stops working at
 * once. Its Firebase user is deleted too, but a Firebase failure is only
 * reported: the account here is gone either way, and a sign-in with that
 * email finds no account to sign in to. A chat they have open with the
 * agency is ended first, so staff are not left talking to nobody.
 */
class DeleteCustomerAccountAction
{
    public function __construct(
        private AuditRecorder $auditRecorder,
        private FirebaseAccounts $firebase,
        private CloseChatAction $closeChat,
    ) {}

    public function handle(User $customer): void
    {
        $openChat = ChatRequest::query()->open()->where('customer_id', $customer->id)->first();

        if ($openChat !== null) {
            $this->closeChat->handle($customer, $openChat);
        }

        $customer->getConnection()->transaction(function () use ($customer): void {
            $customer->tokens()->delete();
            $customer->delete();
        });

        $this->auditRecorder->recordTenantEvent(
            AuditAction::UserDeleted,
            $customer,
            __(':name deleted their account from the app.', ['name' => $customer->full_name]),
            subject: $customer,
        );

        if ($customer->firebase_uid === null) {
            return;
        }

        try {
            $this->firebase->deleteUser($customer->firebase_uid);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
