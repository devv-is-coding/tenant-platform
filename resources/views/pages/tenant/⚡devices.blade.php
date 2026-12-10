<?php

use App\Actions\Auth\SignOutEverywhereAction;
use App\Enums\AuditAction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\ValueObjects\DeviceLabel;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| The browsers the signed-in user is signed in to the agency's site on, and
| signing out of all of them but this one (CU-1, was CP-14). Any of the
| agency's staff, for themselves. Its Admin can also sign everyone at the
| agency out of every device, staff and customers alike, with a reason kept
| in the audit log.
*/
new #[Title('Signed-in devices')] class extends Component {
    public string $reason = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAgencyDashboard', $this->agency());
    }

    /**
     * The user's own browser sessions at this agency, most recently active first.
     *
     * @return Collection<int, array{id: string, device: string, ip_address: string|null, last_active: CarbonImmutable, current: bool}>
     */
    #[Computed]
    public function sessions(): Collection
    {
        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $this->user()->id)
            ->orderByDesc('last_activity')
            ->get()
            ->map(fn (object $session): array => [
                'id' => $session->id,
                'device' => DeviceLabel::fromUserAgent($session->user_agent),
                'ip_address' => $session->ip_address,
                'last_active' => CarbonImmutable::createFromTimestamp($session->last_activity),
                'current' => $session->id === session()->getId(),
            ]);
    }

    /**
     * Sign out of every other browser, keeping this one.
     */
    public function signOutOtherDevices(SignOutEverywhereAction $signOut, AuditRecorder $auditRecorder): void
    {
        $user = $this->user();
        $this->authorize('viewAgencyDashboard', $this->agency());

        $signedOut = $signOut->forUser($user, session()->getId());

        $auditRecorder->recordTenantEvent(
            AuditAction::AuthLogout,
            $user,
            __(':name signed out of every other device.', ['name' => $user->full_name]),
            subject: $user,
            context: ['scope' => 'other_devices', 'signed_out' => $signedOut],
        );

        unset($this->sessions);
        Flux::toast(variant: 'success', text: __('You are signed out everywhere else.'));
    }

    /**
     * Open the confirmation for signing everyone at the agency out.
     */
    public function confirmSignEveryoneOut(): void
    {
        $this->authorize('signEveryoneOut', $this->agency());

        $this->resetErrorBag();
        $this->reset('reason');
        Flux::modal('sign-everyone-out')->show();
    }

    /**
     * Sign every member of staff and every customer out of every device, but
     * this browser.
     */
    public function signEveryoneOut(SignOutEverywhereAction $signOut, AuditRecorder $auditRecorder): void
    {
        $agency = $this->agency();
        $this->authorize('signEveryoneOut', $agency);

        $validated = $this->validate(['reason' => ['required', 'string', 'max:1000']], [
            'reason.required' => __('Say why everyone is being signed out. The reason is kept in the audit log.'),
        ]);

        $signedOut = $signOut->forAgency($this->user(), $agency, session()->getId());

        $auditRecorder->recordTenantEvent(
            AuditAction::AuthLogout,
            $this->user(),
            trim($validated['reason']),
            context: ['scope' => 'agency', 'signed_out' => $signedOut],
        );

        $this->reset('reason');
        unset($this->sessions);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Everyone at :agency has been signed out.', ['agency' => $agency->name ?? $agency->id]));
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Get the agency of the current request.
     */
    private function agency(): Tenant
    {
        $agency = tenant();
        abort_unless($agency instanceof Tenant, 404);

        return $agency;
    }
}; ?>

<div class="flex flex-col gap-8">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Signed-in devices') }}</flux:heading>
            <flux:text class="mt-1">{{ __('The browsers you are signed in on. Sign out of any you do not recognise.') }}</flux:text>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button icon="arrow-right-start-on-rectangle" wire:click="signOutOtherDevices" data-test="sign-out-others-button">{{ __('Sign out other devices') }}</flux:button>
            @can('signEveryoneOut', tenant())
                <flux:button icon="users" variant="danger" wire:click="confirmSignEveryoneOut" data-test="sign-everyone-out-button">{{ __('Sign everyone out') }}</flux:button>
            @endcan
        </div>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Device') }}</flux:table.column>
            <flux:table.column class="max-sm:hidden">{{ __('IP address') }}</flux:table.column>
            <flux:table.column>{{ __('Last active') }}</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->sessions as $session)
                <flux:table.row :key="$session['id']">
                    <flux:table.cell>
                        <span class="font-medium text-zinc-800 dark:text-white">{{ $session['device'] }}</span>
                        @if ($session['current'])
                            <flux:badge color="green" size="sm" inset="top bottom" class="ms-2">{{ __('This device') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="max-sm:hidden">{{ $session['ip_address'] ?? __('Unknown') }}</flux:table.cell>
                    <flux:table.cell>
                        <time datetime="{{ $session['last_active']->toIso8601String() }}">{{ $session['last_active']->diffForHumans() }}</time>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="3" class="py-8 text-center">{{ __('No other browser is signed in.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @can('signEveryoneOut', tenant())
        <flux:modal name="sign-everyone-out" class="md:w-[28rem]">
            <form wire:submit="signEveryoneOut" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Sign everyone out?') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Every member of staff and every customer is signed out of every device, on the site and in the app. You stay signed in here.') }}</flux:text>
                </div>

                <flux:textarea wire:model="reason" :label="__('Reason')" :description="__('Kept in the audit log.')" rows="3" required />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">{{ __('Sign everyone out') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan
</div>
