<?php

namespace App\Actions\Customers;

use App\Enums\AuditAction;
use App\Enums\CustomerTransferStatus;
use App\Exceptions\ApiException;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;

/**
 * A customer asking, from the new agency's app, to move to it (CU-3), and
 * withdrawing that request. The agency they are leaving decides
 * (ReleaseCustomerTransferAction). One request may be pending per customer:
 * the central `pending_for_user_id` slot holds that even when two requests
 * race.
 *
 * Both steps are recorded in the new agency's log with no actor, since the
 * customer is not yet one of its users; the context names them by id.
 */
class RequestCustomerTransferAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Ask to move the customer to the agency they are asking from. Asking
     * again while the same request is pending returns that request, so an
     * app that lost track of it can pick it up again.
     *
     * @return array{transfer: CustomerTransfer, created: bool}
     *
     * @throws ApiException for a customer already with the agency, or with a
     *                      request pending to another agency
     */
    public function request(User $customer, Tenant $toTenant): array
    {
        if ($customer->tenant_id === $toTenant->id) {
            throw new ApiException(409, 'already_with_this_agency', __('You are already a customer of this agency. Sign in instead.'));
        }

        $pending = CustomerTransfer::query()->where('pending_for_user_id', $customer->id)->first();

        if ($pending !== null) {
            return $pending->to_tenant_id === $toTenant->id
                ? ['transfer' => $pending, 'created' => false]
                : throw $this->alreadyPending();
        }

        try {
            $transfer = CustomerTransfer::query()->create([
                'user_id' => $customer->id,
                'pending_for_user_id' => $customer->id,
                'from_tenant_id' => $customer->tenant_id,
                'to_tenant_id' => $toTenant->id,
                'status' => CustomerTransferStatus::Pending,
                'requested_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw $this->alreadyPending();
        }

        $this->auditRecorder->recordTenantEvent(
            AuditAction::CustomerTransferRequested,
            null,
            __(':customer asked to move here from :from.', ['customer' => $customer->full_name, 'from' => $transfer->fromTenant?->name]),
            subject: $transfer,
            context: ['user_id' => $customer->id, 'from_tenant_id' => $transfer->from_tenant_id],
        );

        return ['transfer' => $transfer, 'created' => true];
    }

    /**
     * Withdraw a pending request. The customer stays with their agency.
     *
     * @throws ApiException for a request already decided or withdrawn
     */
    public function cancel(User $customer, CustomerTransfer $transfer): CustomerTransfer
    {
        Gate::forUser($customer)->authorize('view', $transfer);

        $cancelled = CustomerTransfer::query()
            ->whereKey($transfer->id)
            ->where('status', CustomerTransferStatus::Pending)
            ->update([
                'status' => CustomerTransferStatus::Cancelled,
                'pending_for_user_id' => null,
                'decided_at' => now(),
            ]);

        if ($cancelled !== 1) {
            throw new ApiException(409, 'transfer_already_decided', __('This request has already been decided or withdrawn.'));
        }

        $this->auditRecorder->recordTenantEvent(
            AuditAction::CustomerTransferCancelled,
            null,
            __(':customer withdrew their request to move here.', ['customer' => $customer->full_name]),
            subject: $transfer,
            context: ['user_id' => $customer->id, 'from_tenant_id' => $transfer->from_tenant_id],
        );

        return $transfer->refresh();
    }

    private function alreadyPending(): ApiException
    {
        return new ApiException(409, 'transfer_already_pending', __('You already asked to move to another agency. Wait for its answer, or withdraw it there.'));
    }
}
