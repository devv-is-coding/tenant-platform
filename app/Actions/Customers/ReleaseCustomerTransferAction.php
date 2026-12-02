<?php

namespace App\Actions\Customers;

use App\Concerns\RunsInTenant;
use App\Enums\AuditAction;
use App\Enums\CustomerTransferStatus;
use App\Models\CustomerTransfer;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\CustomerTransferDecided;
use App\Services\Audit\AuditRecorder;
use App\Services\Customer\OpenBusinessCheck;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The old agency's decision on a customer's request to move to another
 * agency (TM-5): release them, or decline with a reason. Only the agency they
 * are leaving decides, because they may still owe it money or travel; a
 * closed agency has nobody left to decide, so the super admin may release its
 * customers on its behalf, and only while it is Closed (SA-12).
 *
 * The profile moves; the history does not. Bookings, payments, reviews and
 * check-ins stay in the old agency's database, untouched, and are there again
 * if the customer ever transfers back.
 */
class ReleaseCustomerTransferAction
{
    use RunsInTenant;

    public function __construct(
        private AuditRecorder $auditRecorder,
        private OpenBusinessCheck $openBusiness,
    ) {}

    /**
     * Release the customer to the agency they asked to move to.
     *
     * Under the customer's row lock, the open-business check runs again in the
     * old agency's database, so nothing opened since the page loaded slips
     * through. Then `users.tenant_id` moves, and every token the customer
     * holds is revoked: the old agency's app signs them out.
     *
     * @throws ValidationException for a request already decided, a customer who
     *                             no longer belongs to the agency, an agency to move to that is
     *                             gone, or open business with the agency
     */
    public function release(User $actor, CustomerTransfer $transfer): CustomerTransfer
    {
        $fromTenant = $transfer->fromTenant()->firstOrFail();
        $onBehalfOfClosedAgency = $actor->isSuperAdmin();

        if ($onBehalfOfClosedAgency) {
            Gate::forUser($actor)->authorize('releaseCustomers', $fromTenant);
        } else {
            Gate::forUser($actor)->authorize('decide', $transfer);
        }

        [$released, $customer] = $transfer->getConnection()->transaction(function () use ($actor, $transfer, $fromTenant, $onBehalfOfClosedAgency): array {
            $locked = $this->lockPending($transfer, 'transfer');
            $customer = User::withTrashed()->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();

            if ($customer->tenant_id !== $locked->from_tenant_id) {
                throw ValidationException::withMessages(['transfer' => __('This customer no longer belongs to the agency. Decline the request instead.')]);
            }

            $toTenant = $locked->toTenant;

            if (! $toTenant instanceof Tenant || $toTenant->trashed()) {
                throw ValidationException::withMessages(['transfer' => __('The agency the customer asked to move to is deleted. Decline the request instead.')]);
            }

            $open = $this->runInTenant($fromTenant, fn (): array => $this->openBusiness->for($customer->id));

            if ($open !== []) {
                throw ValidationException::withMessages(['transfer' => __(':customer cannot leave yet. :open', [
                    'customer' => $customer->full_name,
                    'open' => implode(' ', $open),
                ])]);
            }

            $customer->forceFill(['tenant_id' => $toTenant->id])->save();

            $revokedTokens = PersonalAccessToken::query()
                ->where('tokenable_type', $customer->getMorphClass())
                ->where('tokenable_id', $customer->id)
                ->delete();

            $locked->update([
                'pending_for_user_id' => null,
                'status' => CustomerTransferStatus::Released,
                'decided_by' => $actor->id,
                'decided_at' => now(),
            ]);

            $description = __(':customer released to :to.', ['customer' => $customer->full_name, 'to' => $toTenant->name]);
            $context = ['user_id' => $customer->id, 'to_tenant_id' => $toTenant->id, 'revoked_tokens' => $revokedTokens];

            $this->auditRecorder->recordPlatformEvent(AuditAction::CustomerTransferReleased, $actor, $fromTenant, $description, subject: $locked, context: $context);

            if ($onBehalfOfClosedAgency) {
                $this->auditRecorder->recordTenantLifecycleNotice(AuditAction::TenantCustomerReleased, $actor, $fromTenant, $description);
            } else {
                $this->auditRecorder->recordTenantEvent(AuditAction::CustomerTransferReleased, $actor, $description, subject: $locked, context: $context);
            }

            return [$locked, $customer];
        });

        $customer->notify(new CustomerTransferDecided($released));

        return $released;
    }

    /**
     * Decline the request, with a reason the customer is emailed. They stay
     * with the agency.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException for a missing reason, or a request already decided
     */
    public function decline(User $actor, CustomerTransfer $transfer, array $input): CustomerTransfer
    {
        Gate::forUser($actor)->authorize('decide', $transfer);

        $validated = Validator::make($input, ['decline_reason' => ['required', 'string', 'max:1000']], [
            'decline_reason.required' => __('Tell the customer why they cannot move yet.'),
        ])->validate();

        $declined = $transfer->getConnection()->transaction(function () use ($actor, $transfer, $validated): CustomerTransfer {
            $locked = $this->lockPending($transfer, 'decline_reason');

            $locked->update([
                'pending_for_user_id' => null,
                'status' => CustomerTransferStatus::Declined,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decline_reason' => trim($validated['decline_reason']),
            ]);

            $this->auditRecorder->recordTenantEvent(AuditAction::CustomerTransferDeclined, $actor, $locked->decline_reason, subject: $locked, context: [
                'user_id' => $locked->user_id,
                'to_tenant_id' => $locked->to_tenant_id,
            ]);

            return $locked;
        });

        $declined->customer?->notify(new CustomerTransferDecided($declined));

        return $declined;
    }

    /**
     * Lock the request and refuse one already decided or cancelled, so two
     * people acting at once cannot both decide it.
     *
     * @throws ValidationException
     */
    private function lockPending(CustomerTransfer $transfer, string $errorKey): CustomerTransfer
    {
        $locked = CustomerTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== CustomerTransferStatus::Pending) {
            throw ValidationException::withMessages([$errorKey => __('This request has already been decided.')]);
        }

        return $locked;
    }
}
