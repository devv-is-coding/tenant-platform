<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request into the customer API only with the key the agencies' app
 * sends as `X-App-Key`. Off until CUSTOMER_API_KEY is configured.
 *
 * It keeps out casual callers, not a determined one: the key ships inside the
 * app, where it can be extracted. It never stands in for signing in, which
 * `auth:sanctum` and `customer` still ask for. A refusal is a 403 rather than
 * a 401, which the app answers by sending the customer to sign in again.
 */
class EnsureRequestComesFromTheApp
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('services.customer_api.key');

        if ($key !== '' && ! hash_equals($key, (string) $request->header('X-App-Key'))) {
            throw new ApiException(Response::HTTP_FORBIDDEN, 'invalid_app_key', __('This app cannot use this service. Update the app and try again.'));
        }

        return $next($request);
    }
}
