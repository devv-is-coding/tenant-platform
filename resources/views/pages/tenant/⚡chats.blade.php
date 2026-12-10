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
| (chatThread in resources/js/app.js), so they never pass through here.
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
     * The public id of the chat open in the right-hand pane.
     */
    #[Url(except: '')]
    public string $chat = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAny', ChatRequest::class);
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
     * Take a waiting chat. When someone else took it first, the error says so.
     */
    public function accept(string $publicId, AcceptChatAction $acceptChat): void
    {
        $this->resetErrorBag();
        $chat = ChatRequest::query()->where('public_id', $publicId)->firstOrFail();

        $acceptChat->handle($this->staff(), $chat);

        $this->chat = $chat->public_id;
        $this->forgetLists();
        Flux::toast(variant: 'success', text: __('The chat is yours. Say hello.'));
    }

    /**
     * End the chat open in the pane.
     */
    public function close(CloseChatAction $closeChat): void
    {
        $this->resetErrorBag();
        $chat = ChatRequest::query()->where('public_id', $this->chat)->firstOrFail();

        $closeChat->handle($this->staff(), $chat);

        $this->forgetLists();
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('The chat has ended. It stays here to read.'));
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

    private function staff(): User
    {
        $staff = auth()->user();

        abort_unless($staff instanceof User, 403);

        return $staff;
    }

    private function forgetLists(): void
    {
        unset($this->waiting, $this->mine, $this->closed, $this->selected);
    }
}; ?>

