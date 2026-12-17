<?php

use App\Enums\PlanTier;
use App\Enums\RestoreRequestStatus;
use App\Enums\Role;
use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobMode;
use App\Enums\ScheduledJobTrigger;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\PlatformAuditEvent;
use App\Models\RestoreRequest;
use App\Models\ScheduledJobRun;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Scheduling\ScheduledJobRunner;
use App\ValueObjects\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| The super admin's dashboard: an overview of everything the platform holds
| centrally, and what needs a decision. Every figure is read from the central
| database; an agency's own database is never opened here, so there are no
| booking or customer-activity figures.
|
| Recurring revenue is deliberately absent: one honest figure would need
| monthly, quarterly and annual plans normalised first.
|
| Each read re-checks the policy for what it shows, like the other admin pages,
| since Livewire update requests do not re-run the route middleware.
*/
new #[Title('Dashboard')] class extends Component {
    /**
     * How many rows each short list on the dashboard shows.
     */
    private const LIST_LIMIT = 5;

    /**
     * Rows in the dashboard's agencies table, newest first.
     */
    private const ROSTER_LIMIT = 6;

    /**
     * How many recent audit events are shown.
     */
    private const ACTIVITY_LIMIT = 8;

    /**
     * How far ahead the upcoming renewals look, in days.
     */
    private const RENEWAL_WINDOW_DAYS = 7;

    /**
     * The scheduled job the run confirmation is open for, as its command.
     */
    public ?string $running_job = null;

    /**
     * Whether the scheduled jobs run automatically, as the switch shows it.
     */
    public bool $automatic = false;

    /**
     * Mount the component.
     */
    public function mount(ScheduledJobRunner $runner): void
    {
        $this->authorize('viewAny', Tenant::class);

        $this->automatic = $runner->mode() === ScheduledJobMode::Automatic;
    }

    /**
     * Switch the scheduled jobs between running by hand and automatically.
     */
    public function updatedAutomatic(bool $automatic, ScheduledJobRunner $runner): void
    {
        $this->authorize('runScheduledJobs', Tenant::class);

        $runner->setMode($automatic ? ScheduledJobMode::Automatic : ScheduledJobMode::Manual, Auth::user());

        Flux::toast(variant: 'success', text: $automatic
            ? __('Scheduled jobs now run automatically, whenever the scheduler or the daily ping wakes the app.')
            : __('Scheduled jobs now run only when you press Run now.'));
    }

    /**
     * Open the confirmation to run a scheduled job by hand.
     */
    public function confirmRunJob(string $job): void
    {
        $this->authorize('runScheduledJobs', Tenant::class);
        $this->ensureManual();

        $this->running_job = $this->scheduledJob($job)->value;

        Flux::modal('run-job')->show();
    }

    /**
     * Run the scheduled job the confirmation is open for, now, and report
     * what its command did.
     *
     * Authorized here because Livewire's update requests do not re-run the
     * console's route middleware.
     */
    public function runJob(ScheduledJobRunner $runner): void
    {
        $this->authorize('runScheduledJobs', Tenant::class);
        $this->ensureManual();

        $job = $this->scheduledJob((string) $this->running_job);
        $run = $runner->run($job, ScheduledJobTrigger::Manual, Auth::user());

        $this->reset('running_job');
        unset($this->lastRuns);
        Flux::modals()->close();
        Flux::toast(
            variant: $run->succeeded() ? 'success' : 'danger',
            text: $run->succeeded()
                ? __(':job ran. :summary', ['job' => $job->label(), 'summary' => $run->summary])
                : __(':job failed. :summary', ['job' => $job->label(), 'summary' => $run->summary]),
        );
    }

    /**
     * Get each scheduled job's latest run, keyed by its command.
     *
     * @return \Illuminate\Support\Collection<string, ScheduledJobRun>
     */
    #[Computed]
    public function lastRuns(): \Illuminate\Support\Collection
    {
        return ScheduledJobRun::query()->get()->keyBy(fn (ScheduledJobRun $run): string => $run->command->value);
    }

    /**
     * Determine if the daily ping is set up, so Automatic does something while
     * the hosting's scheduler is off.
     */
    #[Computed]
    public function pingConfigured(): bool
    {
        return (string) config('services.scheduled_jobs.ping_token') !== '';
    }

    /**
     * Refuse running a job by hand while the jobs run automatically: the
     * switch hides Run now then.
     */
    private function ensureManual(): void
    {
        abort_if(app(ScheduledJobRunner::class)->mode() === ScheduledJobMode::Automatic, 409);
    }

    /**
     * Get the scheduled job the run confirmation is open for.
     */
    #[Computed]
    public function runningJob(): ?ScheduledJob
    {
        return ScheduledJob::tryFrom((string) $this->running_job);
    }

    /**
     * Get the scheduled job a command names, refusing any other command.
     */
    private function scheduledJob(string $command): ScheduledJob
    {
        return ScheduledJob::tryFrom($command) ?? abort(404);
    }

    /**
     * Count agencies in each status, every status listed even at zero.
     *
     * @return array<int, int> keyed by TenantStatus value
     */
    #[Computed]
    public function agencyCounts(): array
    {
        $this->authorize('viewAny', Tenant::class);

        $counts = Tenant::query()->toBase()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return collect(TenantStatus::cases())
            ->mapWithKeys(fn (TenantStatus $status): array => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * Get the newest agencies for the dashboard's table, each with its live
     * plan and what it still owes, the balance summed in the same query.
     *
     * @return Collection<int, Tenant>
     */
    #[Computed]
    public function agencyRoster(): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->select('tenants.*')
            ->addSelect(['owed_minor' => SubscriptionInvoice::query()
                ->selectRaw('COALESCE(SUM(amount_minor - amount_paid_minor), 0)')
                ->whereColumn('subscription_invoices.tenant_id', 'tenants.id')
                ->whereIn('status', [SubscriptionInvoiceStatus::Open, SubscriptionInvoiceStatus::PartiallyPaid])])
            ->with(['liveSubscription', 'domains'])
            ->latest('created_at')
            ->limit(self::ROSTER_LIMIT)
            ->get();
    }

    #[Computed]
    public function totalAgencies(): int
    {
        return array_sum($this->agencyCounts);
    }

    /**
     * Get the newest agencies still waiting to be activated.
     *
     * @return Collection<int, Tenant>
     */
    #[Computed]
    public function pendingAgencies(): Collection
    {
        return $this->newestAgenciesIn(TenantStatus::Pending);
    }

    /**
     * Get the newest agencies whose database setup failed and waits for a
     * retry, with what went wrong. One still being set up has no error yet.
     *
     * @return Collection<int, Tenant>
     */
    #[Computed]
    public function failedSetups(): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->where('status', TenantStatus::Provisioning)
            ->whereNotNull('status_reason')
            ->latest('created_at')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * Get the most recently suspended agencies, with their reason.
     *
     * @return Collection<int, Tenant>
     */
    #[Computed]
    public function suspendedAgencies(): Collection
    {
        return $this->newestAgenciesIn(TenantStatus::Suspended);
    }

    /**
     * Count the agency admins' restore requests waiting for a decision.
     */
    #[Computed]
    public function pendingRestoreRequests(): int
    {
        $this->authorize('viewAny', RestoreRequest::class);

        return RestoreRequest::query()->where('status', RestoreRequestStatus::Pending)->count();
    }

    /**
     * Get the subscriptions marked past due, with their agency.
     *
     * @return Collection<int, Subscription>
     */
    #[Computed]
    public function pastDueSubscriptions(): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Subscription::query()->with('tenant')->where('status', SubscriptionStatus::PastDue)->orderBy('id')->limit(self::LIST_LIMIT)->get();
    }

    /**
     * Count live subscriptions in each live status.
     *
     * @return array<int, int> keyed by SubscriptionStatus value
     */
    #[Computed]
    public function liveSubscriptionCounts(): array
    {
        $this->authorize('viewAny', Tenant::class);

        $counts = Subscription::query()->toBase()
            ->whereNotNull('active_for_tenant_id')
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return collect(SubscriptionStatus::cases())
            ->filter(fn (SubscriptionStatus $status): bool => $status->isLive())
            ->mapWithKeys(fn (SubscriptionStatus $status): array => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    /**
     * Count live agencies on each tier, every tier listed even at zero.
     *
     * @return array<int, int> keyed by PlanTier value
     */
    #[Computed]
    public function liveTiers(): array
    {
        $this->authorize('viewAny', Tenant::class);

        $counts = Subscription::query()->toBase()
            ->whereNotNull('active_for_tenant_id')
            ->selectRaw('tier, COUNT(*) as aggregate')
            ->groupBy('tier')
            ->pluck('aggregate', 'tier');

        return collect(PlanTier::cases())
            ->mapWithKeys(fn (PlanTier $tier): array => [$tier->value => (int) ($counts[$tier->value] ?? 0)])
            ->all();
    }

    /**
     * Count live subscriptions on each plan, most common first.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function livePlans(): array
    {
        $this->authorize('viewAny', Tenant::class);

        return Subscription::query()->toBase()
            ->whereNotNull('active_for_tenant_id')
            ->selectRaw('plan_name, COUNT(*) as aggregate')
            ->groupBy('plan_name')
            ->orderByDesc('aggregate')
            ->orderBy('plan_name')
            ->pluck('aggregate', 'plan_name')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Count agencies with no live subscription at all.
     */
    #[Computed]
    public function agenciesWithoutSubscription(): int
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->whereNotIn('id', Subscription::query()->select('active_for_tenant_id')->whereNotNull('active_for_tenant_id'))
            ->count();
    }

    /**
     * Get live subscriptions that renew within the renewal window, soonest first.
     *
     * @return Collection<int, Subscription>
     */
    #[Computed]
    public function upcomingRenewals(): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Subscription::query()
            ->with('tenant')
            ->whereNotNull('active_for_tenant_id')
            ->whereDate('next_billing_on', '>=', today())
            ->whereDate('next_billing_on', '<=', today()->addDays(self::RENEWAL_WINDOW_DAYS))
            ->orderBy('next_billing_on')
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * Count active and deactivated users in each agency role, every role listed.
     *
     * Super admins are left out: this is the people the platform serves.
     *
     * @return list<array{label: string, active: int, deactivated: int}>
     */
    #[Computed]
    public function people(): array
    {
        $this->authorize('viewAny', Tenant::class);

        $rows = User::query()->toBase()
            ->where('role', '!=', Role::SuperAdmin)
            ->selectRaw('role, is_active, COUNT(*) as aggregate')
            ->groupBy('role', 'is_active')
            ->get();

        $countOf = fn (Role $role, bool $active): int => (int) $rows
            ->filter(fn (object $row): bool => (int) $row->role === $role->value && (bool) $row->is_active === $active)
            ->sum('aggregate');

        return array_map(fn (array $group): array => [
            'label' => $group[1],
            'active' => $countOf($group[0], true),
            'deactivated' => $countOf($group[0], false),
        ], [
            [Role::Admin, __('Admins')],
            [Role::Manager, __('Managers')],
            [Role::Staff, __('Staff')],
            [Role::Customer, __('Customers')],
        ]);
    }

    /**
     * Get agencies that have no active admin left, a governance gap.
     *
     * @return Collection<int, Tenant>
     */
    #[Computed]
    public function agenciesWithoutAdmin(): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->whereDoesntHave('staff', fn (Builder $query) => $query->where('role', Role::Admin)->where('is_active', true))
            ->orderBy('id')
            ->get();
    }

    /**
     * Count the invoices still owed after their due date.
     */
    #[Computed]
    public function overdueInvoiceCount(): int
    {
        $this->authorize('viewAny', SubscriptionInvoice::class);

        return SubscriptionInvoice::query()->overdue(today())->count();
    }

    /**
     * Get what is still owed on overdue invoices.
     */
    #[Computed]
    public function overdueOwed(): Money
    {
        $this->authorize('viewAny', SubscriptionInvoice::class);

        return $this->owedOn(SubscriptionInvoice::query()->overdue(today()));
    }

    /**
     * Get what is still owed on every unsettled invoice, due yet or not.
     */
    #[Computed]
    public function outstandingOwed(): Money
    {
        $this->authorize('viewAny', SubscriptionInvoice::class);

        return $this->owedOn(SubscriptionInvoice::query()->whereIn('status', [SubscriptionInvoiceStatus::Open, SubscriptionInvoiceStatus::PartiallyPaid]));
    }

    /**
     * Get the money received so far this calendar month.
     */
    #[Computed]
    public function receivedThisMonth(): Money
    {
        $this->authorize('viewAny', SubscriptionInvoice::class);

        $receivedMinor = SubscriptionPayment::query()
            ->countingAsPaid()
            ->where('paid_at', '>=', now()->startOfMonth())
            ->where('paid_at', '<=', now())
            ->sum('amount_minor');

        return Money::ofMinor((int) $receivedMinor, config('tenancy.billing_currency'));
    }

    /**
     * Get the most recent payments received, with their agency and invoice.
     *
     * @return Collection<int, SubscriptionPayment>
     */
    #[Computed]
    public function latestPayments(): Collection
    {
        $this->authorize('viewAny', SubscriptionInvoice::class);

        return SubscriptionPayment::query()
            ->with(['tenant', 'invoice'])
            ->countingAsPaid()
            ->latest('paid_at')
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * @return Collection<int, PlatformAuditEvent>
     */
    #[Computed]
    public function recentActivity(): Collection
    {
        $this->authorize('viewAny', PlatformAuditEvent::class);

        return PlatformAuditEvent::query()->latest('created_at')->latest('id')->limit(self::ACTIVITY_LIMIT)->get();
    }

    /**
     * Get the agencies that most recently entered the given status.
     *
     * @return Collection<int, Tenant>
     */
    private function newestAgenciesIn(TenantStatus $status): Collection
    {
        $this->authorize('viewAny', Tenant::class);

        return Tenant::query()
            ->where('status', $status)
            ->latest('status_changed_at')
            ->latest('created_at')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * Sum what is still owed on the given invoices, in minor units, by the
     * database. Every invoice is billed in the platform's billing currency.
     *
     * @param  Builder<SubscriptionInvoice>  $invoices
     */
    private function owedOn(Builder $invoices): Money
    {
        $owedMinor = $invoices->selectRaw('COALESCE(SUM(amount_minor - amount_paid_minor), 0) as owed_minor')->value('owed_minor');

        return Money::ofMinor((int) $owedMinor, config('tenancy.billing_currency'));
    }
}; ?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Dashboard') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Everything on the platform at a glance, and what needs a decision.') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('admin.tenants.create')" wire:navigate>
            {{ __('Onboard an agency') }}
        </flux:button>
    </div>

    @if ($this->totalAgencies === 0)
        <flux:card class="flex flex-col items-center gap-3 py-12 text-center">
            <flux:icon.building-office-2 class="size-10 text-zinc-400" />
            <flux:heading size="lg">{{ __('No agencies yet') }}</flux:heading>
            <flux:text class="max-w-md">{{ __('Once you onboard the first agency, its status, subscription, billing and activity show up here.') }}</flux:text>
            <flux:button variant="primary" icon="plus" :href="route('admin.tenants.create')" class="mt-2" wire:navigate>
                {{ __('Onboard an agency') }}
            </flux:button>
        </flux:card>
    @else
        {{-- Headline figures --}}
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <a href="{{ route('admin.tenants.index') }}" wire:navigate class="block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent-content">
                <flux:card class="h-full transition hover:border-zinc-300 dark:hover:border-zinc-600">
                    <flux:text size="sm" class="font-semibold uppercase tracking-wide">{{ __('Agencies') }}</flux:text>
                    <div class="mt-2 text-3xl font-bold text-ink tabular-nums dark:text-white">{{ $this->totalAgencies }}</div>
                    <flux:text size="sm" class="mt-1">{{ __(':count active', ['count' => $this->agencyCounts[TenantStatus::Active->value]]) }}</flux:text>
                </flux:card>
            </a>

            <a href="{{ route('admin.invoices.overdue') }}" wire:navigate class="block rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent-content">
                <flux:card class="h-full transition hover:border-zinc-300 dark:hover:border-zinc-600">
                    <flux:text size="sm" class="font-semibold uppercase tracking-wide">{{ __('Overdue') }}</flux:text>
                    <div @class([
                        'mt-2 text-3xl font-bold tabular-nums',
                        'text-stamp-suspended' => $this->overdueInvoiceCount > 0,
                        'text-ink dark:text-white' => $this->overdueInvoiceCount === 0,
                    ])>{{ $this->overdueOwed->format() }}</div>
                    <flux:text size="sm" class="mt-1">{{ trans_choice(':count overdue invoice|:count overdue invoices', $this->overdueInvoiceCount) }}</flux:text>
                </flux:card>
            </a>

            <flux:card>
                <flux:text size="sm" class="font-semibold uppercase tracking-wide">{{ __('Still owed') }}</flux:text>
                <div class="mt-2 text-3xl font-bold text-ink tabular-nums dark:text-white">{{ $this->outstandingOwed->format() }}</div>
                <flux:text size="sm" class="mt-1">{{ __('On every unsettled invoice') }}</flux:text>
            </flux:card>

            <flux:card>
                <flux:text size="sm" class="font-semibold uppercase tracking-wide">{{ __('Received this month') }}</flux:text>
                <div class="mt-2 text-3xl font-bold text-ink tabular-nums dark:text-white">{{ $this->receivedThisMonth->format() }}</div>
                <flux:text size="sm" class="mt-1">{{ now()->format('F Y') }}</flux:text>
            </flux:card>
        </div>

        <div class="grid grid-cols-[minmax(0,1fr)] items-start gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
            {{-- The agencies, each with its entry stamp --}}
            <flux:card class="flex flex-col gap-2 p-0!">
                <div class="flex items-baseline justify-between gap-4 border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <flux:heading size="lg" level="2">{{ __('Agencies') }}</flux:heading>
                    <flux:link :href="route('admin.tenants.index')" variant="subtle" class="text-sm font-semibold" wire:navigate>{{ __('All agencies') }}</flux:link>
                </div>

                <flux:table class="[&_td:first-child]:ps-5! [&_td:last-child]:pe-5! [&_th:first-child]:ps-5! [&_th:last-child]:pe-5!">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Agency') }}</flux:table.column>
                        <flux:table.column>{{ __('Standing') }}</flux:table.column>
                        <flux:table.column class="max-sm:hidden">{{ __('Plan') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Owed') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->agencyRoster as $agency)
                            @php($plan = $agency->liveSubscription)
                            <flux:table.row :key="'roster-'.$agency->id">
                                <flux:table.cell>
                                    <flux:link :href="route('admin.tenants.show', $agency)" variant="ghost" class="font-semibold" wire:navigate>{{ $agency->name ?? $agency->id }}</flux:link>
                                    <flux:text size="sm">{{ $agency->domains->first()?->domain ?? $agency->id }}</flux:text>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <x-entry-stamp :status="$agency->status" :date="$agency->status_changed_at ?? $agency->created_at" />
                                </flux:table.cell>
                                <flux:table.cell class="max-sm:hidden">
                                    @if ($plan)
                                        {{ $plan->plan_name }}
                                    @else
                                        <flux:text size="sm">{{ __('No plan') }}</flux:text>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end" class="font-semibold tabular-nums">
                                    {{ Money::ofMinor((int) $agency->getAttribute('owed_minor'), config('tenancy.billing_currency'))->format() }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>

            {{-- Needs attention: every row names what is waiting and where it is decided --}}
            <flux:card class="flex flex-col p-0!">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <flux:heading size="lg" level="2">{{ __('Needs attention') }}</flux:heading>
                </div>

                @php($pending = $this->pendingAgencies)
                @php($suspended = $this->suspendedAgencies)
                @php($failedSetups = $this->failedSetups)

                <div class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @if ($pending->isEmpty() && $suspended->isEmpty() && $failedSetups->isEmpty() && $this->pastDueSubscriptions->isEmpty() && $this->agenciesWithoutAdmin->isEmpty() && $this->pendingRestoreRequests === 0)
                        <flux:text class="px-5 py-6">{{ __('Nothing needs a decision right now.') }}</flux:text>
                    @endif

                    @if ($this->pendingRestoreRequests > 0)
                        <x-attention-row :heading="__('Restore requests')" :title="trans_choice(':count request waiting|:count requests waiting', $this->pendingRestoreRequests)" :href="route('admin.restore-requests.index')" :action="__('Decide')" primary />
                    @endif

                    @foreach ($failedSetups as $agency)
                        <x-attention-row :heading="$loop->first ? __('Setup failed') : null" :title="$agency->name ?? $agency->id" :detail="$agency->status_reason" :href="route('admin.tenants.show', $agency)" :action="__('Retry setup')" primary />
                    @endforeach

                    @foreach ($pending as $agency)
                        <x-attention-row :heading="$loop->first ? __('Waiting to be activated') : null" :title="$agency->name ?? $agency->id" :href="route('admin.tenants.show', $agency)" :action="__('Open')" />
                    @endforeach

                    @foreach ($this->pastDueSubscriptions as $subscription)
                        <x-attention-row :heading="$loop->first ? __('Subscription past due') : null" :title="($subscription->tenant?->name ?? $subscription->tenant_id).' · '.$subscription->plan_name" :href="route('admin.tenants.show', $subscription->tenant_id)" :action="__('Open')" />
                    @endforeach

                    @foreach ($suspended as $agency)
                        <x-attention-row :heading="$loop->first ? __('Suspended') : null" :title="$agency->name ?? $agency->id" :detail="$agency->status_reason" :href="route('admin.tenants.show', $agency)" :action="__('Open')" />
                    @endforeach

                    @foreach ($this->agenciesWithoutAdmin->take(5) as $agency)
                        <x-attention-row :heading="$loop->first ? __('No active admin') : null" :title="$agency->name ?? $agency->id" :href="route('admin.tenants.show', $agency)" :action="__('Assign')" />
                    @endforeach
                </div>
            </flux:card>
        </div>

        <div class="grid gap-6 lg:grid-cols-3">
            {{-- Agencies by status, each in its stamp --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg" level="2">{{ __('Agencies by status') }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach (TenantStatus::cases() as $status)
                        <li>
                            <a href="{{ route('admin.tenants.index', ['status' => $status->value]) }}" wire:navigate class="flex items-center justify-between gap-3 py-2.5 hover:underline">
                                <x-entry-stamp :status="$status" />
                                <span class="font-semibold tabular-nums">{{ $this->agencyCounts[$status->value] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </flux:card>

            {{-- Subscriptions --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg" level="2">{{ __('Subscriptions') }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($this->liveSubscriptionCounts as $statusValue => $count)
                        @php($subscriptionStatus = SubscriptionStatus::from($statusValue))
                        <li class="flex items-center justify-between gap-3 py-2">
                            <flux:badge :color="$subscriptionStatus->color()" size="sm">{{ $subscriptionStatus->label() }}</flux:badge>
                            <span class="font-semibold tabular-nums">{{ $count }}</span>
                        </li>
                    @endforeach

                    <li class="flex items-center justify-between gap-3 py-2">
                        <flux:text>{{ __('Agencies with no plan') }}</flux:text>
                        <span class="font-semibold tabular-nums">{{ $this->agenciesWithoutSubscription }}</span>
                    </li>
                </ul>

                <div>
                    <flux:text size="sm" class="mb-1">{{ __('Live agencies by tier') }}</flux:text>

                    <div class="flex flex-wrap gap-2">
                        @foreach ($this->liveTiers as $tierValue => $count)
                            @php($planTier = PlanTier::from($tierValue))
                            <flux:badge size="sm" :color="$planTier->color()">{{ $planTier->label() }} · {{ $count }}</flux:badge>
                        @endforeach
                    </div>
                </div>

                @if ($this->livePlans)
                    <div>
                        <flux:text size="sm" class="mb-1">{{ __('Plans in use') }}</flux:text>

                        <div class="flex flex-wrap gap-2">
                            @foreach ($this->livePlans as $planName => $count)
                                <flux:badge size="sm" color="zinc">{{ $planName }} · {{ $count }}</flux:badge>
                            @endforeach
                        </div>
                    </div>
                @endif
            </flux:card>

            {{-- People --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg" level="2">{{ __('People') }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @foreach ($this->people as $group)
                        <li class="flex items-center justify-between gap-3 py-2">
                            <flux:text>{{ $group['label'] }}</flux:text>
                            <span class="text-end">
                                <span class="font-semibold tabular-nums">{{ $group['active'] }}</span>
                                @if ($group['deactivated'] > 0)
                                    <flux:text size="sm" class="inline">{{ __('+ :count deactivated', ['count' => $group['deactivated']]) }}</flux:text>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </flux:card>
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            {{-- Upcoming renewals --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg" level="2">{{ __('Renewing in the next 7 days') }}</flux:heading>

                @forelse ($this->upcomingRenewals as $subscription)
                    <div class="flex items-center justify-between gap-3">
                        <flux:link :href="route('admin.tenants.show', $subscription->tenant_id)" wire:navigate>{{ $subscription->tenant?->name ?? $subscription->tenant_id }}</flux:link>
                        <flux:text size="sm" class="text-end tabular-nums">
                            {{ Money::ofMinor($subscription->amount_minor, $subscription->currency)->format() }}
                            · {{ $subscription->next_billing_on?->toFormattedDateString() }}
                        </flux:text>
                    </div>
                @empty
                    <flux:text>{{ __('No subscription renews this week.') }}</flux:text>
                @endforelse
            </flux:card>

            {{-- Latest payments --}}
            <flux:card class="flex flex-col gap-4">
                <flux:heading size="lg" level="2">{{ __('Latest payments') }}</flux:heading>

                @forelse ($this->latestPayments as $payment)
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <flux:link :href="route('admin.tenants.show', $payment->tenant_id)" wire:navigate>{{ $payment->tenant?->name ?? $payment->tenant_id }}</flux:link>
                            <flux:text size="sm">{{ $payment->invoice->reference }} · {{ $payment->method->label() }}</flux:text>
                        </div>
                        <div class="text-end">
                            <span class="font-semibold tabular-nums">{{ Money::ofMinor($payment->amount_minor, $payment->currency)->format() }}</span>
                            <flux:text size="sm">{{ $payment->paid_at?->toFormattedDateString() }}</flux:text>
                        </div>
                    </div>
                @empty
                    <flux:text>{{ __('No payments have been received yet.') }}</flux:text>
                @endforelse
            </flux:card>
        </div>

        {{-- Recent activity --}}
        <section class="flex flex-col gap-4">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <flux:heading size="lg" level="2">{{ __('Recent activity') }}</flux:heading>

                <flux:link :href="route('admin.audit.index')" variant="subtle" class="text-sm" wire:navigate>
                    {{ __('View the full audit log') }}
                </flux:link>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Action') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Agency') }}</flux:table.column>
                    <flux:table.column class="max-sm:hidden">{{ __('By') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('When') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->recentActivity as $event)
                        <flux:table.row :key="$event->id">
                            <flux:table.cell class="align-top">
                                <span class="font-medium text-zinc-800 dark:text-white">{{ $event->action->label() }}</span>
                                @foreach ($event->changeSummary() as $change)
                                    <flux:text size="sm" class="font-mono">{{ $change }}</flux:text>
                                @endforeach
                            </flux:table.cell>
                            <flux:table.cell class="align-top max-md:hidden">{{ $event->tenant_label ?? __('Platform') }}</flux:table.cell>
                            <flux:table.cell class="align-top max-sm:hidden">{{ $event->actor_label ?? __('System') }}</flux:table.cell>
                            <flux:table.cell align="end" class="align-top whitespace-nowrap">
                                <time datetime="{{ $event->created_at?->toIso8601String() }}" title="{{ $event->created_at?->toDayDateTimeString() }}">{{ $event->created_at?->diffForHumans() }}</time>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4" class="py-8 text-center">{{ __('No platform activity has been recorded yet.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </section>
    @endif

    {{-- Scheduled jobs: run by hand, or automatically whenever the app is woken --}}
    <flux:card class="flex flex-col p-0!" data-test="scheduled-jobs">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
            <div class="min-w-0">
                <flux:heading size="lg" level="2">{{ __('Scheduled jobs') }}</flux:heading>
                <flux:text size="sm" class="mt-1">
                    {{ $automatic
                        ? __('Each job runs when it is due, whenever the scheduler or the daily ping wakes the app.')
                        : __('Nothing runs on its own: press Run now when a job should run.') }}
                </flux:text>
            </div>

            <flux:switch wire:model.live="automatic" :label="__('Run automatically')" align="left" data-test="scheduled-jobs-switch" />
        </div>

        @if ($automatic && ! $this->pingConfigured)
            <flux:callout variant="warning" icon="exclamation-triangle" class="mx-5 mt-4" :heading="__('The daily ping is not set up.')" data-test="ping-missing">
                <flux:callout.text>{{ __('Jobs run only while the hosting\'s scheduler is on. Set SCHEDULED_JOBS_PING_TOKEN and a daily cron ping, or switch back to running them by hand.') }}</flux:callout.text>
            </flux:callout>
        @endif

        <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
            @foreach (ScheduledJob::cases() as $job)
                @php($lastRun = $this->lastRuns->get($job->value))

                <li wire:key="job-{{ $job->value }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
                    <div class="min-w-0">
                        <span class="font-semibold text-zinc-800 dark:text-white">{{ $job->label() }}</span>
                        <flux:text size="sm">{{ $job->description() }} · {{ $job->frequency() }}</flux:text>
                        <flux:text size="sm" class="mt-1" data-test="last-run-{{ $job->value }}">
                            @if ($lastRun)
                                @if (! $lastRun->succeeded())
                                    <flux:badge size="sm" color="red" inset="top bottom">{{ __('Failed') }}</flux:badge>
                                @endif
                                {{ __('Last ran :when, :trigger: :summary', ['when' => $lastRun->finished_at->diffForHumans(), 'trigger' => $lastRun->trigger->label(), 'summary' => $lastRun->summary ?: '—']) }}
                            @else
                                {{ __('Never run yet.') }}
                            @endif
                        </flux:text>
                    </div>

                    @unless ($automatic)
                        <flux:button size="sm" icon="play" wire:click="confirmRunJob('{{ $job->value }}')">{{ __('Run now') }}</flux:button>
                    @endunless
                </li>
            @endforeach
        </ul>
    </flux:card>

    <flux:modal name="run-job" class="md:w-[28rem]">
        @if ($this->runningJob)
            <form wire:submit="runJob" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Run ":job" now?', ['job' => $this->runningJob->label()]) }}</flux:heading>
                    <flux:text class="mt-2">{{ $this->runningJob->description() }}</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary">{{ __('Run now') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
