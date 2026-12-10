<?php

namespace App\Services\Firebase;

/**
 * A Firebase Authentication user, as far as this app needs to know one.
 *
 * `provider` is how the user proved who they are: `password`, `google.com`
 * or `anonymous` for a token, or the account's first sign-in method when the
 * user was looked up rather than signed in.
 */
final readonly class FirebaseIdentity
{
    public function __construct(
        public string $uid,
        public ?string $email,
        public bool $emailVerified,
        public string $provider,
        public ?string $displayName,
        public bool $disabled = false,
    ) {}

    /**
     * Whether the identity may hold an account here: an email and password or a Google sign-in.
     */
    public function canHoldAnAccount(): bool
    {
        return in_array($this->provider, ['password', 'google.com'], true);
    }
}
