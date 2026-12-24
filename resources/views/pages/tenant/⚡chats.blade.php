<?php

use App\Actions\Chat\AcceptChatAction;
use App\Actions\Chat\CloseChatAction;
use App\Enums\ChatRequestStatus;
use App\Enums\PlanFeature;
use App\Models\ChatRequest;
use App\Models\Tenant;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The staff chat inbox (CP-16). Customers ask to chat from the app; any member
| of staff takes a waiting chat, and only the one who took it replies. The
| lists and Accept and Close are Livewire, through the chat actions; the
| messages themselves live in Firestore and are read and sent in the browser
| (chatThread in resources/js/app.js), so they never pass through here. The
| browser also hears there that the open chat ended, and calls chatEnded().
|
| Taking a chat needs the Chat feature; reading and closing do not, so a
| downgraded agency's staff can still end a chat and read old ones. Each
| action authorizes again, because Livewire's update requests do not re-run
| the route's middleware. Customers' names are wrapped in <x-tenant.masked>.
*/
new #[Title('Chats')] class extends Component {
    /**
     * How many ended chats the list shows, newest first.
     */
    private const CLOSED_SHOWN = 20;

    /**
     * The lists the left-hand tabs switch between.
     */
    private const TABS = ['waiting', 'mine', 'closed'];

    /**
     * The public id of the chat open in the right-hand pane.
     */
    #[Url(except: '')]
    public string $chat = '';

    /**
     * The list showing on the left: waiting, mine or closed.
     */
    #[Url(except: 'waiting')]
    public string $tab = 'waiting';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', ChatRequest::class);
        $this->showTab($this->tab);
    }

    /**
     * Keep the tab to one of the lists, whatever the request sent.
     */
    public function updatedTab(string $tab): void
    {
        $this->showTab($tab);
    }

    /**
     * Open a chat in the right-hand pane.
     */
    public function open(string $publicId): void
    {
        $this->resetErrorBag();
        $this->chat = $publicId;
        unset($this->selected);
    }

    /**
     * Take a waiting chat. When someone else took it first, or the customer
     * withdrew it, the error says so and the lists catch up.
     */
    public function accept(string $publicId, AcceptChatAction $acceptChat): void
    {
        $this->resetErrorBag();
        $chat = ChatRequest::query()->where('public_id', $publicId)->firstOrFail();

        $this->authorize('view', $chat);

        if ($chat->status !== ChatRequestStatus::Waiting) {
            $this->forgetLists();
            $this->addError('chat', __('This chat is no longer waiting.'));

            return;
        }

        $acceptChat->handle($this->staff(), $chat);

        $this->chat = $chat->public_id;
        $this->tab = 'mine';
        $this->forgetLists();
        Flux::toast(variant: 'success', text: __('The chat is yours. Say hello.'));
    }

    /**
     * End the chat open in the pane. When it ended before the page caught up,
     * say who ended it instead.
     */
    public function close(CloseChatAction $closeChat): void
    {
        $this->resetErrorBag();
        $chat = ChatRequest::query()->where('public_id', $this->chat)->firstOrFail();

        $this->authorize('view', $chat);

        if (! $chat->status->isOpen()) {
            $this->showEnded($chat);

            return;
        }

        $closeChat->handle($this->staff(), $chat);

        $this->tab = 'closed';
        $this->forgetLists();
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('The chat has ended. It stays here to read.'));
    }

    /**
     * Catch up when Firestore tells the browser the open chat has ended,
     * which is how the page learns the customer ended it.
     */
    public function chatEnded(): void
    {
        $chat = $this->selected();

        if ($chat !== null && ! $chat->status->isOpen()) {
            $this->showEnded($chat);
        }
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
     * Chats no one has taken yet, oldest first, so the longest wait is on top.
     *
     * @return Collection<int, ChatRequest>
     */
    #[Computed]
    public function waiting(): Collection
    {
        return ChatRequest::query()
            ->with('customer')
            ->where('status', ChatRequestStatus::Waiting)
            ->oldest('id')
            ->get();
    }

    /**
     * The chats the signed-in member of staff took and has not ended.
     *
     * @return Collection<int, ChatRequest>
     */
    #[Computed]
    public function mine(): Collection
    {
        return ChatRequest::query()
            ->with('customer')
            ->where('status', ChatRequestStatus::Active)
            ->where('accepted_by', $this->staff()->id)
            ->latest('accepted_at')
            ->get();
    }

    /**
     * The chats that ended after someone took them, newest first.
     *
     * @return Collection<int, ChatRequest>
     */
    #[Computed]
    public function closed(): Collection
    {
        return ChatRequest::query()
            ->with('customer')
            ->where('status', ChatRequestStatus::Closed)
            ->whereNotNull('accepted_by')
            ->latest('closed_at')
            ->limit(self::CLOSED_SHOWN)
            ->get();
    }

    /**
     * The chat open in the pane, if the member of staff may see it.
     */
    #[Computed]
    public function selected(): ?ChatRequest
    {
        if ($this->chat === '') {
            return null;
        }

        $chat = ChatRequest::query()->with(['customer', 'acceptedBy'])->where('public_id', $this->chat)->first();

        return $chat !== null && $this->staff()->can('view', $chat) ? $chat : null;
    }

    /**
     * The public Firebase web config the browser signs in with, or null while
     * the agency's platform has not set it up.
     *
     * @return array<string, string>|null
     */
    #[Computed]
    public function firebaseConfig(): ?array
    {
        $setting = fn (string $key): ?string => is_string($value = config($key)) && $value !== '' ? $value : null;

        $config = [
            'apiKey' => $setting('services.firebase.web.api_key'),
            'authDomain' => $setting('services.firebase.web.auth_domain'),
            'projectId' => $setting('services.firebase.project_id'),
            'appId' => $setting('services.firebase.web.app_id'),
        ];

        return in_array(null, $config, true) ? null : array_filter($config);
    }

    /**
     * Whether the signed-in member of staff is the one who took the chat.
     */
    public function isMine(ChatRequest $chat): bool
    {
        return $chat->accepted_by === $this->staff()->id;
    }

    /**
     * Say who ended a chat: the customer, or the agency's own staff.
     */
    public function endedBy(ChatRequest $chat): string
    {
        return $chat->closed_by === $chat->customer_id
            ? __('The customer ended this chat.')
            : __('This chat has ended.');
    }

    /**
     * Show a chat that ended elsewhere among the closed ones, and say who
     * ended it.
     */
    private function showEnded(ChatRequest $chat): void
    {
        $this->tab = 'closed';
        $this->forgetLists();
        Flux::modals()->close();
        Flux::toast(variant: 'warning', text: $this->endedBy($chat));
    }

    private function staff(): User
    {
        $staff = auth()->user();

        abort_unless($staff instanceof User, 403);

        return $staff;
    }

    private function showTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'waiting';
    }

    private function forgetLists(): void
    {
        unset($this->waiting, $this->mine, $this->closed, $this->selected);
    }
}; ?>

