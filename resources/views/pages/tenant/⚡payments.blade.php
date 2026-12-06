<?php

use App\Enums\BookingApprovalStatus;
use App\Enums\BookingPaymentStatus;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Tenant;
use App\Services\Payment\StripePaymentSync;
use App\ValueObjects\Money;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/*
| Every payment the agency took, for its Managers and its Admin (CP-11,
| capstone manager `payments`, `invoices/stats`, `payments/sync`): the money
| received, refunded and still owed, how its live bookings stand, and each
| payment, newest first. A manager can ask Stripe for card payments whose
| webhook never arrived (StripePaymentSync); each is recorded once, as the
| webhook would have.
|
| Reading is never plan-gated; the sync is refused while the agency is
| read-only (PaymentPolicy). Customers' names and money are read in the view
| and wrapped in <x-tenant.masked>.
*/
new #[Title('Payments')] class extends Component {
    use WithPagination;

    /**
     * A payment or booking reference to look for.
     */
    #[Url(except: '')]
    public string $search = '';

    /**
     * A PaymentMethod value, or empty for every method.
     */
    #[Url(except: '')]
    public string $method = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', Payment::class);
    }

    /**
     * Return to the first page when a filter changes.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'method'], true)) {
            $this->resetPage();
        }
    }

    /**
     * Ask Stripe for card payments the agency has not recorded, and record
     * the ones it took.
     */
    public function syncWithStripe(StripePaymentSync $sync): void
    {
        $this->authorize('sync', Payment::class);

        $result = $sync->recordMissingPayments();

        unset($this->payments, $this->totals, $this->liveBookings);

        if ($result['checked'] === 0) {
            Flux::toast(text: __('No card payment link is waiting on Stripe. Nothing is missing.'));

            return;
        }

        $summary = trans_choice('Checked :count Stripe invoice: |Checked :count Stripe invoices: ', $result['checked'])
            .trans_choice(':count payment recorded.|:count payments recorded.', $result['recorded']);

        if ($result['failed'] > 0) {
            Flux::toast(variant: 'warning', text: $summary.' '.__('Stripe could not answer for :count; try again in a moment.', ['count' => $result['failed']]));

            return;
        }

        Flux::toast(variant: $result['recorded'] > 0 ? 'success' : null, text: $summary);
    }

    /**
     * Get the agency of the current request.
     */
    #[Computed]
    public function agency(): Tenant
    {
        $agency = tenant();

        abort_unless($agency instanceof Tenant, 404);

        return $agency;
    }

    /**
     * Get one page of payments, newest first, with their bookings.
     *
     * Authorized again here because every filter and page change is a
     * Livewire update request, which does not re-run the route's checks.
     *
     * @return LengthAwarePaginator<int, Payment>
     */
    #[Computed]
    public function payments(): LengthAwarePaginator
    {
        $this->authorize('viewAny', Payment::class);

        $search = trim($this->search);

        return Payment::query()
            ->with('booking')
            ->when(PaymentMethod::tryFrom((int) $this->method), fn (Builder $query, PaymentMethod $method) => $query->where('method', $method))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'like', "%{$search}%")
                ->orWhereHas('booking', fn (Builder $query) => $query->where('reference', 'like', "%{$search}%"))))
            ->latest('paid_at')
            ->latest('id')
            ->paginate(25);
    }

    /**
     * Get the money received, refunded and still owed, per currency: one in
     * the usual case, more only if the agency changed its currency.
     *
     * @return array<string, array{received: Money, refunded: Money, owed: Money}>
     */
    #[Computed]
    public function totals(): array
    {
        $this->authorize('viewAny', Payment::class);

        $received = Payment::query()->countingAsPaid()->groupBy('currency')->selectRaw('currency, SUM(amount_minor) as minor')->pluck('minor', 'currency');
        $refunded = Refund::query()->countingAsRefunded()->groupBy('currency')->selectRaw('currency, SUM(amount_minor) as minor')->pluck('minor', 'currency');
        $owed = Booking::query()
            ->whereIn('approval_status', [BookingApprovalStatus::Pending, BookingApprovalStatus::Approved])
            ->whereColumn('amount_paid_minor', '<', 'total_minor')
            ->groupBy('currency')
            ->selectRaw('currency, SUM(total_minor - amount_paid_minor) as minor')
            ->pluck('minor', 'currency');

        $currencies = $received->keys()->merge($refunded->keys())->merge($owed->keys())->unique()->sort()->values();

        if ($currencies->isEmpty() && is_string($this->agency->currency)) {
            $currencies = collect([$this->agency->currency]);
        }

        return $currencies->mapWithKeys(fn (string $currency): array => [$currency => [
            'received' => Money::ofMinor((int) ($received[$currency] ?? 0), $currency),
            'refunded' => Money::ofMinor((int) ($refunded[$currency] ?? 0), $currency),
            'owed' => Money::ofMinor((int) ($owed[$currency] ?? 0), $currency),
        ]])->all();
    }

    /**
     * Count the live bookings (waiting for approval or approved) by how much
     * of them has been paid.
     *
     * @return array<int, array{status: BookingPaymentStatus, count: int}>
     */
    #[Computed]
    public function liveBookings(): array
    {
        $this->authorize('viewAny', Payment::class);

        $counts = Booking::query()
            ->whereIn('approval_status', [BookingApprovalStatus::Pending, BookingApprovalStatus::Approved])
            ->groupBy('payment_status')
            ->selectRaw('payment_status, COUNT(*) as aggregate')
            ->pluck('aggregate', 'payment_status');

        return collect(BookingPaymentStatus::cases())
            ->map(fn (BookingPaymentStatus $status): array => ['status' => $status, 'count' => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }
}; ?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Payments') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Every payment the agency took, cash, transfer and card, with what came in, what went back and what is still owed.') }}</flux:text>
        </div>

        @can('sync', \App\Models\Payment::class)
            <flux:button icon="arrow-path" wire:click="syncWithStripe" wire:loading.attr="disabled">{{ __('Check Stripe for missing payments') }}</flux:button>
        @endcan
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    <div class="grid gap-6 lg:grid-cols-3">
        <flux:card class="flex flex-col gap-3 lg:col-span-2">
            <flux:heading size="lg" level="2">{{ __('Money') }}</flux:heading>

            @foreach ($this->totals as $currency => $total)
                <dl class="grid grid-cols-3 gap-3" wire:key="totals-{{ $currency }}" data-test="totals-{{ $currency }}">
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Received') }}</dt>
                        <dd class="font-medium tabular-nums"><x-tenant.masked>{{ $total['received']->format() }}</x-tenant.masked></dd>
                    </div>
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Refunded') }}</dt>
                        <dd class="font-medium tabular-nums"><x-tenant.masked>{{ $total['refunded']->format() }}</x-tenant.masked></dd>
                    </div>
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Still owed') }}</dt>
                        <dd class="font-semibold tabular-nums"><x-tenant.masked>{{ $total['owed']->format() }}</x-tenant.masked></dd>
                    </div>
                </dl>
            @endforeach

            <flux:text size="sm">{{ __('Still owed counts bookings waiting for approval or approved.') }}</flux:text>
        </flux:card>

        <flux:card class="flex flex-col gap-3">
            <flux:heading size="lg" level="2">{{ __('Live bookings') }}</flux:heading>

            <dl class="flex flex-col gap-2">
                @foreach ($this->liveBookings as $row)
                    <div class="flex items-center justify-between gap-3" wire:key="live-{{ $row['status']->value }}">
                        <dt><flux:badge :color="$row['status']->color()" size="sm">{{ $row['status']->label() }}</flux:badge></dt>
                        <dd class="font-medium tabular-nums" data-test="live-{{ $row['status']->value }}">{{ $row['count'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </flux:card>
    </div>

    <section class="flex flex-col gap-4">
        <flux:heading size="lg" level="2">{{ __('Every payment') }}</flux:heading>

        <div class="flex flex-col gap-3 sm:flex-row">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :placeholder="__('Search by payment or booking reference')"
                :aria-label="__('Search payments')"
                clearable
                class="sm:max-w-sm"
            />

            <flux:select wire:model.live="method" :aria-label="__('Filter by how it was paid')" class="sm:max-w-56">
                <flux:select.option value="">{{ __('Every method') }}</flux:select.option>

                @foreach (PaymentMethod::cases() as $case)
                    <flux:select.option :value="$case->value">{{ $case->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <flux:table :paginate="$this->payments">
            <flux:table.columns>
                <flux:table.column>{{ __('Payment') }}</flux:table.column>
                <flux:table.column class="max-md:hidden">{{ __('Booking') }}</flux:table.column>
                <flux:table.column class="max-sm:hidden">{{ __('Paid on') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->payments as $payment)
                    <flux:table.row :key="$payment->id">
                        <flux:table.cell>
                            <span class="font-medium">{{ $payment->reference }}</span>
                            <flux:text size="sm">{{ $payment->method->label() }}</flux:text>
                        </flux:table.cell>

                        <flux:table.cell class="max-md:hidden">
                            @if ($payment->booking)
                                <flux:link :href="route('tenant.bookings.show', $payment->booking->id)" wire:navigate>{{ $payment->booking->reference }}</flux:link>
                                <flux:text size="sm"><x-tenant.masked>{{ $payment->booking->customer_name }}</x-tenant.masked></flux:text>
                            @else
                                —
                            @endif
                        </flux:table.cell>

                        <flux:table.cell class="max-sm:hidden">{{ $payment->paid_at?->toFormattedDateString() ?? '—' }}</flux:table.cell>

                        <flux:table.cell>
                            <flux:badge :color="$payment->status->color()" size="sm" inset="top bottom">{{ $payment->status->label() }}</flux:badge>
                        </flux:table.cell>

                        <flux:table.cell align="end"><x-tenant.masked>{{ $payment->amount->format() }}</x-tenant.masked></flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="py-12 text-center">
                            {{ $search !== '' || $method !== '' ? __('No payments match.') : __('No payments have been taken yet.') }}
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>
</div>
