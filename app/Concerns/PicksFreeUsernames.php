<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * A username for an account the person did not name themselves: a walk-in
 * guest, or a customer signing up in the agency's app.
 */
trait PicksFreeUsernames
{
    /**
     * The email's local part as a username, with a number added until no
     * account has it (deleted accounts included, as they keep theirs).
     */
    protected function freeUsername(string $email): string
    {
        $base = Str::of($email)->before('@')->replaceMatches('/[^A-Za-z0-9_-]/', '')->limit(40, '')->toString() ?: 'guest';
        $username = $base;

        for ($suffix = 2; User::withTrashed()->where('username', $username)->exists(); $suffix++) {
            $username = $base.$suffix;
        }

        return $username;
    }
}
