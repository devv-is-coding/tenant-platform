<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Customers\CustomerAccountSync;
use App\Actions\Customers\DeleteCustomerAccountAction;
use App\Concerns\PasswordValidationRules;
use App\Enums\AuditAction;
use App\Exceptions\ApiException;
use App\Exceptions\FirebaseUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateMeRequest;
use App\Http\Resources\V1\MeResource;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Firebase\FirebaseAccounts;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in customer's own account: details, password, verification
 * email, signing out and deleting it. Every change reaches Firebase too.
 */
class MeController extends Controller
{
    use PasswordValidationRules;

    public function __construct(
        private CustomerAccountSync $accounts,
        private FirebaseAccounts $firebase,
        private AuditRecorder $auditRecorder,
    ) {}

    /**
     * The account, after re-reading Firebase for a verification or email change made in the app.
     */
    public function show(Request $request): MeResource
    {
        return MeResource::make($this->accounts->refresh($this->customer($request)));
    }

    public function update(UpdateMeRequest $request): MeResource
    {
        $customer = $this->customer($request);
        $customer->fill($request->validated());
        $changes = $customer->getDirty();
        $customer->save();

        if ($changes !== []) {
            $this->auditRecorder->recordTenantEvent(
                AuditAction::UserProfileUpdated,
                $customer,
                __(':name updated their details in the app.', ['name' => $customer->full_name]),
                changes: $changes,
                subject: $customer,
            );
        }

        $this->renameInFirebase($customer, $changes);

        return MeResource::make($customer);
    }

    public function updatePassword(Request $request): Response
    {
        $input = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => $this->passwordRules(),
        ]);
        $customer = $this->customer($request);

        $this->accounts->changePassword($customer, $input['current_password'], $input['password']);

        $this->auditRecorder->recordTenantEvent(
            AuditAction::AuthPasswordReset,
            $customer,
            __(':name changed their password in the app.', ['name' => $customer->full_name]),
            subject: $customer,
        );

        return response()->noContent();
    }

    /**
     * Ask Firebase to send its verification email again.
     */
    public function sendVerificationEmail(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        if ($this->accounts->refresh($customer)->email_verified_at !== null) {
            throw new ApiException(409, 'email_already_verified', __('Your email is already verified.'));
        }

        $this->accounts->ensureFirebaseUser($customer);
        $this->firebase->sendEmailVerification($customer->email);

        return response()->json(['data' => ['message' => __('A new verification link has been sent to your email.')]], 202);
    }

    /**
     * Sign out this device: the token the request came with stops working.
     */
    public function logout(Request $request): Response
    {
        $customer = $this->customer($request);
        $token = $customer->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        $this->auditRecorder->recordTenantEvent(
            AuditAction::AuthLogout,
            $customer,
            __(':name signed out of the app.', ['name' => $customer->full_name]),
            subject: $customer,
            context: ['scope' => 'device'],
        );

        return response()->noContent();
    }

    public function destroy(Request $request, DeleteCustomerAccountAction $deleteAccount): Response
    {
        $deleteAccount->handle($this->customer($request));

        return response()->noContent();
    }

    /**
     * @throws AuthenticationException
     */
    private function customer(Request $request): User
    {
        $customer = $request->user();

        if (! $customer instanceof User) {
            throw new AuthenticationException;
        }

        return $customer;
    }

    /**
     * Keep the Firebase display name in step with a changed name. Only a
     * label there, so a Firebase failure is reported, not shown.
     *
     * @param  array<string, mixed>  $changes
     */
    private function renameInFirebase(User $customer, array $changes): void
    {
        $nameChanged = array_intersect_key($changes, array_flip(['first_name', 'middle_name', 'last_name'])) !== [];

        if (! $nameChanged || $customer->firebase_uid === null) {
            return;
        }

        try {
            $this->firebase->updateProfile($customer->firebase_uid, $customer->full_name);
        } catch (FirebaseUnavailableException $exception) {
            report($exception);
        }
    }
}