<div class="flex flex-col gap-6 lg:h-full" data-fills-screen>
    <flux:heading size="xl" level="1" class="sr-only">{{ __('Chats') }}</flux:heading>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Chat)
            <x-tenant.feature-locked :feature="PlanFeature::Chat" :heading="__('You can read and end chats, but not take new ones.')" />
        @endfeature
    @endif

    <flux:error name="chat" />

    {{-- One row filling the screen down to the footer on wide screens (see data-fills-screen in app.css), a quarter
         for the lists and the rest for the chat. Both boxes fill it exactly, and anything longer scrolls inside. --}}
    <div class="grid gap-6 lg:min-h-[30rem] lg:flex-1 lg:grid-cols-[minmax(17rem,1fr)_minmax(0,3fr)] lg:grid-rows-[minmax(0,1fr)]">
        <flux:card class="flex max-h-[32rem] min-h-0 flex-col gap-4 lg:max-h-none" data-test="chat-lists">
            <flux:radio.group wire:model.live="tab" variant="segmented" size="sm" class="shrink-0" :aria-label="__('Chats to show')">
                <flux:radio value="waiting" :label="__('Waiting (:count)', ['count' => $this->waiting->count()])" />
                <flux:radio value="mine" :label="__('Mine (:count)', ['count' => $this->mine->count()])" />
                <flux:radio value="closed" :label="__('Closed')" />
            </flux:radio.group>

            <ul class="-mx-2 flex min-h-0 flex-1 flex-col divide-y divide-zinc-200 overflow-y-auto px-2 dark:divide-zinc-700" data-test="{{ $tab }}-chats">
                @if ($tab === 'mine')
                    @forelse ($this->mine as $request)
                        <li wire:key="mine-{{ $request->id }}">
                            <button type="button" class="-mx-2 w-[calc(100%+1rem)] rounded-md px-2 py-3 text-start aria-[current=true]:bg-zinc-800/5 dark:aria-[current=true]:bg-white/10" wire:click="open('{{ $request->public_id }}')" @if ($chat === $request->public_id) aria-current="true" @endif>
                                <span class="font-medium"><x-tenant.masked>{{ $request->customer?->full_name }}</x-tenant.masked></span>
                                <flux:text size="sm">{{ __('Taken :time', ['time' => $request->accepted_at?->diffForHumans()]) }}</flux:text>
                            </button>
                        </li>
                    @empty
                        <li class="py-3"><flux:text>{{ __('You have no chats open.') }}</flux:text></li>
                    @endforelse
                @elseif ($tab === 'closed')
                    @forelse ($this->closed as $request)
                        <li wire:key="closed-{{ $request->id }}">
                            <button type="button" class="-mx-2 w-[calc(100%+1rem)] rounded-md px-2 py-3 text-start aria-[current=true]:bg-zinc-800/5 dark:aria-[current=true]:bg-white/10" wire:click="open('{{ $request->public_id }}')" @if ($chat === $request->public_id) aria-current="true" @endif>
                                <span class="font-medium"><x-tenant.masked>{{ $request->customer?->full_name }}</x-tenant.masked></span>
                                <flux:text size="sm">{{ __('Ended :time', ['time' => $request->closed_at?->diffForHumans()]) }}</flux:text>
                            </button>
                        </li>
                    @empty
                        <li class="py-3"><flux:text>{{ __('No chats have ended yet.') }}</flux:text></li>
                    @endforelse
                @else
                    @forelse ($this->waiting as $request)
                        <li class="flex items-start justify-between gap-3 py-3" wire:key="waiting-{{ $request->id }}">
                            <button type="button" class="min-w-0 text-start" wire:click="open('{{ $request->public_id }}')" @if ($chat === $request->public_id) aria-current="true" @endif>
                                <span class="font-medium"><x-tenant.masked>{{ $request->customer?->full_name }}</x-tenant.masked></span>
                                <flux:text size="sm">{{ $request->created_at?->diffForHumans() }}</flux:text>
                                <flux:text size="sm" class="mt-1 line-clamp-2">{{ $request->opening_message }}</flux:text>
                            </button>

                            @can('accept', $request)
                                <flux:button size="xs" variant="primary" wire:click="accept('{{ $request->public_id }}')">{{ __('Accept') }}</flux:button>
                            @endcan
                        </li>
                    @empty
                        <li class="py-3"><flux:text>{{ __('Nobody is waiting.') }}</flux:text></li>
                    @endforelse
                @endif
            </ul>
        </flux:card>

        {{-- The open chat --}}
        @if ($this->selected === null)
            <flux:card class="flex flex-col items-center justify-center gap-3 py-12 text-center">
                <flux:icon.chat-bubble-left-right class="size-10 text-zinc-400" />
                <flux:heading size="lg">{{ __('Pick a chat') }}</flux:heading>
                <flux:text class="max-w-md">{{ __('Choose a chat on the left to read it. Accept a waiting one to answer the customer.') }}</flux:text>
            </flux:card>
        @else
            @php($selected = $this->selected)

            {{-- Live when the chat has been taken and the browser can reach Firestore. --}}
            @php($live = $selected->status !== ChatRequestStatus::Waiting && $this->firebaseConfig !== null)

            {{-- A fixed height when the columns stack; on wide screens it fills the row. --}}
            <div class="flex h-[32rem] min-h-0 flex-col lg:h-auto" wire:key="pane-{{ $selected->public_id }}">
                <flux:card class="flex min-h-0 flex-1 flex-col gap-4" data-test="chat-pane">
                    <div class="flex shrink-0 flex-wrap items-start justify-between gap-3 border-b border-zinc-200 pb-4 dark:border-zinc-700">
                        <div>
                            <flux:heading size="lg" level="2"><x-tenant.masked>{{ $selected->customer?->full_name }}</x-tenant.masked></flux:heading>
                            <div class="mt-1 flex flex-wrap items-center gap-2">
                                <flux:badge size="sm" :color="$selected->status->color()">{{ $selected->status->label() }}</flux:badge>
                                @if ($selected->acceptedBy !== null)
                                    <flux:text size="sm">
                                        {{ $this->isMine($selected) ? __('accepted by you') : __('accepted by :name', ['name' => $selected->acceptedBy->full_name]) }}
                                    </flux:text>
                                @endif
                            </div>
                        </div>

                        <div class="flex gap-2">
                            @if ($selected->status === ChatRequestStatus::Waiting)
                                @can('accept', $selected)
                                    <flux:button size="sm" variant="primary" wire:click="accept('{{ $selected->public_id }}')">{{ __('Accept') }}</flux:button>
                                @endcan
                            @endif
                            @if ($selected->status->isOpen())
                                @can('close', $selected)
                                    <flux:modal.trigger name="close-chat">
                                        <flux:button size="sm" data-test="close-chat">{{ __('Close chat') }}</flux:button>
                                    </flux:modal.trigger>
                                @endcan
                            @endif
                        </div>
                    </div>

                    {{-- Keyed by status too, so the thread starts afresh when the chat ends. --}}
                    <div
                        class="flex min-h-0 flex-1 flex-col gap-4"
                        wire:key="thread-{{ $selected->public_id }}-{{ $selected->status->value }}"
                        @if ($live) x-data="chatThread(@js(['config' => $this->firebaseConfig, 'tokenUrl' => route('tenant.chat.token'), 'chatPath' => $selected->firestorePath(), 'open' => $selected->status->isOpen()]))" @endif
                    >
                        {{-- The whole history scrolls here, the customer's first message included. --}}
                        <div @if ($live) x-ref="messages" wire:ignore @endif class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto overflow-x-hidden pe-2">
                            <div class="flex">
                                <div class="max-w-[80%] rounded-lg bg-zinc-100 px-3 py-2 dark:bg-zinc-700">
                                    <p class="whitespace-pre-line text-sm wrap-anywhere text-zinc-800 dark:text-white">{{ $selected->opening_message }}</p>
                                    {{-- Shown in the browser's time, like the live messages; UTC until Alpine starts. --}}
                                    <p
                                        class="mt-1 text-xs text-zinc-500 dark:text-zinc-400"
                                        x-data
                                        x-text="new Date('{{ $selected->created_at?->toIso8601String() }}').toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })"
                                    >{{ $selected->created_at?->format('g:i A') }}</p>
                                </div>
                            </div>

                            @if ($live)
                                <template x-for="message in messages" :key="message.id">
                                    <div class="flex" :class="mine(message) ? 'justify-end' : ''">
                                        <div class="max-w-[80%] rounded-lg px-3 py-2" :class="mine(message) ? 'bg-accent text-accent-foreground' : 'bg-zinc-100 text-zinc-800 dark:bg-zinc-700 dark:text-white'">
                                            <p class="whitespace-pre-line text-sm wrap-anywhere" x-text="message.text"></p>
                                            <p class="mt-1 text-xs opacity-70" x-text="time(message)"></p>
                                        </div>
                                    </div>
                                </template>

                                <flux:text x-show="status === 'connecting'">{{ __('Loading the messages…') }}</flux:text>
                                <flux:text x-show="status === 'failed'" x-cloak class="text-red-600 dark:text-red-400">{{ __('The messages could not be loaded. Reload the page to try again.') }}</flux:text>
                            @endif
                        </div>

                        <div class="shrink-0">
                            @if ($selected->status === ChatRequestStatus::Waiting)
                                <flux:text>{{ __('Accept the chat to answer. The customer sees who took it.') }}</flux:text>
                            @elseif (! $live)
                                <flux:callout icon="exclamation-triangle" color="amber" data-test="chat-not-set-up">
                                    <flux:callout.heading>{{ __('Chat is not set up yet') }}</flux:callout.heading>
                                    <flux:callout.text>{{ __('The messages need the Firebase web app settings, which the platform has not added. Taking and ending chats still works.') }}</flux:callout.text>
                                </flux:callout>
                            @elseif ($selected->status === ChatRequestStatus::Active && $this->isMine($selected))
                                <form class="flex items-end gap-2" x-on:submit.prevent="send">
                                    <flux:textarea
                                        x-model="draft"
                                        rows="2"
                                        maxlength="2000"
                                        :placeholder="__('Type a reply…')"
                                        :aria-label="__('Reply')"
                                        x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); send(); }"
                                    />
                                    {{-- No automatic spinner: Flux shows one on any disabled submit button, and this one is disabled while the box is empty. --}}
                                    <flux:button type="submit" variant="primary" :loading="false" x-bind:disabled="sending || draft.trim() === ''">{{ __('Send') }}</flux:button>
                                </form>
                                <flux:text size="sm" x-show="status === 'unsent'" x-cloak class="mt-2 text-red-600 dark:text-red-400">{{ __('The reply was not sent. Try again.') }}</flux:text>
                            @elseif ($selected->status === ChatRequestStatus::Active)
                                <flux:text size="sm">{{ __('Only :name can reply in this chat.', ['name' => $selected->acceptedBy?->full_name]) }}</flux:text>
                            @else
                                <div class="flex flex-wrap items-center gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700" data-test="chat-ended">
                                    <flux:badge size="sm" color="zinc">{{ __('Closed') }}</flux:badge>
                                    <flux:text size="sm">
                                        {{ $this->endedBy($selected) }}
                                        @if ($selected->closed_at !== null)
                                            <span
                                                x-data
                                                x-text="'{{ __('Ended') }} ' + new Date('{{ $selected->closed_at->toIso8601String() }}').toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) + '.'"
                                            >{{ __('Ended :time.', ['time' => $selected->closed_at->format('M j, Y g:i A')]) }}</span>
                                        @endif
                                    </flux:text>
                                </div>
                            @endif
                        </div>
                    </div>
                </flux:card>

                {{-- Inside the pane, so it adds no space below the boxes. --}}
                <flux:modal name="close-chat" class="md:w-[28rem]">
                    <form wire:submit="close" class="space-y-6">
                        <div>
                            <flux:heading size="lg">{{ __('End this chat?') }}</flux:heading>
                            <flux:text class="mt-2">{{ __('Neither of you can send more messages. The chat stays here to read, and the customer can ask for a new one.') }}</flux:text>
                        </div>

                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>

                            <flux:button type="submit" variant="danger">{{ __('Close chat') }}</flux:button>
                        </div>
                    </form>
                </flux:modal>
            </div>
        @endif
    </div>
</div>
