<?php

namespace App\Actions\Auth;

use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signs people out of the devices they are signed in on: app tokens, browser
 * sessions, and the "remember me" cookie that would sign a browser back in.
 *
 * Browser sessions live in the agency's own `sessions` table, so these run
 * inside the agency. Nothing here audits: the caller knows why it was done.
 */
class SignOutEverywhereAction
{
    /**
     * Sign the user out everywhere but the device they are on now: every
     * other app token, and every other browser session and remember-me.
     *
     * @return int how many tokens and sessions ended
     */
    public function forUser(User $user, ?string $keepSessionId = null, ?int $keepTokenId = null): int
    {
        $tokens = $user->tokens()
            ->when($keepTokenId !== null, fn ($query) => $query->whereKeyNot($keepTokenId))
            ->delete();

        $sessions = $this->sessions()
            ->where('user_id', $user->id)
            ->when($keepSessionId !== null, fn (Builder $query) => $query->where('id', '!=', $keepSessionId))
            ->delete();

        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        return $tokens + $sessions;
    }

    /**
     * Sign everyone at the agency out, staff and customers, but the admin
     * doing it on the browser they are using.
     *
     * @return int how many tokens and sessions ended
     */
    public function forAgency(User $admin, Tenant $agency, string $keepSessionId): int
    {
        $userIds = User::query()->where('tenant_id', $agency->id)->pluck('id');

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', $admin->getMorphClass())
            ->whereIn('tokenable_id', $userIds)
            ->delete();

        $sessions = $this->sessions()->where('id', '!=', $keepSessionId)->delete();

        User::query()
            ->whereKey($userIds)
            ->whereKeyNot($admin->id)
            ->update(['remember_token' => null]);

        return $tokens + $sessions;
    }

    /**
     * The sessions table of the connection sessions are stored on: the
     * agency's own database while inside it.
     */
    private function sessions(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }
}
