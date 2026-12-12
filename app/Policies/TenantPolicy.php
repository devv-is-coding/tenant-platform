<?php

namespace App\Policies;

use App\Enums\PlanFeature;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Models\User;

class TenantPolicy
{
    /**
     * Determine whether the user can browse the agency directory.
     */
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Determine whether the user can view an agency's platform record: its
     * users, subscription and platform audit trail - never its operational data.
     */
    public function view(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Determine whether the user can onboard a new agency.
     */
    public function create(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Determine whether the user can run the platform's scheduled jobs by
     * hand, which act on every agency at once.
     */
    public function runScheduledJobs(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Determine whether the user can activate, suspend or reactivate an agency.
     */
    public function changeStatus(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed();
    }

    /**
     * Determine whether the user can run an agency's database setup again,
     * which only an agency still being set up has.
     */
    public function retryProvisioning(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed() && ! $tenant->status->isProvisioned();
    }

    /**
     * Determine whether the user can put an agency on a subscription plan or
     * move it to a different one.
     */
    public function manageSubscription(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed();
    }

    /**
     * Determine whether the user can assign the agency an admin or revoke one.
     */
    public function manageAdmins(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed();
    }

    /**
     * Determine whether the user can release a closed agency's customer to the
     * agency they asked to move to. A closed agency keeps its customers, but
     * has nobody left to release them (SA-12).
     */
    public function releaseCustomers(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed() && $tenant->status === TenantStatus::Closed;
    }

    /**
     * Determine whether the user can delete an agency, with its users, domains
     * and billing records.
     */
    public function delete(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && ! $tenant->trashed();
    }

    /**
     * Determine whether the user can bring back a deleted agency, with what
     * was deleted along with it.
     */
    public function restore(User $user, Tenant $tenant): bool
    {
        return $user->isSuperAdmin() && $tenant->trashed();
    }

    /*
    | The agency's own side: what its staff see of their agency on its domain.
    | Never the super admin, who sees agencies only through the console, and
    | never the agency's customers.
    */

    /**
     * Determine whether the user can open the agency's dashboard: any of its
     * admins, managers or staff, whatever its status or plan.
     */
    public function viewAgencyDashboard(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant);
    }

    /**
     * Determine whether the user can see the agency's plan tier and
     * subscription status: its admins, who are the ones who can act on them.
     */
    public function viewAgencyPlan(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can see who is on the agency's team: its
     * admins, who manage it.
     */
    public function viewAgencyTeam(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can see the agency's deleted records and the
     * restore requests it has sent: its admins, who are the ones who may ask
     * (RestoreRequestPolicy::create). In any status and on any plan.
     */
    public function viewAgencyRestoreRequests(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine whether the user hears the platform's notices to the agency,
     * such as a plan change decided: its Admin, who deals with the platform.
     */
    public function viewPlatformNotices(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can see the agency's plan with its price,
     * its invoices and its payments: its admins only, so managers and staff
     * never see what the agency pays. In any status and on any plan.
     */
    public function viewBilling(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine whether the user can pay the agency's invoices and change its
     * plan by card (TA-27): who sees the bill pays it. In any status, so a
     * suspended or closed agency always has a way back onto a plan.
     */
    public function manageBilling(User $user, Tenant $tenant): bool
    {
        return $this->viewBilling($user, $tenant);
    }

    /**
     * Determine whether the user can see the agency's income and how full its
     * stock is (CP-15): its admins, when its plan includes analytics. In any
     * status: a closed agency's money stays hidden on the page.
     */
    public function viewAgencyAnalytics(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant)
            && $user->role === Role::Admin
            && $tenant->hasFeature(PlanFeature::Analytics);
    }

    /**
     * Determine whether the user can sign everyone at the agency out of every
     * device, staff and customers alike: its admins, in any status and on any
     * plan, since it is how an agency locks out a leaked password.
     */
    public function signEveryoneOut(User $user, Tenant $tenant): bool
    {
        return $this->isStaffOf($user, $tenant) && $user->role === Role::Admin;
    }

    /**
     * Determine if the user is one of the agency's admins, managers or staff.
     */
    private function isStaffOf(User $user, Tenant $tenant): bool
    {
        return $user->role->isTenantRole() && $user->tenant_id === $tenant->id;
    }
}
