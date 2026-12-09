<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through the customer API only for an active customer of the
 * agency whose domain it came in on, holding a token issued on that agency.
 *
 * All three must agree: the token's agency (its `agency:{id}` ability), the
 * customer's agency (`users.tenant_id`) and the current agency. One alone is
 * never trusted (ROADMAP, *The customer API*): a customer who moved to another
 * agency holds only dead tokens, and a token never works on another domain.
 * Runs after `auth:sanctum`. The API group starts no session, so the user is
 * always signed in by a bearer token here, never by a browser cookie.
 */
class EnsureCustomerOfThisAgency
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new ApiException(Response::HTTP_UNAUTHORIZED, 'unauthenticated', __('Sign in first.'));
        }

        if ($user->role !== Role::Customer) {
            throw new ApiException(Response::HTTP_FORBIDDEN, 'not_a_customer', __('Only customers use the app.'));
        }

        if (! $user->is_active) {
            throw new ApiException(Response::HTTP_FORBIDDEN, 'account_inactive', __('This account is turned off. Contact the agency.'));
        }

        $agency = (string) tenant('id');

        if ($user->tenant_id !== $agency || ! $user->tokenCan("agency:{$agency}")) {
            throw new ApiException(Response::HTTP_UNAUTHORIZED, 'unauthenticated', __('Sign in first.'));
        }

        return $next($request);
    }
}
