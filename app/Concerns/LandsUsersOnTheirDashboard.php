<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Where a sign-in lands when no page was asked for first.
 *
 * A sign-in on an agency's address lands on that agency's dashboard; on the
 * platform's own address only a super admin signs in, and lands on the admin
 * dashboard. This holds for password, two-factor and passkey sign-in alike.
 * A page asked for before signing in still wins, through intended().
 */
trait LandsUsersOnTheirDashboard
{
    /**
     * Get the default landing page for the user who has just signed in.
     */
    protected function landingFor(Request $request, string $default): string
    {
        $user = $request->user();

        if (tenancy()->initialized) {
            return route('tenant.dashboard');
        }

        return $user instanceof User && $user->isSuperAdmin()
            ? route('admin.dashboard')
            : $default;
    }
}
