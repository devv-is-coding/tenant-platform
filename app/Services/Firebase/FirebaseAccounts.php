<?php

namespace App\Services\Firebase;

use App\Exceptions\FirebaseEmailInUseException;
use App\Exceptions\FirebaseUnavailableException;
use App\Exceptions\InvalidFirebaseTokenException;

/**
 * Every call the app makes to Firebase Authentication.
 *
 * Customer accounts live both here and in Firebase and are kept in step, so
 * the app never talks to the Firebase SDK directly: it goes through this
 * gateway, which tests replace with an in-memory fake. Every method throws
 * FirebaseUnavailableException when Firebase cannot be reached. Nothing here
 * needs a paid Firebase plan: no phone sign-in, SMS or multi-factor.
 */
interface FirebaseAccounts
{
    /**
     * Verify an ID token the app got from the Firebase client SDK.
     *
     * @throws InvalidFirebaseTokenException
     */
    public function verifyIdToken(string $idToken): FirebaseIdentity;

    /**
     * Sign in to Firebase with a plain Google ID token, making the Firebase user on first use.
     *
     * @throws InvalidFirebaseTokenException
     */
    public function signInWithGoogleIdToken(string $googleIdToken): FirebaseIdentity;

    /**
     * Check an email and password against Firebase; null when they do not match an enabled user.
     */
    public function verifyPassword(string $email, string $password): ?FirebaseIdentity;

    public function findByEmail(string $email): ?FirebaseIdentity;

    public function find(string $uid): ?FirebaseIdentity;

    /**
     * @throws FirebaseEmailInUseException
     */
    public function createUser(string $email, string $password, string $displayName, bool $emailVerified = false): FirebaseIdentity;

    public function updatePassword(string $uid, string $password): void;

    public function updateProfile(string $uid, string $displayName): void;

    /**
     * Delete the Firebase user; a user already gone is not an error.
     */
    public function deleteUser(string $uid): void;

    /**
     * Send Firebase's email verification message, from the project's template.
     */
    public function sendEmailVerification(string $email): void;

    /**
     * Send Firebase's password reset message; an unknown email is silently ignored.
     */
    public function sendPasswordReset(string $email): void;

    /**
     * Mint a custom token the Firebase client SDK signs in with.
     *
     * @param  array<non-empty-string, mixed>  $claims
     */
    public function createCustomToken(string $uid, array $claims = []): string;
}
