<?php

namespace App\Actions\Customers;

use App\Concerns\PicksFreeUsernames;
use App\Enums\Role;
use App\Events\CustomerRegistered;
use App\Exceptions\ApiException;
use App\Exceptions\FirebaseEmailInUseException;
use App\Exceptions\FirebaseUnavailableException;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Firebase\FirebaseAccounts;
use App\Services\Firebase\FirebaseIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signs customers up and in, keeping their account here and in Firebase
 * Authentication in step.
 *
 * Firebase is asked first about a password, so a reset done through
 * Firebase's email works here too and the old password stops working; the
 * hash kept here is only the fallback while Firebase cannot be reached. A
 * Firebase user is never overwritten from here: an email Firebase already
 * has signs in instead of signing up. A customer belongs to one agency, and
 * staff never sign in through the customer API.
 */
class CustomerAccountSync
{
    use PicksFreeUsernames;

    public function __construct(private FirebaseAccounts $firebase) {}

    /**
     * Sign up a new customer of the current agency, here and in Firebase.
     *
     * @param  array{first_name: string, middle_name?: string|null, last_name: string, contact_number?: string|null, email: string, password: string}  $input
     *
     * @throws ApiException
     * @throws FirebaseUnavailableException
     */
    public function register(array $input): User
    {
        if ($this->firebase->findByEmail($input['email']) !== null) {
            throw $this->emailInUse();
        }

        $customer = DB::transaction(function () use ($input): User {
            $customer = User::create([
                'username' => $this->freeUsername($input['email']),
                'email' => $input['email'],
                'password' => $input['password'],
                'first_name' => $input['first_name'],
                'middle_name' => ($input['middle_name'] ?? null) ?: null,
                'last_name' => $input['last_name'],
                'contact_number' => ($input['contact_number'] ?? null) ?: null,
                'role' => Role::Customer,
                'tenant_id' => tenant()?->getTenantKey(),
                'is_active' => true,
            ]);

            try {
                $identity = $this->firebase->createUser($customer->email, $input['password'], $customer->full_name);
            } catch (FirebaseEmailInUseException) {
                throw $this->emailInUse();
            }

            $customer->forceFill(['firebase_uid' => $identity->uid])->save();

            return $customer;
        });

        $this->sendVerificationEmail($customer);

        CustomerRegistered::dispatch($customer);

        return $customer;
    }

    /**
     * Sign a customer in with their email and password.
     *
     * @throws ApiException
     */
    public function signIn(string $email, string $password): User
    {
        $account = User::query()->where('email', $email)->first();

        if ($account !== null && $account->role !== Role::Customer) {
            throw $this->invalidCredentials();
        }

        try {
            $identity = $this->firebase->verifyPassword($email, $password);
        } catch (FirebaseUnavailableException) {
            return $this->signInWhileFirebaseIsDown($account, $password);
        }

        if ($identity === null) {
            return $this->signInWithoutFirebaseMatch($account, $email, $password);
        }

        $account = $this->linkedTo($identity) ?? $account;

        if ($account === null) {
            return $this->createFrom($identity, $password);
        }

        $this->ensureMaySignIn($account);

        if (! Hash::check($password, $account->password)) {
            $account->password = $password;
        }

        return $this->followFirebase($account, $identity);
    }

    /**
     * The customer an email and password belong to, whichever agency they
     * belong to: for asking to move to another agency, where signing in is
     * refused because the account is another agency's. The password kept
     * here is tried first, then Firebase's, which a reset may have changed.
     * Nothing is changed or created.
     *
     * @throws ApiException
     * @throws FirebaseUnavailableException
     */
    public function provenCustomer(string $email, string $password): User
    {
        $account = User::query()->where('email', $email)->where('role', Role::Customer)->first();

        if ($account === null) {
            throw $this->invalidCredentials();
        }

        if (! Hash::check($password, $account->password) && $this->firebase->verifyPassword($email, $password) === null) {
            throw $this->invalidCredentials();
        }

        return $this->activeOrRefused($account);
    }

    /**
     * The customer a verified Firebase or Google sign-in belongs to, for the
     * same purpose: the account already linked to it, or the one with its
     * email once Firebase has verified that email. Nothing is created.
     *
     * @throws ApiException
     */
    public function provenCustomerFromFirebase(FirebaseIdentity $identity): User
    {
        $account = $this->linkedTo($identity);

        if ($account === null && $identity->email !== null && $identity->emailVerified) {
            $account = User::query()->where('email', $identity->email)->first();
        }

        if ($account === null || $account->role !== Role::Customer || $identity->disabled) {
            throw $this->invalidCredentials();
        }

        return $this->activeOrRefused($account);
    }

