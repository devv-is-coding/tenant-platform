<?php

namespace App\Actions\Customers;

use App\Enums\AuditAction;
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
 * email finds no account to sign in to.
 */
class DeleteCustomerAccountAction
{
    public function __construct(
        private AuditRecorder $auditRecorder,
        private FirebaseAccounts $firebase,
    ) {}

    public function handle(User $customer): void
    {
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
