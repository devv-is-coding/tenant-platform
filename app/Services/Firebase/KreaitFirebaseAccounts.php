<?php

namespace App\Services\Firebase;

use App\Exceptions\FirebaseEmailInUseException;
use App\Exceptions\FirebaseUnavailableException;
use App\Exceptions\InvalidFirebaseTokenException;
use Closure;
use InvalidArgumentException;
use Kreait\Firebase\Auth\SignIn\FailedToSignIn;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\ApiConnectionFailed;
use Kreait\Firebase\Exception\Auth\EmailExists;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Throwable;

/**
 * The FirebaseAccounts gateway over the kreait Firebase Admin SDK.
 *
 * The SDK is built only on first use, so an environment without Firebase
 * credentials boots and serves every page that does not need it.
 */
class KreaitFirebaseAccounts implements FirebaseAccounts
{
    private ?Auth $auth = null;

    /**
     * @param  Closure(): Auth  $makeAuth
     */
    public function __construct(private readonly Closure $makeAuth) {}

    public function verifyIdToken(string $idToken): FirebaseIdentity
    {
        try {
            $token = $this->auth()->verifyIdToken($this->filled($idToken), checkIfRevoked: true);
        } catch (FailedToVerifyToken|RevokedIdToken|InvalidArgumentException $exception) {
            $this->throwIfUnreachable($exception->getPrevious());

            throw new InvalidFirebaseTokenException($exception->getMessage(), previous: $exception);
        }

        /** @var array{sign_in_provider?: string} $firebase */
        $firebase = (array) $token->claims()->get('firebase', []);
        $uid = $this->filled((string) $token->claims()->get('sub'));

        return $this->identityFor(
            $this->call(fn (): UserRecord => $this->auth()->getUser($uid)),
            $firebase['sign_in_provider'] ?? 'password',
        );
    }

    public function signInWithGoogleIdToken(string $googleIdToken): FirebaseIdentity
    {
        try {
            $uid = $this->auth()->signInWithIdpIdToken('google.com', $this->filled($googleIdToken))->firebaseUserId();
        } catch (FailedToSignIn|InvalidArgumentException $exception) {
            $this->throwIfUnreachable($exception);

            throw new InvalidFirebaseTokenException($exception->getMessage(), previous: $exception);
        }

        if ($uid === null) {
            throw new InvalidFirebaseTokenException('Firebase did not return a user for the Google token.');
        }

        return $this->identityFor($this->call(fn (): UserRecord => $this->auth()->getUser($uid)), 'google.com');
    }

    public function verifyPassword(string $email, string $password): ?FirebaseIdentity
    {
        try {
            $uid = $this->auth()->signInWithEmailAndPassword($this->filled($email), $this->filled($password))->firebaseUserId();
        } catch (FailedToSignIn $exception) {
            $this->throwIfUnreachable($exception);

            return null;
        } catch (InvalidArgumentException) {
            return null;
        }

        return $uid === null ? null : $this->find($uid);
    }

    public function findByEmail(string $email): ?FirebaseIdentity
    {
        try {
            return $this->identityFor($this->call(fn (): UserRecord => $this->auth()->getUserByEmail($this->filled($email))));
        } catch (UserNotFound|InvalidArgumentException) {
            return null;
        }
    }

    public function find(string $uid): ?FirebaseIdentity
    {
        try {
            return $this->identityFor($this->call(fn (): UserRecord => $this->auth()->getUser($this->filled($uid))));
        } catch (UserNotFound|InvalidArgumentException) {
            return null;
        }
    }

    public function createUser(string $email, string $password, string $displayName, bool $emailVerified = false): FirebaseIdentity
    {
        try {
            $user = $this->call(fn (): UserRecord => $this->auth()->createUser([
                'email' => $email,
                'password' => $password,
                'displayName' => $displayName,
                'emailVerified' => $emailVerified,
            ]));
        } catch (EmailExists $exception) {
            throw new FirebaseEmailInUseException($exception->getMessage(), previous: $exception);
        }

        return $this->identityFor($user, 'password');
    }

    public function updatePassword(string $uid, string $password): void
    {
        $this->call(fn (): UserRecord => $this->auth()->changeUserPassword($this->filled($uid), $this->filled($password)));
    }

    public function updateProfile(string $uid, string $displayName): void
    {
        $this->call(fn (): UserRecord => $this->auth()->updateUser($this->filled($uid), ['displayName' => $displayName]));
    }

    public function deleteUser(string $uid): void
    {
        try {
            $this->call(fn () => $this->auth()->deleteUser($this->filled($uid)));
        } catch (UserNotFound) {
            // Already gone, which is what was asked for.
        }
    }

    public function sendEmailVerification(string $email): void
    {
        $this->call(fn () => $this->auth()->sendEmailVerificationLink($this->filled($email)));
    }

    public function sendPasswordReset(string $email): void
    {
        if ($this->findByEmail($email) === null) {
            return;
        }

        $this->call(fn () => $this->auth()->sendPasswordResetLink($this->filled($email)));
    }

    public function createCustomToken(string $uid, array $claims = []): string
    {
        return $this->call(fn (): string => $this->auth()->createCustomToken($this->filled($uid), $claims)->toString());
    }

    /**
     * The value, which the SDK refuses when empty.
     *
     * @return non-empty-string
     *
     * @throws InvalidArgumentException
     */
    private function filled(string $value): string
    {
        if ($value === '') {
            throw new InvalidArgumentException('Firebase was given an empty value.');
        }

        return $value;
    }

    private function auth(): Auth
    {
        return $this->auth ??= ($this->makeAuth)();
    }

    /**
     * Run an SDK call, turning "could not reach Firebase" into FirebaseUnavailableException.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function call(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            $this->throwIfUnreachable($exception);

            throw $exception;
        }
    }

    /**
     * Throw FirebaseUnavailableException when the failure, or the one behind it, is a lost connection.
     */
    private function throwIfUnreachable(?Throwable $exception): void
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $unreachable = $cause instanceof ApiConnectionFailed
                || ($cause instanceof FailedToSignIn && ($cause->response() === null || $cause->response()->getStatusCode() >= 500));

            if ($unreachable) {
                throw new FirebaseUnavailableException('Firebase could not be reached.', previous: $exception);
            }
        }
    }

    private function identityFor(UserRecord $user, ?string $provider = null): FirebaseIdentity
    {
        $providers = array_map(fn ($info): string => $info->providerId, $user->providerData);

        return new FirebaseIdentity(
            uid: $user->uid,
            email: $user->email,
            emailVerified: $user->emailVerified,
            provider: $provider ?? (in_array('password', $providers, true) ? 'password' : ($providers[0] ?? 'anonymous')),
            displayName: $user->displayName,
            disabled: $user->disabled,
        );
    }
}