    /**
     * @throws ApiException
     */
    private function activeOrRefused(User $account): User
    {
        if (! $account->is_active) {
            throw $this->accountInactive();
        }

        return $account;
    }

    /**
     * Find or create the customer a verified Firebase or Google sign-in belongs to.
     *
     * @throws ApiException
     */
    public function fromFirebase(FirebaseIdentity $identity): User
    {
        if ($identity->provider === 'anonymous') {
            throw new ApiException(403, 'anonymous_not_allowed', __('A guest session cannot hold an account. Sign up or sign in first.'));
        }

        if (! $identity->canHoldAnAccount()) {
            throw new ApiException(403, 'provider_not_allowed', __('Sign in with an email and password, or with Google.'));
        }

        if ($identity->disabled) {
            throw $this->accountInactive();
        }

        $account = $this->linkedTo($identity);

        if ($account === null && $identity->email !== null) {
            $account = User::query()->where('email', $identity->email)->first();

            if ($account !== null && ! $identity->emailVerified) {
                throw new ApiException(409, 'email_not_verified', __('Verify your email first: an account with this email already exists.'));
            }
        }

        if ($account === null) {
            return $this->createFrom($identity, Str::password(32));
        }

        if ($account->role !== Role::Customer) {
            throw new ApiException(403, 'account_not_allowed', __('This account cannot sign in to the app.'));
        }

        $this->ensureMaySignIn($account);

        return $this->followFirebase($account, $identity);
    }

    /**
     * Bring the account here in line with its Firebase user and save it: the
     * link, the email verification, and an email changed in the app through
     * Firebase (unless another account here already has that email).
     */
    public function followFirebase(User $account, FirebaseIdentity $identity): User
    {
        $account->firebase_uid = $identity->uid;

        $firebaseEmail = $identity->email;

        $emailChanged = $firebaseEmail !== null
            && strcasecmp($firebaseEmail, $account->email) !== 0
            && ! User::withTrashed()->where('email', $firebaseEmail)->whereKeyNot($account->getKey())->exists();

        if ($emailChanged) {
            $account->email = $firebaseEmail;
            $account->email_verified_at = null;
        }

        if ($identity->emailVerified && $account->email_verified_at === null) {
            $account->forceFill(['email_verified_at' => now()]);
        }

        $account->save();

        return $account;
    }

    /**
     * Re-read the customer's Firebase user, so a verification or an email
     * change done in the app shows here. Unchanged while Firebase is down.
     */
    public function refresh(User $customer): User
    {
        if ($customer->firebase_uid === null) {
            return $customer;
        }

        try {
            $identity = $this->firebase->find($customer->firebase_uid);
        } catch (FirebaseUnavailableException) {
            return $customer;
        }

        return $identity === null ? $customer : $this->followFirebase($customer, $identity);
    }

    /**
     * The customer's Firebase user, made from the account here when they have
     * none yet: a walk-in guest, or one whose Firebase user was deleted. A
     * Firebase user that already has the email is linked once its email is
     * verified.
     *
     * @return string the Firebase uid
     *
     * @throws FirebaseUnavailableException
     */
    public function ensureFirebaseUser(User $customer, ?string $password = null): string
    {
        $linked = $customer->firebase_uid === null ? null : $this->firebase->find($customer->firebase_uid);

        if ($linked !== null) {
            return $linked->uid;
        }

        $existing = $this->firebase->findByEmail($customer->email);

        if ($existing !== null && ! $existing->emailVerified) {
            return $existing->uid;
        }

        $identity = $existing
            ?? $this->firebase->createUser($customer->email, $password ?? Str::password(32), $customer->full_name, $customer->email_verified_at !== null);

        $customer->forceFill(['firebase_uid' => $identity->uid])->save();

        return $identity->uid;
    }

    /**
     * Change the customer's password here and in Firebase, once the current
     * one is proven. Firebase is asked about the current password; the one
     * kept here counts only when Firebase has lost the user.
     *
     * @throws ValidationException
     * @throws FirebaseUnavailableException
     */
    public function changePassword(User $customer, string $currentPassword, string $newPassword): void
    {
        $proven = $this->firebase->verifyPassword($customer->email, $currentPassword) !== null
            || (Hash::check($currentPassword, $customer->password) && $this->firebase->findByEmail($customer->email) === null);

        if (! $proven) {
            throw ValidationException::withMessages(['current_password' => __('The password is incorrect.')]);
        }

        $uid = $this->ensureFirebaseUser($customer, $newPassword);
        $this->firebase->updatePassword($uid, $newPassword);

        $customer->password = $newPassword;
        $customer->save();
    }

