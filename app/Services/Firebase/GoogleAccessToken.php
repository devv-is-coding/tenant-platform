<?php

namespace App\Services\Firebase;

use App\Exceptions\FirebaseUnavailableException;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * An OAuth access token for Firestore's REST API, from the Firebase service
 * account in FIREBASE_CREDENTIALS. Cached until a minute before it expires,
 * so a burst of chat changes signs one token, not one each.
 *
 * Firestore is reached over REST rather than its gRPC client, which would
 * need a PHP extension the app's image does not have.
 */
class GoogleAccessToken
{
    public const SCOPE = 'https://www.googleapis.com/auth/datastore';

    private const CACHE_KEY = 'firebase:firestore-access-token';

    /**
     * @throws FirebaseUnavailableException
     */
    public function token(): string
    {
        $cached = Cache::store()->get(self::CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $fetched = (new ServiceAccountCredentials(self::SCOPE, $this->credentials()))->fetchAuthToken();
        } catch (Throwable $exception) {
            throw new FirebaseUnavailableException('No access token for Firestore: '.$exception->getMessage(), previous: $exception);
        }

        $token = $fetched['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new FirebaseUnavailableException('Google returned no access token for Firestore.');
        }

        Cache::store()->put(self::CACHE_KEY, $token, max(60, (int) ($fetched['expires_in'] ?? 3600) - 60));

        return $token;
    }

    /**
     * The service account: a path to its JSON file, or the JSON itself.
     *
     * @return string|array<string, mixed>
     */
    private function credentials(): string|array
    {
        $credentials = (string) config('firebase.projects.app.credentials');

        if (str_starts_with(ltrim($credentials), '{')) {
            return (array) json_decode($credentials, true);
        }

        return $credentials;
    }
}
