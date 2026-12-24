<?php

namespace Database\Seeders\Demo;

use App\Actions\Agency\UpdateAgencyBrandingAction;
use App\Actions\Agency\UpdateAgencySettingsAction;
use App\Actions\Subscriptions\BillSubscriptionAction;
use App\Actions\Subscriptions\RecordSubscriptionPaymentAction;
use App\Actions\Subscriptions\StartSubscriptionAction;
use App\Actions\Tenants\ChangeTenantStatusAction;
use App\Actions\Tenants\OnboardTenantAction;
use App\Actions\Tenants\RetryAgencyProvisioningAction;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Settings;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\ValueObjects\Money;
use LogicException;

/**
 * Opens the three demo agencies the way the super admin would: onboard each
 * with its first admin, activate it, and put it on its plan for a year from
 * today. Run SuperAdminSeeder and SubscriptionPlanSeeder first.
 *
 * Each step looks at what is there already, so a run that stopped halfway
 * carries on from where it was.
 *
 * @phpstan-import-type DemoAgency from DemoAgencies
 */
class TenantSeeder extends DemoAgencySeeder
{
    public function __construct(
        private OnboardTenantAction $onboard,
        private RetryAgencyProvisioningAction $retryProvisioning,
        private ChangeTenantStatusAction $changeStatus,
        private StartSubscriptionAction $startSubscription,
        private BillSubscriptionAction $bill,
        private RecordSubscriptionPaymentAction $recordPayment,
        private UpdateAgencySettingsAction $updateSettings,
        private UpdateAgencyBrandingAction $updateBranding,
    ) {}

    public function run(): void
    {
        $superAdmin = User::query()->where('role', Role::SuperAdmin)->orderBy('id')->firstOrFail();

        foreach (DemoAgencies::all() as $agency) {
            $tenant = $this->as($superAdmin, $this->daysFromToday(-self::OPENED_DAYS_AGO), fn (): Tenant => $this->open($superAdmin, $agency));

            $this->subscribe($superAdmin, $tenant, $agency['plan']);
        }

        $this->inEachDemoAgency($this->describe(...));
    }

    /**
     * Onboard the agency and its first admin, and activate it once its
     * database is set up. The database is made at once, not by a worker:
     * DemoSeeder runs every job as it is queued.
     *
     * @param  DemoAgency  $agency
     */
    private function open(User $superAdmin, array $agency): Tenant
    {
        $tenant = Tenant::query()->find($agency['id']) ?? $this->onboard($superAdmin, $agency);

        if ($tenant->refresh()->status === TenantStatus::Provisioning && $tenant->status_reason !== null) {
            $this->retryProvisioning->handle($superAdmin, $tenant);
            $tenant->refresh();
        }

        if ($tenant->status === TenantStatus::Pending) {
            $tenant = $this->changeStatus->handle($superAdmin, $tenant, TenantStatus::Active, []);
        }

        return $tenant->status === TenantStatus::Active
            ? $tenant
            : throw new LogicException("[{$tenant->id}] is {$tenant->status->label()}, so the demo data cannot go into it.");
    }

    /**
     * @param  DemoAgency  $agency
     */
    private function onboard(User $superAdmin, array $agency): Tenant
    {
        $admin = $agency['team'][0];
        $password = DemoAgencies::passwordFor(Role::Admin);

        $tenant = $this->onboard->handle($superAdmin, [
            'name' => $agency['name'],
            'subdomain' => $agency['id'],
            'locality' => $agency['locality'],
            'currency' => 'PHP',
            'first_name' => $admin['first_name'],
            'last_name' => $admin['last_name'],
            ...DemoAgencies::identityOf($admin['first_name'], $admin['last_name'], $agency),
            'password' => $password,
            'password_confirmation' => $password,
        ]);

        return $tenant;
    }

    /**
     * Start the agency's year today, and settle its first invoice as a bank
     * transfer recorded by hand: unpaid, the subscription would turn past due
     * two weeks later. No money moves.
     */
    private function subscribe(User $superAdmin, Tenant $tenant, string $planName): void
    {
        if ($tenant->liveSubscription()->exists()) {
            return;
        }

        $tenant->getConnection()->transaction(function () use ($superAdmin, $tenant, $planName): void {
            $plan = SubscriptionPlan::query()->where('name', $planName)->firstOrFail();
            $subscription = $this->startSubscription->handle($superAdmin, $tenant, ['subscription_plan_id' => $plan->id]);

            foreach ($this->bill->handle($subscription, today())['invoices'] as $invoice) {
                $this->recordPayment->handle($superAdmin, $invoice, [
                    'amount' => Money::ofMinor($invoice->amount_minor, $invoice->currency)->toDecimal(),
                    'method' => PaymentMethod::BankTransfer->value,
                    'paid_at' => today()->toDateString(),
                ]);
            }
        });
    }

    /**
     * Set the agency's working rules and its app's look, unless its admin has
     * already named the app.
     *
     * @param  DemoAgency  $agency
     */
    private function describe(Tenant $tenant, array $agency): void
    {
        if (Settings::current()->app_display_name !== null) {
            return;
        }

        $this->as($this->team($tenant, Role::Admin)[0], $this->daysFromToday(-self::OPENED_DAYS_AGO, 11), function () use ($agency): void {
            $this->updateSettings->handle(Settings::current(), [
                'timezone' => 'Asia/Manila',
                'locale' => 'en',
                'booking_hold_minutes' => 2880,
                'deposit_percentage' => 50,
                'default_check_in_time' => '14:00',
                'default_check_out_time' => '12:00',
                'requires_listing_approval' => true,
            ]);

            $this->updateBranding->handle(Settings::current(), $agency['branding']);
        });
    }
}