    /**
     * Firebase cannot be reached: the password kept here decides.
     */
    private function signInWhileFirebaseIsDown(?User $account, string $password): User
    {
        if ($account === null || ! Hash::check($password, $account->password)) {
            throw $this->invalidCredentials();
        }

        $this->ensureMaySignIn($account);

        return $account;
    }

    /**
     * Firebase does not take the password. When it has no such user at all
     * (deleted there) and the password kept here matches, the Firebase user
     * is made again from ours; otherwise the password is wrong.
     */
    private function signInWithoutFirebaseMatch(?User $account, string $email, string $password): User
    {
        if ($account === null || ! Hash::check($password, $account->password) || $this->firebase->findByEmail($email) !== null) {
            throw $this->invalidCredentials();
        }

        $this->ensureMaySignIn($account);

        try {
            $identity = $this->firebase->createUser($account->email, $password, $account->full_name, $account->email_verified_at !== null);
        } catch (FirebaseEmailInUseException) {
            throw $this->invalidCredentials();
        }

        $account->forceFill(['firebase_uid' => $identity->uid])->save();

        return $account;
    }

    /**
     * Create the customer for a Firebase user this agency has not seen.
     * Refused while the agency is read-only: signing in stays open then, but
     * this is a sign-up.
     *
     * @throws ApiException
     */
    private function createFrom(FirebaseIdentity $identity, string $password): User
    {
        $agency = tenant();

        if ($agency instanceof Tenant && $agency->status->isReadOnly()) {
            throw new ApiException(403, 'agency_read_only', $agency->status->readOnlyNotice());
        }

        if ($identity->email === null) {
            throw new ApiException(422, 'email_required', __('The account needs an email address.'));
        }

        if (User::onlyTrashed()->where('email', $identity->email)->exists()) {
            throw new ApiException(409, 'account_deleted', __('The account with this email was deleted. Contact the agency to have it restored.'));
        }

        [$firstName, $lastName] = $this->namesFrom($identity);

        $customer = User::create([
            'username' => $this->freeUsername($identity->email),
            'email' => $identity->email,
            'firebase_uid' => $identity->uid,
            'password' => $password,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'role' => Role::Customer,
            'tenant_id' => tenant()?->getTenantKey(),
            'is_active' => true,
        ]);

        if ($identity->emailVerified) {
            $customer->forceFill(['email_verified_at' => now()])->save();
        }

        CustomerRegistered::dispatch($customer);

        return $customer;
    }

    /**
     * The account already linked to this Firebase user, if any.
     */
    private function linkedTo(FirebaseIdentity $identity): ?User
    {
        return User::query()->where('firebase_uid', $identity->uid)->first();
    }

    /**
     * Refuse an account that is someone else's to sign in to here: another
     * agency's customer, or a deactivated one. Asked only once the password
     * or token is proven, so a stranger learns nothing about the email.
     *
     * @throws ApiException
     */
    private function ensureMaySignIn(User $account): void
    {
        if ($account->tenant_id !== tenant()?->getTenantKey()) {
            throw new ApiException(409, 'account_belongs_to_another_agency', __('This account belongs to another agency. Sign in through that agency\'s app.'));
        }

        if (! $account->is_active) {
            throw $this->accountInactive();
        }
    }

    /**
     * Split a Firebase display name into first and last names: the last word
     * is the last name. With no display name, the email's local part.
     *
     * @return array{string, string}
     */
    private function namesFrom(FirebaseIdentity $identity): array
    {
        $name = trim((string) $identity->displayName);

        if ($name === '') {
            return [Str::before((string) $identity->email, '@'), ''];
        }

        return str_contains($name, ' ')
            ? [Str::beforeLast($name, ' '), Str::afterLast($name, ' ')]
            : [$name, ''];
    }

    /**
     * Ask Firebase to send its verification email; a sign-up still succeeds
     * when it cannot, and the customer can ask for it again.
     */
    private function sendVerificationEmail(User $customer): void
    {
        try {
            $this->firebase->sendEmailVerification($customer->email);
        } catch (FirebaseUnavailableException $exception) {
            report($exception);
        }
    }

    private function emailInUse(): ApiException
    {
        return new ApiException(409, 'email_in_use', __('This email already has an account. Sign in instead.'));
    }

    private function invalidCredentials(): ApiException
    {
        return new ApiException(401, 'invalid_credentials', __('These credentials do not match our records.'));
    }

    private function accountInactive(): ApiException
    {
        return new ApiException(403, 'account_inactive', __('This account has been deactivated.'));
    }
}
