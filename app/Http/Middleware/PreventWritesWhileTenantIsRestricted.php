<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a suspended or paused agency read-only: its staff can still sign in
 * and look, but any request that could change something is refused.
 *
 * Part of the `tenant` middleware group, so every tenant route is covered
 * without having to remember it. Livewire update requests do not pass through
 * tenant routes, so every agency-side policy refuses writes as well
 * (AgencyPolicy).
 *
 * The app's customers may still sign in and out (decided 2026-12-12), so
 * they can read their bookings: a sign-in that would make a new account is
 * a sign-up, and is refused in CustomerAccountSync instead.
 */
class PreventWritesWhileTenantIsRestricted
{
    /**
     * The customer API's sign-in and sign-out routes, open while read-only.
     */
    public const API_ROUTES_OPEN_WHILE_READ_ONLY = [
        'api.v1.auth.login',
        'api.v1.auth.firebase',
        'api.v1.auth.google',
        'api.v1.auth.logout',
        'api.v1.auth.logout-all',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = tenant();

        if (! $request->isMethodSafe() && $tenant instanceof Tenant && $tenant->status->isReadOnly()) {
            if ($request->is('api/*')) {
                if ($request->routeIs(self::API_ROUTES_OPEN_WHILE_READ_ONLY)) {
                    return $next($request);
                }

                throw new ApiException(Response::HTTP_FORBIDDEN, 'agency_read_only', $tenant->status->readOnlyNotice());
            }

            abort(Response::HTTP_FORBIDDEN, $tenant->status->readOnlyNotice());
        }

        return $next($request);
    }
}