<div class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Chats') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Customers asking to talk to someone from the app. Take a waiting chat to answer it; only the one who took it replies. Ended chats stay here to read.') }}</flux:text>
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Chat)
            <x-tenant.feature-locked :feature="PlanFeature::Chat" :heading="__('You can read and end chats, but not take new ones.')" />
        @endfeature
    @endif

    <flux:error name="chat" />

    <div class="grid gap-6 lg:grid-cols-[22rem_minmax(0,1fr)]">
        {{-- The lists --}}
        <div class="flex flex-col gap-6">
            <flux:card class="flex flex-col gap-3" data-test="waiting-chats">
                <flux:heading size="lg" level="2">{{ __('Waiting (:count)', ['count' => $this->waiting->count()]) }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->waiting as $request)
                        <li class="flex items-start justify-between gap-3 py-3" wire:key="waiting-{{ $request->id }}">
                            <button type="button" class="min-w-0 text-start" wire:click="open('{{ $request->public_id }}')">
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
                </ul>
            </flux:card>

            <flux:card class="flex flex-col gap-3" data-test="my-chats">
                <flux:heading size="lg" level="2">{{ __('Mine (:count)', ['count' => $this->mine->count()]) }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->mine as $request)
                        <li wire:key="mine-{{ $request->id }}">
                            <button type="button" class="w-full py-3 text-start" wire:click="open('{{ $request->public_id }}')" @if ($chat === $request->public_id) aria-current="true" @endif>
                                <span class="font-medium"><x-tenant.masked>{{ $request->customer?->full_name }}</x-tenant.masked></span>
                                <flux:text size="sm">{{ __('Taken :time', ['time' => $request->accepted_at?->diffForHumans()]) }}</flux:text>
                            </button>
                        </li>
                    @empty
                        <li class="py-3"><flux:text>{{ __('You have no chats open.') }}</flux:text></li>
                    @endforelse
                </ul>
            </flux:card>

            <flux:card class="flex flex-col gap-3" data-test="closed-chats">
                <flux:heading size="lg" level="2">{{ __('Closed') }}</flux:heading>

                <ul class="flex flex-col divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($this->closed as $request)
                        <li wire:key="closed-{{ $request->id }}">
                            <button type="button" class="w-full py-3 text-start" wire:click="open('{{ $request->public_id }}')" @if ($chat === $request->public_id) aria-current="true" @endif>
                                <span class="font-medium"><x-tenant.masked>{{ $request->customer?->full_name }}</x-tenant.masked></span>
                                <flux:text size="sm">{{ __('Ended :time', ['time' => $request->closed_at?->diffForHumans()]) }}</flux:text>
                            </button>
                        </li>
                    @empty
                        <li class="py-3"><flux:text>{{ __('No chats have ended yet.') }}</flux:text></li>
                    @endforelse
                </ul>
            </flux:card>
        </div>

        {{-- The open chat --}}
        @if ($this->selected === null)
            <flux:card class="flex flex-col items-center gap-3 py-12 text-center">
                <flux:icon.chat-bubble-left-right class="size-10 text-zinc-400" />
                <flux:heading size="lg">{{ __('Pick a chat') }}</flux:heading>
                <flux:text class="max-w-md">{{ __('Choose a chat on the left to read it. Accept a waiting one to answer the customer.') }}</flux:text>
            </flux:card>
        @else
            @php($selected = $this->selected)

            <flux:card class="flex min-h-[32rem] flex-col gap-4" wire:key="pane-{{ $selected->public_id }}" data-test="chat-pane">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-200 pb-4 dark:border-zinc-700">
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

                {{-- The customer's first message, kept here as well as in the thread --}}
                <div class="flex">
                    <div class="max-w-[80%] rounded-lg bg-zinc-100 px-3 py-2 dark:bg-zinc-700">
                        <flux:text class="text-zinc-800 dark:text-white whitespace-pre-line">{{ $selected->opening_message }}</flux:text>
                        {{-- Shown in the browser's time, like the live messages below it; UTC until Alpine starts. --}}
                        <flux:text
                            size="sm"
                            class="mt-1"
                            x-data
                            x-text="new Date('{{ $selected->created_at?->toIso8601String() }}').toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })"
                        >{{ $selected->created_at?->format('g:i A') }}</flux:text>
                    </div>
                </div>

                @if ($selected->status === ChatRequestStatus::Waiting)
                    <flux:text>{{ __('Accept the chat to answer. The customer sees who took it.') }}</flux:text>
                @elseif ($this->firebaseConfig === null)
                    <flux:callout icon="exclamation-triangle" color="amber" data-test="chat-not-set-up">
                        <flux:callout.heading>{{ __('Chat is not set up yet') }}</flux:callout.heading>
                        <flux:callout.text>{{ __('The messages need the Firebase web app settings, which the platform has not added. Taking and ending chats still works.') }}</flux:callout.text>
                    </flux:callout>
                @else
                    {{-- Keyed by status too, so the thread starts afresh when the chat ends. --}}
                    <div
                        class="flex flex-1 flex-col gap-4"
                        wire:key="thread-{{ $selected->public_id }}-{{ $selected->status->value }}"
                        x-data="chatThread(@js(['config' => $this->firebaseConfig, 'tokenUrl' => route('tenant.chat.token'), 'chatPath' => $selected->firestorePath()]))"
                    >
                        <div x-ref="messages" wire:ignore class="flex max-h-[28rem] flex-1 flex-col gap-2 overflow-y-auto">
                            <template x-for="message in messages" :key="message.id">
                                <div class="flex" :class="mine(message) ? 'justify-end' : ''">
                                    <div class="max-w-[80%] rounded-lg px-3 py-2" :class="mine(message) ? 'bg-accent text-accent-foreground' : 'bg-zinc-100 text-zinc-800 dark:bg-zinc-700 dark:text-white'">
                                        <p class="whitespace-pre-line text-sm" x-text="message.text"></p>
                                        <p class="mt-1 text-xs opacity-70" x-text="time(message)"></p>
                                    </div>
                                </div>
                            </template>

                            <flux:text x-show="status === 'connecting'">{{ __('Loading the messages…') }}</flux:text>
                            <flux:text x-show="status === 'failed'" x-cloak class="text-red-600 dark:text-red-400">{{ __('The messages could not be loaded. Reload the page to try again.') }}</flux:text>
                        </div>

                        @if ($selected->status === ChatRequestStatus::Active && $this->isMine($selected))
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
                            <flux:text size="sm" x-show="status === 'unsent'" x-cloak class="text-red-600 dark:text-red-400">{{ __('The reply was not sent. Try again.') }}</flux:text>
                        @elseif ($selected->status === ChatRequestStatus::Active)
                            <flux:text size="sm">{{ __('Only :name can reply in this chat.', ['name' => $selected->acceptedBy?->full_name]) }}</flux:text>
                        @else
                            <flux:text size="sm">{{ __('This chat has ended.') }}</flux:text>
                        @endif
                    </div>
                @endif
            </flux:card>
        @endif
    </div>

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
