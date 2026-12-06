<?php

use App\Enums\BookingApprovalStatus;
use App\Enums\FulfilmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PlanFeature;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\StripeGateway;
use App\ValueObjects\Money;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Stripe\Exception\ApiErrorException;

/*
| One booking at the desk (TS-4): its three statuses (the manager's
| decision, the money, whether the guest came), its lines with the guest's
| answers to each listing's booking questions (CP-10, masked like the
| customer's details), what was paid and refunded, and the balance. Staff
| take cash or a bank transfer against it, never more than is owed, or make a
| Stripe link for the guest to pay it by card, or have Stripe email them the
| invoice (StripePayments, CP-13), and mark by hand that the guest checked in,
| was served or never came: how a booking completes without QR check-in. A
| booking paid through its Stripe invoice has Stripe's receipt to open (CP-13).
|
| Recording a payment needs Bookings; marking whether the guest came and
| reading never do. PaymentService and FulfilmentService check every rule
| again under the booking's lock. Customers' details and money are read in
| the view and wrapped in <x-tenant.masked>; the amount typed is staff's own.
*/
new #[Title('Booking')] class extends Component {
    #[Locked]
    public int $booking_id;

    /**
     * The amount being recorded, in major units, such as "400.00".
     */
    public string $amount = '';

    public int $method = 1;

    public string $paid_on = '';

    /**
     * The card payment link last made for the booking, shown to copy.
     */
    public string $payment_link = '';

    /**
     * Stripe's receipt for the booking's card payment, once asked for.
     */
    public string $receipt_url = '';

    /**
     * Mount the component on one of the agency's bookings.
     */
    public function mount(int $booking): void
    {
        $found = Booking::query()->findOrFail($booking);
        $this->authorize('view', $found);

        $this->booking_id = $found->id;
    }

    /**
     * Open the payment form, starting at what is still owed, paid today.
     */
    public function openPayment(): void
    {
        $this->authorize('recordPayment', $this->booking);

        $this->resetErrorBag();
        $this->amount = $this->booking->balance()->toDecimal();
        $this->method = PaymentMethod::Cash->value;
        $this->paid_on = today()->toDateString();

        Flux::modal('record-payment')->show();
    }

    /**
     * Record the payment the form describes.
     */
    public function recordPayment(PaymentService $payments): void
    {
        $booking = $this->booking;
        $this->authorize('recordPayment', $booking);

        $this->validate([
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/', 'not_regex:/^0*(\.0*)?$/'],
            'method' => ['required', 'in:'.PaymentMethod::Cash->value.','.PaymentMethod::BankTransfer->value],
            'paid_on' => ['required', 'date_format:Y-m-d'],
        ], [
            'amount.regex' => __('Enter the amount as a number with at most two decimal places, without commas.'),
            'amount.not_regex' => __('The amount must be more than zero.'),
            'method.in' => __('Record cash or a bank transfer; card payments come in through Stripe.'),
        ]);

        $payment = $payments->recordByStaff($booking, Money::parse($this->amount, $booking->currency), PaymentMethod::from($this->method), Carbon::parse($this->paid_on), Auth::user());

        $this->reset('amount', 'paid_on');
        unset($this->booking, $this->payments);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __(':amount recorded as :reference.', ['amount' => $payment->amount->format(), 'reference' => $payment->reference]));
    }

    /**
     * Make (or reuse) the Stripe page where the guest pays what is still
     * owed by card, and show its link to copy and send (CP-2: a walk-in can
     * be sent one straight away). Money counts only once Stripe's webhook
     * says it arrived.
     */
    public function makePaymentLink(StripeGateway $stripe): void
    {
        $booking = $this->booking;
        $this->authorize('sendPaymentLink', $booking);
        $this->resetErrorBag();

        try {
            $this->payment_link = $stripe->balanceInvoiceUrl($booking);
        } catch (InvalidArgumentException) {
            $this->addError('booking', __(':reference takes no card payment now: it is closed, or nothing is owed.', ['reference' => $booking->reference]));

            return;
        } catch (ApiErrorException $refused) {
            report($refused);
            Flux::toast(variant: 'danger', text: __('Stripe did not make the link. Try again in a moment, or take the payment another way.'));

            return;
        }

        unset($this->booking);
        Flux::modal('payment-link')->show();
    }

    /**
     * Have Stripe email the guest the invoice for what is still owed (CP-13),
     * the same invoice the card payment link opens.
     */
    public function emailInvoice(StripeGateway $stripe): void
    {
        $booking = $this->booking;
        $this->authorize('sendPaymentLink', $booking);
        $this->resetErrorBag();

        try {
            $sentTo = $stripe->emailBalanceInvoice($booking);
        } catch (InvalidArgumentException) {
            $this->addError('booking', __(':reference takes no card payment now: it is closed, or nothing is owed.', ['reference' => $booking->reference]));

            return;
        } catch (ApiErrorException $refused) {
            report($refused);
            Flux::toast(variant: 'danger', text: __('Stripe did not send the invoice. Try again in a moment, or send the payment link yourself.'));

            return;
        }

        unset($this->booking);
        Flux::toast(variant: 'success', text: __('Stripe emailed the invoice to :email.', ['email' => $sentTo]));
    }

    /**
     * Fetch Stripe's receipt for the booking's card payment (CP-13) and show
     * its link. Hidden like the rest of the money while the agency is Closed.
     */
    public function openReceipt(StripeGateway $stripe): void
    {
        $booking = $this->booking;
        $this->authorize('view', $booking);
        abort_if($this->agency->status->hidesCustomersAndMoney() || ! $this->hasCardReceipt, 404);

        try {
            $this->receipt_url = $stripe->receiptUrl($booking);
        } catch (InvalidArgumentException|ApiErrorException $unavailable) {
            report($unavailable);
            Flux::toast(variant: 'danger', text: __('Stripe has no receipt to give for :reference right now. Try again in a moment.', ['reference' => $booking->reference]));

            return;
        }

        Flux::modal('card-receipt')->show();
    }

    /**
     * Mark by hand that the guest checked in, was served, or never came.
     */
    public function markFulfilment(FulfilmentService $fulfilment, string $step): void
    {
        $booking = $this->booking;
        $this->authorize('markFulfilment', $booking);
        $this->resetErrorBag();

        match ($step) {
            'checkIn' => $fulfilment->checkInByHand($booking, Auth::user()),
            'completed' => $fulfilment->markCompleted($booking),
            'noShow' => $fulfilment->markNoShow($booking),
            default => abort(404),
        };

        unset($this->booking);
        Flux::toast(variant: 'success', text: match ($step) {
            'checkIn' => __(':reference is checked in.', ['reference' => $booking->reference]),
            'completed' => __(':reference is completed. The guest can now review it.', ['reference' => $booking->reference]),
            default => __(':reference is marked a no-show.', ['reference' => $booking->reference]),
        });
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
     * Get the booking with its lines and refunds.
     */
    #[Computed]
    public function booking(): Booking
    {
        return Booking::query()->with(['lines.answers', 'refunds'])->findOrFail($this->booking_id);
    }

    /**
     * Get the booking's payments, oldest first, with who recorded each.
     *
     * @return list<array{payment: Payment, recorded_by: string|null}>
     */
    #[Computed]
    public function payments(): array
    {
        $payments = $this->booking->payments()->oldest('id')->get();
        $names = User::withTrashed()->whereIn('id', $payments->pluck('recorded_by')->filter()->unique())->get()
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->full_name]);

        return $payments->map(fn (Payment $payment): array => ['payment' => $payment, 'recorded_by' => $names[$payment->recorded_by] ?? null])->all();
    }

    /**
     * Determine whether the booking can still take a payment: live, with a
     * balance.
     */
    #[Computed]
    public function takesPayments(): bool
    {
        return $this->booking->approval_status->isActive() && $this->booking->balance()->minor > 0;
    }

    /**
     * Determine whether Stripe holds a receipt for the booking: a card
     * payment was recorded for its Stripe invoice.
     */
    #[Computed]
    public function hasCardReceipt(): bool
    {
        $invoiceId = $this->booking->stripe_invoice_id;

        return $invoiceId !== null && collect($this->payments)
            ->contains(fn (array $row): bool => $row['payment']->idempotency_key === PaymentService::stripeInvoiceKey($invoiceId));
    }
}; ?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:link :href="route('tenant.bookings')" wire:navigate class="text-sm">{{ __('Bookings') }}</flux:link>
            <flux:heading size="xl" level="1" class="mt-1">{{ $this->booking->reference }}</flux:heading>
            <div class="mt-2 flex flex-wrap gap-1">
                <flux:badge :color="$this->booking->approval_status->color()" size="sm">{{ $this->booking->approval_status->label() }}</flux:badge>
                <flux:badge :color="$this->booking->payment_status->color()" size="sm">{{ $this->booking->payment_status->label() }}</flux:badge>
                <flux:badge color="zinc" size="sm">{{ $this->booking->fulfilment_status->label() }}</flux:badge>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($this->takesPayments)
                @can('recordPayment', $this->booking)
                    <flux:button variant="primary" icon="banknotes" wire:click="openPayment">{{ __('Record payment') }}</flux:button>
                @endcan
                @can('sendPaymentLink', $this->booking)
                    <flux:button icon="credit-card" wire:click="makePaymentLink">{{ __('Card payment link') }}</flux:button>
                    <flux:button icon="envelope" wire:click="emailInvoice" wire:confirm="{{ __('Have Stripe email the guest the invoice for what is still owed?') }}">{{ __('Email invoice') }}</flux:button>
                @endcan
            @endif

            @if ($this->hasCardReceipt && ! $this->agency->status->hidesCustomersAndMoney())
                <flux:button icon="document-text" wire:click="openReceipt">{{ __('Card receipt') }}</flux:button>
            @endif

            @if ($this->booking->approval_status === BookingApprovalStatus::Approved)
                @can('markFulfilment', $this->booking)
                    @if ($this->booking->fulfilment_status === FulfilmentStatus::NotStarted)
                        <flux:button wire:click="markFulfilment('checkIn')">{{ __('Check in') }}</flux:button>
                    @endif
                    @if (in_array($this->booking->fulfilment_status, [FulfilmentStatus::NotStarted, FulfilmentStatus::CheckedIn], true))
                        <flux:button wire:click="markFulfilment('completed')" wire:confirm="{{ __('Mark this booking completed? The guest can then review it.') }}">{{ __('Completed') }}</flux:button>
                    @endif
                    @if ($this->booking->fulfilment_status === FulfilmentStatus::NotStarted)
                        <flux:button variant="ghost" wire:click="markFulfilment('noShow')" wire:confirm="{{ __('Mark this guest a no-show?') }}">{{ __('No-show') }}</flux:button>
                    @endif
                @endcan
            @endif
        </div>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Bookings)
            <x-tenant.feature-locked :feature="PlanFeature::Bookings" :heading="__('You can still mark whether the guest came, but not record payments.')" />
        @endfeature
    @endif

    <flux:error name="booking" />

    @if ($this->booking->approval_status === BookingApprovalStatus::Rejected && $this->booking->rejection_reason)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Declined')">
            <flux:callout.text>{{ $this->booking->rejection_reason }}</flux:callout.text>
        </flux:callout>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <flux:card class="flex flex-col gap-3">
            <flux:heading size="lg" level="2">{{ __('Customer') }}</flux:heading>
            <div>
                <span class="font-medium"><x-tenant.masked>{{ $this->booking->customer_name }}</x-tenant.masked></span>
                <flux:text size="sm"><x-tenant.masked>{{ $this->booking->customer_email }}</x-tenant.masked></flux:text>
            </div>
            <flux:text size="sm">{{ __('Booked :when', ['when' => $this->booking->created_at?->toFormattedDateString()]) }}</flux:text>
        </flux:card>

        <flux:card class="flex flex-col gap-3 lg:col-span-2">
            <flux:heading size="lg" level="2">{{ __('Money') }}</flux:heading>
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div>
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Total') }}</dt>
                    <dd class="font-medium tabular-nums"><x-tenant.masked>{{ $this->booking->total->format() }}</x-tenant.masked></dd>
                </div>
                <div>
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Paid') }}</dt>
                    <dd class="font-medium tabular-nums"><x-tenant.masked>{{ $this->booking->amount_paid->format() }}</x-tenant.masked></dd>
                </div>
                <div>
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Refunded') }}</dt>
                    <dd class="font-medium tabular-nums"><x-tenant.masked>{{ $this->booking->amount_refunded->format() }}</x-tenant.masked></dd>
                </div>
                <div>
                    <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Still owed') }}</dt>
                    <dd class="font-semibold tabular-nums" data-test="balance"><x-tenant.masked>{{ $this->booking->balance()->format() }}</x-tenant.masked></dd>
                </div>
            </dl>
        </flux:card>
    </div>

    <section class="flex flex-col gap-4">
        <flux:heading size="lg" level="2">{{ __('What was booked') }}</flux:heading>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Line') }}</flux:table.column>
                <flux:table.column class="max-sm:hidden">{{ __('Dates') }}</flux:table.column>
                <flux:table.column class="max-md:hidden" align="end">{{ __('Quantity') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->booking->lines as $line)
                    <flux:table.row :key="$line->id">
                        <flux:table.cell class="whitespace-normal">
                            <span class="font-medium">{{ $line->item_name }}</span>
                            <flux:text size="sm">{{ $line->option_name }}</flux:text>

                            @if ($line->answers->isNotEmpty())
                                <dl class="mt-2 space-y-1" data-test="answers">
                                    @foreach ($line->answers as $answer)
                                        <div wire:key="answer-{{ $answer->id }}">
                                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ $answer->question_label }}</dt>
                                            <dd class="text-sm whitespace-pre-line"><x-tenant.masked>{{ $answer->display() }}</x-tenant.masked></dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-sm:hidden">
                            @if ($line->starts_on)
                                {{ $line->starts_on->toFormattedDateString() }}@if ($line->ends_on && ! $line->ends_on->equalTo($line->starts_on)) – {{ $line->ends_on->toFormattedDateString() }}@endif
                            @else
                                —
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-md:hidden" align="end">
                            {{ $line->quantity }}@if ($line->nights) × {{ trans_choice(':count night|:count nights', $line->nights) }}@endif
                        </flux:table.cell>
                        <flux:table.cell align="end"><x-tenant.masked>{{ Money::ofMinor($line->line_total_minor, $this->booking->currency)->format() }}</x-tenant.masked></flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </section>

    <section class="flex flex-col gap-4">
        <flux:heading size="lg" level="2">{{ __('Payments') }}</flux:heading>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Payment') }}</flux:table.column>
                <flux:table.column class="max-sm:hidden">{{ __('Paid on') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->payments as $row)
                    <flux:table.row :key="$row['payment']->id">
                        <flux:table.cell>
                            <span class="font-medium">{{ $row['payment']->reference }}</span>
                            <flux:text size="sm">{{ $row['payment']->method->label() }}@if ($row['recorded_by']) · {{ $row['recorded_by'] }}@endif</flux:text>
                        </flux:table.cell>
                        <flux:table.cell class="max-sm:hidden">{{ $row['payment']->paid_at?->toFormattedDateString() }}</flux:table.cell>
                        <flux:table.cell align="end"><x-tenant.masked>{{ $row['payment']->amount->format() }}</x-tenant.masked></flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="3" class="py-8 text-center">{{ __('Nothing paid yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    @if ($this->booking->refunds->isNotEmpty())
        <section class="flex flex-col gap-4">
            <flux:heading size="lg" level="2">{{ __('Refunds') }}</flux:heading>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column class="max-sm:hidden">{{ __('Asked') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->booking->refunds as $refund)
                        <flux:table.row :key="$refund->id">
                            <flux:table.cell><flux:badge :color="$refund->status->color()" size="sm" inset="top bottom">{{ $refund->status->label() }}</flux:badge></flux:table.cell>
                            <flux:table.cell class="max-sm:hidden">{{ $refund->requested_at?->toFormattedDateString() }}</flux:table.cell>
                            <flux:table.cell align="end"><x-tenant.masked>{{ $refund->amount->format() }}</x-tenant.masked></flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </section>
    @endif

    @can('sendPaymentLink', $this->booking)
    <flux:modal name="payment-link" class="md:w-[32rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Card payment link for :reference', ['reference' => $this->booking->reference]) }}</flux:heading>
                <flux:text class="mt-2"><x-tenant.masked>{{ __('Send it to the guest. It asks for :balance, what is still owed, and stays open for :days days; the booking shows the payment once Stripe confirms it.', ['balance' => $this->booking->balance()->format(), 'days' => StripeGateway::DAYS_UNTIL_DUE]) }}</x-tenant.masked></flux:text>
            </div>

            <flux:input :value="$payment_link" :label="__('Link')" readonly copyable />

            <div class="flex justify-end">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Done') }}</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
    @endcan

    @if ($this->hasCardReceipt && ! $this->agency->status->hidesCustomersAndMoney())
    <flux:modal name="card-receipt" class="md:w-[32rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Card receipt for :reference', ['reference' => $this->booking->reference]) }}</flux:heading>
                <flux:text class="mt-2">{{ __('Stripe\'s receipt for the card payment, to print or send to the guest. It opens on Stripe in a new tab.') }}</flux:text>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Done') }}</flux:button>
                </flux:modal.close>

                @if ($receipt_url !== '')
                    <flux:button variant="primary" icon="arrow-top-right-on-square" :href="$receipt_url" target="_blank" rel="noopener noreferrer">{{ __('Open the receipt') }}</flux:button>
                @endif
            </div>
        </div>
    </flux:modal>
    @endif

    @can('recordPayment', $this->booking)
    <flux:modal name="record-payment" class="md:w-[28rem]">
        <form wire:submit="recordPayment" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Record a payment on :reference', ['reference' => $this->booking->reference]) }}</flux:heading>
                <flux:text class="mt-2"><x-tenant.masked>{{ __(':balance is still owed. Never record more.', ['balance' => $this->booking->balance()->format()]) }}</x-tenant.masked></flux:text>
            </div>

            <flux:input wire:model="amount" :label="__('Amount')" inputmode="decimal" required />

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="method" :label="__('Paid by')">
                    <flux:select.option :value="PaymentMethod::Cash->value">{{ PaymentMethod::Cash->label() }}</flux:select.option>
                    <flux:select.option :value="PaymentMethod::BankTransfer->value">{{ PaymentMethod::BankTransfer->label() }}</flux:select.option>
                </flux:select>

                <flux:input wire:model="paid_on" type="date" :label="__('Paid on')" required />
            </div>

            <flux:error name="paid_at" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="primary">{{ __('Record payment') }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endcan
</div>
