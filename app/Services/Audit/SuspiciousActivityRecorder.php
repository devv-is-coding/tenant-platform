<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\AgencyPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Records what shows someone trying what they may not (CP-12, capstone
 * `get_suspicious_logs`): a failed sign-in, a sign-in locked for too many
 * tries, and a signed-in user refused a page or an action.
 *
 * On an agency's domain each goes into the agency's own log, so its Admin
 * sees who is trying its accounts and its pages; a sign-in on the platform's
 * domain goes into the platform's log. Nobody is signed in when a sign-in
 * fails, so those have no actor: the address tried is kept in the context,
 * with the IP address the recorder takes from the request. A password tried
 * is never kept.
 *
 * Refusals that are the agency's own state rather than the user's doing are
 * left out: a write while the agency is read-only, or a feature its plan
 * lacks (AgencyPolicy denies those with its own codes; the read-only
 * middleware with the agency's read-only notice).
 *
 * Each is recorded while the refusal is being answered (a failed sign-in from
 * its event, a lockout or refusal as its response renders, bootstrap/app.php),
 * so recording must never fail that answer: anything it cannot record is
 * reported instead.
 */
class SuspiciousActivityRecorder
{
    /**
     * The routes that sign someone in, whose throttling is a lockout.
     *
     * @var list<string>
     */
    public const SIGN_IN_ROUTES = ['login.store', 'admin.login.store', 'two-factor.login.store'];

    public function __construct(private AuditRecorder $audit) {}

    /**
     * Record a sign-in refused for a wrong password, an unknown address, or
     * an account that may not sign in here.
     */
    public function failedSignIn(?string $tried): void
    {
        $this->safely(fn () => $this->recordSignIn(AuditAction::AuthLoginFailed, $tried, __('Failed sign-in')));
    }

    /**
     * Record a sign-in refused for too many tries in a row, when the request
     * is one of the sign-in routes.
     */
    public function lockedOutSignIn(Request $request): void
    {
        if (! in_array($request->route()?->getName(), self::SIGN_IN_ROUTES, true)) {
            return;
        }

        $tried = $request->input(Fortify::username());

        $this->safely(fn () => $this->recordSignIn(AuditAction::AuthLockout, is_string($tried) ? $tried : null, __('Sign-in locked for too many tries')));
    }

    /**
     * Record a signed-in user refused on an agency's domain: staff opening a
     * manager's page, a customer or another agency's user trying the staff
     * side.
     */
    public function refusedAccess(Request $request, HttpExceptionInterface $refusal): void
    {
        $tenant = tenant();
        $user = $request->user();

        if (! $tenant instanceof Tenant || ! $user instanceof User || $this->isTheAgencysOwnState($tenant, $refusal)) {
            return;
        }

        $ownUser = $user->tenant_id === $tenant->id;

        $this->safely(fn () => $this->audit->recordTenantEvent(
            AuditAction::AuthAccessDenied,
            $ownUser ? $user : null,
            __('Refused :method :path.', ['method' => $request->method(), 'path' => '/'.ltrim($request->path(), '/')]),
            context: [
                'route' => $request->route()?->getName(),
                ...($ownUser ? [] : ['user_id' => $user->id, 'email' => $user->email]),
            ],
        ));
    }

    /**
     * Record a sign-in action where it happened, with the address tried.
     */
    private function recordSignIn(AuditAction $action, ?string $tried, string $what): void
    {
        $description = $tried === null ? $what.'.' : __(':what as :address.', ['what' => $what, 'address' => $tried]);
        $context = ['email' => $tried];

        if (tenant() instanceof Tenant) {
            $this->audit->recordTenantEvent($action, null, $description, context: $context);

            return;
        }

        $this->audit->recordPlatformEvent($action, null, description: $description, context: $context);
    }

    /**
     * Determine whether the refusal comes from the agency's status or plan
     * rather than from who the user is.
     */
    private function isTheAgencysOwnState(Tenant $tenant, HttpExceptionInterface $refusal): bool
    {
        $cause = $refusal->getPrevious();

        if ($cause instanceof AuthorizationException && in_array($cause->toResponse()->code(), [AgencyPolicy::DENIED_READ_ONLY, AgencyPolicy::DENIED_NOT_IN_PLAN], true)) {
            return true;
        }

        return $tenant->status->isReadOnly() && $refusal->getMessage() === $tenant->status->readOnlyNotice();
    }

    /**
     * Record without ever failing the response being rendered.
     */
    private function safely(callable $record): void
    {
        try {
            $record();
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
