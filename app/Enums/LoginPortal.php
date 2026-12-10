<?php

namespace App\Enums;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The login entry points. Every web portal posts to Fortify's login pipeline,
 * so the portal decides which users may authenticate there.
 *
 * Customers have no web portal (CU-1): they sign in in their agency's app,
 * through the customer API, which applies the `Customer` rule. On the
 * platform's own domain, `/login` and the passkey sign-in serve the super
 * admin only.
 */
enum LoginPortal
{
    case SuperAdmin;
    case Tenant;
    case Customer;

    /**
     * Resolve the portal a login request was made through.
     */
    public static function fromRequest(Request $request): self
    {
        if (tenancy()->initialized) {
            return self::Tenant;
        }

        return self::SuperAdmin;
    }

    /**
     * Determine if the user may log in through this portal.
     */
    public function allows(User $user): bool
    {
        return match ($this) {
            self::SuperAdmin => $user->role === Role::SuperAdmin,
            self::Customer => $user->role === Role::Customer,
            // A pending agency is not live: nobody signs in until it is activated.
            self::Tenant => $user->role->isTenantRole()
                && tenancy()->initialized
                && $user->tenant_id === tenant('id')
                && tenant() instanceof Tenant
                && tenant()->status->allowsStaffSignIn(),
        };
    }
}
