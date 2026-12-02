<?php

use App\Enums\PlanFeature;
use App\Models\Notification;
use App\Models\PlatformNotice;
use App\Models\Tenant;
use App\Services\Plans\PlanFeatureMatrix;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
| The staff bell (TS-6): the agency's booking-event feed for the signed-in
| member of staff, and, for its Admin, the platform's notices to the agency
| (central, decided with TA-22), merged newest first.
|
| The feed needs Notifications, and is hidden while the agency is Closed, as
| its messages carry customers' names and amounts. Platform notices always
| show, so an agency with no plan still hears from the platform. Each query
| is scoped to the user's own feed and their own agency's notices, which is
| also what the mark-read writes go through.
*/
new class extends Component {
    /**
     * The number of entries listed, newest first.
     */
    private const LIMIT = 10;

    /**
     * Mark one entry read: `feed` for the user's own notification, `platform`
     * for a notice to the agency.
     */
    public function markRead(string $source, int $id): void
    {
        match ($source) {
            'feed' => $this->ownFeed()?->whereKey($id)->unread()->update(['is_read' => true, 'read_at' => now()]),
            'platform' => $this->agencyNotices()?->whereKey($id)->unread()->update(['read_at' => now(), 'read_by' => Auth::id()]),
            default => abort(404),
        };

        unset($this->entries, $this->unreadCount);
    }

    /**
     * Mark everything the user can see read.
     */
    public function markAllRead(): void
    {
        $this->ownFeed()?->unread()->update(['is_read' => true, 'read_at' => now()]);
        $this->agencyNotices()?->unread()->update(['read_at' => now(), 'read_by' => Auth::id()]);

        unset($this->entries, $this->unreadCount);
    }

    /**
     * Get the newest entries from both feeds, as one list.
     *
     * @return list<array{source: string, id: int, title: string, message: string, read: bool, at: Carbon|null}>
     */
    #[Computed]
    public function entries(): array
    {
        $feed = $this->ownFeed()?->latest('id')->limit(self::LIMIT)->get()
            ->map(fn (Notification $notification): array => [
                'source' => 'feed',
                'id' => $notification->id,
                'title' => $notification->title,
                'message' => $notification->message,
                'read' => $notification->is_read,
                'at' => $notification->created_at,
            ])->all() ?? [];

        $notices = $this->agencyNotices()?->latest('id')->limit(self::LIMIT)->get()
            ->map(fn (PlatformNotice $notice): array => [
                'source' => 'platform',
                'id' => $notice->id,
                'title' => $notice->title,
                'message' => $notice->message,
                'read' => $notice->read_at !== null,
                'at' => $notice->created_at,
            ])->all() ?? [];

        return collect([...$feed, ...$notices])
            ->sortByDesc(fn (array $entry): int => $entry['at']?->getTimestamp() ?? 0)
            ->take(self::LIMIT)
            ->values()
            ->all();
    }

    /**
     * Count the unread entries in both feeds.
     */
    #[Computed]
    public function unreadCount(): int
    {
        return ($this->ownFeed()?->unread()->count() ?? 0) + ($this->agencyNotices()?->unread()->count() ?? 0);
    }

    /**
     * Get why the booking feed is not shown, or null when it is.
     */
    #[Computed]
    public function feedHiddenBecause(): ?string
    {
        $agency = $this->agency();

        if ($agency->status->hidesCustomersAndMoney()) {
            return __('Booking notifications are hidden while the agency is closed.');
        }

        if (! $agency->hasFeature(PlanFeature::Notifications)) {
            return __('Booking notifications are available on :tier.', [
                'tier' => app(PlanFeatureMatrix::class)->minimumTierFor(PlanFeature::Notifications)->label(),
            ]);
        }

        return null;
    }

    /**
     * Start a query on the user's own booking-event feed, or null while the
     * agency may not show it.
     *
     * @return Builder<Notification>|null
     */
    private function ownFeed(): ?Builder
    {
        return $this->feedHiddenBecause === null
            ? Notification::query()->where('user_id', Auth::id())
            : null;
    }

    /**
     * Start a query on the platform's notices to the agency, or null for
     * anyone but its Admin.
     *
     * @return Builder<PlatformNotice>|null
     */
    private function agencyNotices(): ?Builder
    {
        $agency = $this->agency();

        return Auth::user()?->can('viewPlatformNotices', $agency)
            ? PlatformNotice::query()->where('tenant_id', $agency->id)
            : null;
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

<div wire:poll.visible.60s>
    <flux:dropdown position="bottom" align="end">
        <flux:navbar.item icon="bell" :aria-label="__('Notifications')" data-test="notification-bell">
            @if ($this->unreadCount > 0)
                <span data-nav-count class="rounded-full px-1.5 text-xs font-bold tabular-nums">
                    {{ $this->unreadCount }}<span class="sr-only"> {{ __('unread') }}</span>
                </span>
            @endif
        </flux:navbar.item>

        <flux:menu class="w-[22rem] max-w-[calc(100vw-2rem)]">
            <div class="flex items-center justify-between gap-3 px-2 py-1.5">
                <flux:heading>{{ __('Notifications') }}</flux:heading>

                @if ($this->unreadCount > 0)
                    <flux:button size="xs" variant="ghost" wire:click="markAllRead">{{ __('Mark all as read') }}</flux:button>
                @endif
            </div>

            <flux:menu.separator />

            @forelse ($this->entries as $entry)
                <flux:menu.item
                    wire:key="{{ $entry['source'] }}-{{ $entry['id'] }}"
                    wire:click="markRead('{{ $entry['source'] }}', {{ $entry['id'] }})"
                    class="items-start! py-2!"
                >
                    <div class="grid gap-0.5 text-start">
                        <span @class(['font-semibold' => ! $entry['read']])>{{ $entry['title'] }}</span>
                        <flux:text size="sm" class="whitespace-normal">{{ $entry['message'] }}</flux:text>
                        <flux:text size="sm">{{ $entry['at']?->diffForHumans() }}</flux:text>
                    </div>
                </flux:menu.item>
            @empty
                <flux:text class="px-2 py-4 text-center">{{ __('Nothing new.') }}</flux:text>
            @endforelse

            @if ($this->feedHiddenBecause)
                <flux:menu.separator />
                <flux:text size="sm" class="px-2 py-1.5">{{ $this->feedHiddenBecause }}</flux:text>
            @endif
        </flux:menu>
    </flux:dropdown>
</div>
