<?php

namespace Tests\Support;

use App\Exceptions\FirebaseEmailInUseException;
use App\Exceptions\FirebaseUnavailableException;
use App\Exceptions\InvalidFirebaseTokenException;
use App\Services\Firebase\FirebaseAccounts;
use App\Services\Firebase\FirebaseIdentity;
use Illuminate\Support\Str;

/**
 * An in-memory Firebase Authentication project for tests.
 *
 * Tests add users and mint the ID tokens a client SDK would hand the app,
 * take Firebase offline, and read back the emails and custom tokens it was
 * asked to send. Bind it with fakeFirebase().
 */
class FakeFirebaseAccounts implements FirebaseAccounts
{
    /** @var array<string, array{identity: FirebaseIdentity, password: ?string}> */
    private array $users = [];

    /** @var array<string, array{uid: string, provider: string}> */
    private array $idTokens = [];

    /** @var array<string, array{email: string, emailVerified: bool, displayName: ?string}> */
    private array $googleIdTokens = [];

    private bool $offline = false;

    /** @var list<string> */
    public array $sentEmailVerifications = [];

    /** @var list<string> */
    public array $sentPasswordResets = [];

    /** @var list<array{uid: string, claims: array<string, mixed>}> */
    public array $customTokens = [];

    public function addUser(string $email, ?string $password = 'password', bool $emailVerified = true, string $provider = 'password', ?string $displayName = null): FirebaseIdentity
    {
        $identity = new FirebaseIdentity('fb-'.Str::random(20), $email, $emailVerified, $provider, $displayName);
        $this->users[$identity->uid] = ['identity' => $identity, 'password' => $password];

        return $identity;
    }

    /**
     * The ID token the client SDK would get after signing the user in.
     */
    public function idTokenFor(FirebaseIdentity $identity, ?string $provider = null): string
    {
        $token = 'id-token-'.Str::random(24);
        $this->idTokens[$token] = ['uid' => $identity->uid, 'provider' => $provider ?? $identity->provider];

        return $token;
    }

    public function anonymousIdToken(): string
    {
        $identity = new FirebaseIdentity('fb-'.Str::random(20), null, false, 'anonymous', null);
        $this->users[$identity->uid] = ['identity' => $identity, 'password' => null];

        return $this->idTokenFor($identity);
    }

    /**
     * A plain Google ID token, as Google Sign-In hands it to the app.
     */
    public function googleIdToken(string $email, bool $emailVerified = true, ?string $displayName = null): string
    {
        $token = 'google-id-token-'.Str::random(24);
        $this->googleIdTokens[$token] = ['email' => $email, 'emailVerified' => $emailVerified, 'displayName' => $displayName];

        return $token;
    }

    public function disable(string $uid): void
    {
        $this->replace($uid, disabled: true);
    }

    public function goOffline(): void
    {
        $this->offline = true;
    }

    public function passwordOf(string $uid): ?string
    {
        return $this->users[$uid]['password'] ?? null;
    }

    public function verifyIdToken(string $idToken): FirebaseIdentity
    {
        $this->ensureOnline();
        $token = $this->idTokens[$idToken] ?? throw new InvalidFirebaseTokenException('Unknown ID token.');
        $user = $this->users[$token['uid']] ?? throw new InvalidFirebaseTokenException('The token\'s user is gone.');

        return $this->withProvider($user['identity'], $token['provider']);
    }

    public function signInWithGoogleIdToken(string $googleIdToken): FirebaseIdentity
    {
        $this->ensureOnline();
        $google = $this->googleIdTokens[$googleIdToken] ?? throw new InvalidFirebaseTokenException('Unknown Google ID token.');
        $identity = $this->findByEmail($google['email'])
            ?? $this->addUser($google['email'], null, $google['emailVerified'], 'google.com', $google['displayName']);

        return $this->withProvider($identity, 'google.com');
    }

    public function verifyPassword(string $email, string $password): ?FirebaseIdentity
    {
        $this->ensureOnline();

        foreach ($this->users as $user) {
            if ($user['identity']->email === $email && $user['password'] === $password && ! $user['identity']->disabled) {
                return $this->withProvider($user['identity'], 'password');
            }
        }

        return null;
    }

    public function findByEmail(string $email): ?FirebaseIdentity
    {
        $this->ensureOnline();

        foreach ($this->users as $user) {
            if ($user['identity']->email === $email) {
                return $user['identity'];
            }
        }

        return null;
    }

    public function find(string $uid): ?FirebaseIdentity
    {
        $this->ensureOnline();

        return ($this->users[$uid] ?? null)['identity'] ?? null;
    }

    public function createUser(string $email, string $password, string $displayName, bool $emailVerified = false): FirebaseIdentity
    {
        if ($this->findByEmail($email) !== null) {
            throw new FirebaseEmailInUseException("{$email} is already a Firebase user.");
        }

        return $this->addUser($email, $password, $emailVerified, 'password', $displayName);
    }

    public function updatePassword(string $uid, string $password): void
    {
        $this->ensureOnline();
        $this->users[$uid]['password'] = $password;
    }

    public function updateProfile(string $uid, string $displayName): void
    {
        $this->ensureOnline();
        $this->replace($uid, displayName: $displayName);
    }

    public function deleteUser(string $uid): void
    {
        $this->ensureOnline();
        unset($this->users[$uid]);
    }

    public function sendEmailVerification(string $email): void
    {
        $this->ensureOnline();
        $this->sentEmailVerifications[] = $email;
    }

    public function sendPasswordReset(string $email): void
    {
        $this->ensureOnline();

        if ($this->findByEmail($email) !== null) {
            $this->sentPasswordResets[] = $email;
        }
    }

    public function createCustomToken(string $uid, array $claims = []): string
    {
        $this->ensureOnline();
        $this->customTokens[] = ['uid' => $uid, 'claims' => $claims];

        return 'custom-token-for-'.$uid;
    }

    private function ensureOnline(): void
    {
        if ($this->offline) {
            throw new FirebaseUnavailableException('Firebase could not be reached.');
        }
    }

    private function withProvider(FirebaseIdentity $identity, string $provider): FirebaseIdentity
    {
        return new FirebaseIdentity($identity->uid, $identity->email, $identity->emailVerified, $provider, $identity->displayName, $identity->disabled);
    }

    private function replace(string $uid, ?string $displayName = null, ?bool $disabled = null): void
    {
        $old = $this->users[$uid]['identity'];

        $this->users[$uid]['identity'] = new FirebaseIdentity(
            $old->uid,
            $old->email,
            $old->emailVerified,
            $old->provider,
            $displayName ?? $old->displayName,
            $disabled ?? $old->disabled,
        );
    }
}
