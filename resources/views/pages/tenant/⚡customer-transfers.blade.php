<?php

use App\Actions\Customers\ReleaseCustomerTransferAction;
use App\Enums\CustomerTransferStatus;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Services\Customer\OpenBusinessCheck;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| Customers asking to leave (TM-5): a customer of this agency asked, in
| another agency's app, to move there. The agency's Managers and its Admin
| release them, which moves their account and signs them out of this app, or
| decline with a reason the customer is emailed. A customer with a booking,
| a balance or a refund still open here cannot be released; the release
| dialog lists what is open, and the action checks again.
|
| Never plan-gated: leaving is a customer's right. Each action authorizes
| again, because Livewire's update requests do not re-run the route's
| middleware. Customers' details are read in the view and wrapped in
| <x-tenant.masked>.
*/
new #[Title('Customers leaving')] class extends Component {
    /**
     * The number of decided requests listed, most recently decided first.
     */
    private const RECENTLY_DECIDED_LIMIT = 10;

    /**
     * The request the release or decline confirmation is open for. Set only
     * by the confirm methods, never by the browser.
     */
    #[Locked]
    public ?int $releasing_id = null;

    #[Locked]
    public ?int $declining_id = null;

    public string $decline_reason = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', CustomerTransfer::class);
    }

    /**
     * Open the release confirmation, which lists what is still open.
     */
    public function confirmRelease(int $id): void
    {
        $transfer = $this->leaving()->findOrFail($id);
        $this->authorize('decide', $transfer);

        $this->resetErrorBag();
        $this->releasing_id = $transfer->id;
        unset($this->releasing, $this->openBusiness);

        Flux::modal('release-customer')->show();
    }

    /**
     * Release the customer the confirmation is open for.
     */
    public function release(ReleaseCustomerTransferAction $transfers): void
    {
        $transfer = $this->leaving()->findOrFail($this->releasing_id);

        $released = $transfers->release(Auth::user(), $transfer);

        $this->closeModals('releasing_id');
        Flux::toast(variant: 'success', text: __(':customer now belongs to :agency. They were signed out of this agency\'s app.', [
            'customer' => $released->customer?->full_name,
            'agency' => $released->toTenant?->name,
        ]));
    }

    /**
     * Open the decline form for a request.
     */
    public function confirmDecline(int $id): void
    {
        $transfer = $this->leaving()->findOrFail($id);
        $this->authorize('decide', $transfer);

        $this->resetErrorBag();
        $this->reset('decline_reason');
        $this->declining_id = $transfer->id;

        Flux::modal('decline-transfer')->show();
    }

    /**
     * Decline the request the form is open for, with a reason.
     */
    public function decline(ReleaseCustomerTransferAction $transfers): void
    {
        $transfer = $this->leaving()->findOrFail($this->declining_id);

        $transfers->decline(Auth::user(), $transfer, $this->only('decline_reason'));

        $this->closeModals('declining_id', 'decline_reason');
        Flux::toast(variant: 'success', text: __('The request was declined. The customer is emailed why.'));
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
     * Get the requests waiting for a decision, oldest first.
     *
     * @return Collection<int, CustomerTransfer>
     */
    #[Computed]
    public function pending(): Collection
    {
        $this->authorize('viewAny', CustomerTransfer::class);

        return $this->leaving()->with(['customer', 'toTenant'])
            ->where('status', CustomerTransferStatus::Pending)
            ->oldest('requested_at')
            ->oldest('id')
            ->get();
    }

    /**
     * Get the requests most recently released or declined.
     *
     * @return Collection<int, CustomerTransfer>
     */
    #[Computed]
    public function recentlyDecided(): Collection
    {
        $this->authorize('viewAny', CustomerTransfer::class);

        return $this->leaving()->with(['customer', 'toTenant'])
            ->whereIn('status', [CustomerTransferStatus::Released, CustomerTransferStatus::Declined])
            ->latest('decided_at')
            ->latest('id')
            ->limit(self::RECENTLY_DECIDED_LIMIT)
            ->get();
    }

    /**
     * Get the request the release confirmation is open for.
     */
    #[Computed]
    public function releasing(): ?CustomerTransfer
    {
        return $this->releasing_id === null ? null : $this->leaving()->with(['customer', 'toTenant'])->find($this->releasing_id);
    }

    /**
     * Get what the customer the release confirmation is open for still has
     * open with the agency.
     *
     * @return list<string>
     */
    #[Computed]
    public function openBusiness(): array
    {
        $transfer = $this->releasing;

        return $transfer === null ? [] : app(OpenBusinessCheck::class)->for($transfer->user_id);
    }

    /**
     * Start a query on the requests to leave this agency: only these can be
     * opened here.
     *
     * @return Builder<CustomerTransfer>
     */
    private function leaving(): Builder
    {
        return CustomerTransfer::query()->where('from_tenant_id', $this->agency->id);
    }

    /**
     * Close the open form, forget what it was for, and reload the lists.
     */
    private function closeModals(string ...$properties): void
    {
        $this->reset(...$properties);
        $this->resetErrorBag();
        unset($this->pending, $this->recentlyDecided, $this->releasing, $this->openBusiness);
        Flux::modals()->close();
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Customers leaving') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Customers who asked, in another agency\'s app, to move their account there. Release them once nothing is open here, or decline with a reason. Their bookings and payments stay with this agency.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    <section class="flex flex-col gap-4">
        <flux:heading size="lg" level="2">{{ __('Waiting for a decision') }}</flux:heading>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Customer') }}</flux:table.column>
                <flux:table.column class="max-md:hidden">{{ __('Moving to') }}</flux:table.column>
                <flux:table.column class="max-lg:hidden">{{ __('Asked') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->pending as $transfer)
                    <flux:table.row :key="$transfer->id">
                        <flux:table.cell>
                            <span class="font-medium"><x-tenant.masked>{{ $transfer->customer?->full_name }}</x-tenant.masked></span>
                            <flux:text size="sm"><x-tenant.masked>{{ $transfer->customer?->email }}</x-tenant.masked></flux:text>
                        </flux:table.cell>

                        <flux:table.cell class="max-md:hidden">{{ $transfer->toTenant?->name }}</flux:table.cell>

                        <flux:table.cell class="max-lg:hidden">{{ $transfer->requested_at->diffForHumans() }}</flux:table.cell>

                        <flux:table.cell align="end">
                            <div class="flex justify-end gap-1">
                                @can('decide', $transfer)
                                    <flux:button size="xs" variant="primary" inset="top bottom" wire:click="confirmRelease({{ $transfer->id }})">{{ __('Release') }}</flux:button>
                                    <flux:button size="xs" variant="ghost" inset="top bottom" wire:click="confirmDecline({{ $transfer->id }})">{{ __('Decline') }}</flux:button>
                                @endcan
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="py-12 text-center">{{ __('No customers are asking to leave.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    @if ($this->recentlyDecided->isNotEmpty())
        <section class="flex flex-col gap-4">
            <flux:heading size="lg" level="2">{{ __('Recently decided') }}</flux:heading>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Customer') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('Moving to') }}</flux:table.column>
                    <flux:table.column>{{ __('Outcome') }}</flux:table.column>
                    <flux:table.column class="max-md:hidden">{{ __('On') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->recentlyDecided as $transfer)
                        <flux:table.row :key="$transfer->id">
                            <flux:table.cell><x-tenant.masked>{{ $transfer->customer?->full_name }}</x-tenant.masked></flux:table.cell>
                            <flux:table.cell class="max-md:hidden">{{ $transfer->toTenant?->name }}</flux:table.cell>
                            <flux:table.cell class="whitespace-normal">
                                <flux:badge :color="$transfer->status->color()" size="sm" inset="top bottom">{{ $transfer->status->label() }}</flux:badge>
                                @if ($transfer->status === CustomerTransferStatus::Declined && $transfer->decline_reason)
                                    <flux:text size="sm">{{ $transfer->decline_reason }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="max-md:hidden">{{ $transfer->decided_at?->toFormattedDateString() }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </section>
    @endif

    <flux:modal name="release-customer" class="md:w-[28rem]">
        @if ($this->releasing)
            <form wire:submit="release" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Release this customer?') }}</flux:heading>
                    <flux:text class="mt-2">
                        <x-tenant.masked>{{ __(':customer\'s account moves to :agency, and they are signed out of this agency\'s app. Their bookings and payments stay here.', ['customer' => $this->releasing->customer?->full_name, 'agency' => $this->releasing->toTenant?->name]) }}</x-tenant.masked>
                    </flux:text>
                </div>

                @if ($this->openBusiness !== [])
                    <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('They cannot leave yet')">
                        @foreach ($this->openBusiness as $open)
                            <flux:callout.text>{{ $open }}</flux:callout.text>
                        @endforeach
                    </flux:callout>
                @endif

                <flux:error name="transfer" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if ($this->openBusiness === [])
                        <flux:button type="submit" variant="primary">{{ __('Release') }}</flux:button>
                    @endif
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="decline-transfer" class="md:w-[28rem]">
        <form wire:submit="decline" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Decline this request?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('The customer stays with this agency. They are emailed your reason, and it is kept in the audit log.') }}</flux:text>
            </div>

            <flux:textarea wire:model="decline_reason" :label="__('Reason')" rows="3" required />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button type="submit" variant="danger">{{ __('Decline') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
