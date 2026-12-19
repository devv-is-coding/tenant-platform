<?php

use App\Exceptions\ApiException;
use App\Exceptions\FirebaseUnavailableException;
use App\Exceptions\InvalidFirebaseTokenException;
use App\Http\Middleware\EnsureCustomerOfThisAgency;
use App\Http\Middleware\EnsureRequestComesFromTheApp;
use App\Http\Middleware\EnsureTenantHasFeature;
use App\Http\Middleware\InitializeTenancyUnlessCentral;
use App\Http\Middleware\PreventWritesWhileTenantIsRestricted;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Services\Audit\SuspiciousActivityRecorder;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxies come from config (TRUSTED_PROXIES), so a load balancer is
        // trusted only where one is actually in front of the app.
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);

        // Tenancy must be initialized before the session starts, otherwise the
        // session would be resolved against the wrong database connection.
        // Laravel 11+ replaced App\Http\Kernel, so priority is declared here
        // rather than in TenancyServiceProvider.
        $middleware->prependToPriorityList(
            before: StartSession::class,
            prepend: InitializeTenancyByDomain::class,
        );

        $middleware->prependToPriorityList(
            before: InitializeTenancyByDomain::class,
            prepend: PreventAccessFromCentralDomains::class,
        );

        // Same reason as above, for the Fortify routes shared by both domains.
        $middleware->prependToPriorityList(
            before: StartSession::class,
            prepend: InitializeTenancyUnlessCentral::class,
        );

        // Every tenant route's stack. A suspended or paused agency is read-only,
        // so the write guard sits here rather than on individual routes.
        $middleware->group('tenant', [
            'web',
            InitializeTenancyByDomain::class,
            PreventAccessFromCentralDomains::class,
            PreventWritesWhileTenantIsRestricted::class,
        ]);

        // The customer API's stack (CU-1): the agency's app on the agency's own
        // domain, read-only while the agency is, as every tenant route is. The app's
        // key comes first, so a stranger is refused before any database is asked.
        $middleware->group('tenant-api', [
            EnsureRequestComesFromTheApp::class,
            'api',
            InitializeTenancyByDomain::class,
            PreventAccessFromCentralDomains::class,
            PreventWritesWhileTenantIsRestricted::class,
        ]);

        // Gates a route on the agency's plan tier; see EnsureTenantHasFeature::using().
        // `customer` admits only this agency's customers to the API.
        $middleware->alias([
            'feature' => EnsureTenantHasFeature::class,
            'customer' => EnsureCustomerOfThisAgency::class,
        ]);

        // Guests opening a platform page are sent to the admin homepage, one step
        // before the super admin login (customers have no web portal), and guests
        // opening an agency page to that agency's homepage. The page they asked
        // for is still remembered, so signing in returns them to it.
        $middleware->redirectGuestsTo(fn (Request $request): string => match (true) {
            $request->routeIs('admin.*') => route('admin.homepage'),
            tenancy()->initialized => route('tenant.homepage'),
            default => route('admin.homepage'),
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A signed-in user refused on an agency's domain, and a sign-in locked
        // for too many tries, go into the log as suspicious activity (CP-12).
        // Neither is ever reported, so both are caught as they render;
        // returning nothing keeps the usual 403 or 429.
        $exceptions->render(function (HttpExceptionInterface $refusal, Request $request): null {
            match ($refusal->getStatusCode()) {
                403 => app(SuspiciousActivityRecorder::class)->refusedAccess($request, $refusal),
                429 => app(SuspiciousActivityRecorder::class)->lockedOutSignIn($request),
                default => null,
            };

            return null;
        });

        // The customer API answers every refusal in its one error shape, with a
        // stable code (ApiException); validation keeps Laravel's 422 body.
        $exceptions->render(fn (AuthenticationException $exception, Request $request) => $request->is('api/*')
            ? ApiException::respond(401, 'unauthenticated', __('Sign in first.'))
            : null);

        // A token that does not verify is the caller's mistake, not the app's.
        $exceptions->dontReport(InvalidFirebaseTokenException::class);

        $exceptions->render(fn (InvalidFirebaseTokenException $exception, Request $request) => $request->is('api/*')
            ? ApiException::respond(401, 'invalid_firebase_token', __('The sign-in token is invalid or has expired. Sign in again.'))
            : null);

        $exceptions->render(fn (FirebaseUnavailableException $exception, Request $request) => $request->is('api/*')
            ? ApiException::respond(503, 'firebase_unavailable', __('Signing in is unavailable just now. Try again shortly.'))
            : null);

        $exceptions->render(function (HttpExceptionInterface $refusal, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = $refusal->getStatusCode();
            [$code, $message] = match ($status) {
                401 => ['unauthenticated', __('Sign in first.')],
                403 => ['forbidden', __('This is not allowed.')],
                404 => ['not_found', __('Not found.')],
                405 => ['method_not_allowed', __('This method is not allowed here.')],
                419 => ['session_expired', __('The session expired.')],
                429 => ['too_many_requests', __('Too many requests. Try again in a minute.')],
                503 => ['unavailable', __('The service is unavailable. Try again shortly.')],
                default => ['http_error', __('The request failed.')],
            };

            return ApiException::respond($status, $code, $status === 403 && $refusal->getMessage() !== '' ? $refusal->getMessage() : $message)
                ->withHeaders($refusal->getHeaders());
        });
    })->create();
