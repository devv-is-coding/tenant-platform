<?php

use App\Actions\Customers\RegisterWalkInGuestAction;
use App\Enums\AvailabilityMode;
use App\Enums\BookingQuestionType;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\Role;
use App\Exceptions\OptionUnavailableException;
use App\Models\Booking;
use App\Models\BookingQuestion;
use App\Models\Option;
use App\Models\Settings;
use App\Models\User;
use App\Services\Booking\BookingAnswers;
use App\Services\Booking\BookingDraft;
use App\Services\Booking\BookingDraftLine;
use App\Services\Booking\BookingService;
use App\Services\Booking\GuestLimits;
use App\Services\Inventory\AvailabilityService;
use App\ValueObjects\DateRange;
use App\ValueObjects\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
| A booking made at the desk for a guest who walked in (CP-2, the capstone's
| walk-in flow): pick one of the agency's customers or register the guest,
| choose what they book, its dates and party, answer the listing's booking
| questions (CP-10, on the dates step, under the party), then book it. Staff vouch for
| the guest, so the booking is approved at once (BookingService::createAtDesk)
| and the desk opens it to take cash or make a card link.
|
| A wizard like the console's onboarding (the views rule): each Continue
| checks its own step; booking checks every step again and returns to the
| first with an error. A guest registered before the booking failed stays
| picked, so trying again never registers them twice.
*/
new #[Title('Book for a walk-in guest')] class extends Component {
    public int $step = 1;

    /**
     * Whether the guest is one of the agency's customers ('existing') or is
     * registered here ('new').
     */
    public string $guest_mode = 'existing';

    public string $customer_search = '';

    /**
     * The guest, as the select's text: '' until one is chosen. A null would
     * leave the browser showing the first customer as picked while nothing
     * is (Livewire writes it as "null", which no option matches).
     */
    public string $customer_id = '';

    public string $first_name = '';
    public string $middle_name = '';
    public string $last_name = '';
    public string $email = '';
    public string $contact_number = '';

    /**
     * What the guest books, as the select's text: '' until one is chosen
     * (see $customer_id).
     */
    public string $option_id = '';

    public string $quantity = '1';

    public string $starts_on = '';
    public string $ends_on = '';

    public string $adults = '1';
    public string $kids = '0';

    /**
     * The guest's answers to the chosen listing's booking questions, keyed by
     * question id.
     *
     * @var array<int|string, mixed>
     */
    public array $answers = [];

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('createAtDesk', Booking::class);
    }

    /**
     * Start the answers afresh when the guest books something else: another
     * listing asks other questions. Each starts as '', so a choice question's
     * select shows its placeholder rather than its first choice as picked.
     */
    public function updatedOptionId(): void
    {
        unset($this->questions);

        $this->answers = $this->questions->mapWithKeys(fn (BookingQuestion $question): array => [$question->id => ''])->all();
    }

    /**
     * Check the current step and move to the next, booking once the last is
     * done.
     */
    public function nextStep(RegisterWalkInGuestAction $registerGuest, BookingService $bookings, AvailabilityService $availability): void
    {
        $this->checkStep($this->step, $registerGuest, $availability);

        if ($this->step < count($this->stepLabels)) {
            $this->step++;

            return;
        }

        $this->book($registerGuest, $bookings, $availability);
    }

    /**
     * Return to the previous step.
     */
    public function previousStep(): void
    {
        $this->resetErrorBag();

        $this->step = max(1, $this->step - 1);
    }

    /**
     * Register the guest if they are new, then book for them, approved.
     *
     * Authorized again, as Livewire's update requests skip the route's
     * middleware; every step is checked again, and the wizard returns to the
     * first one with an error.
     */
    public function book(RegisterWalkInGuestAction $registerGuest, BookingService $bookings, AvailabilityService $availability): void
    {
        $this->authorize('createAtDesk', Booking::class);

        foreach (array_keys($this->stepLabels) as $step) {
            try {
                $this->checkStep($step, $registerGuest, $availability);
            } catch (ValidationException $exception) {
                $this->step = $step;

                throw $exception;
            }
        }

        if ($this->guest_mode === 'new') {
            $guest = $registerGuest->handle(Auth::user(), $this->only(array_keys($registerGuest->rules())));

            $this->guest_mode = 'existing';
            $this->customer_id = (string) $guest->id;
            $this->customer_search = $guest->email;
        }

        try {
            $booking = $bookings->createAtDesk(new BookingDraft(
                $this->customer(),
                [new BookingDraftLine($this->option()->id, (int) $this->quantity, $this->stay(), (int) $this->adults, (int) $this->kids, $this->answers)],
                Auth::user(),
            ));
        } catch (OptionUnavailableException $exception) {
            $this->step = 3;

            throw ValidationException::withMessages(['availability' => $this->unavailableMessage($exception)]);
        } catch (ValidationException $exception) {
            // A question changed since the step was checked: show its error under it.
            $this->step = 3;

            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $key): array => [preg_replace('/^lines\.0\./', '', $key) => $messages])
                ->all());
        }

        Flux::toast(variant: 'success', text: __(':reference is booked and approved. Take a payment, or make a card link.', ['reference' => $booking->reference]));
        $this->redirectRoute('tenant.bookings.show', $booking->id, navigate: true);
    }

    /**
     * Check one step's fields, and on the dates step that the stock covers
     * the booking.
     *
     * @throws ValidationException
     */
    private function checkStep(int $step, RegisterWalkInGuestAction $registerGuest, AvailabilityService $availability): void
    {
        match ($step) {
            1 => $this->guest_mode === 'new'
                ? $this->validate($registerGuest->rules(), $registerGuest->messages())
                : $this->validate(['customer_id' => ['required', Rule::in($this->customerQuery()->pluck('id'))]], ['customer_id.required' => __('Choose the guest, or register them.'), 'customer_id.in' => __('Choose one of the agency\'s customers.')]),
            2 => $this->validate([
                'option_id' => ['required', Rule::in($this->bookableOptions->pluck('id'))],
                'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            ], ['option_id.required' => __('Choose what the guest books.'), 'option_id.in' => __('That is no longer open for booking.')]),
            3 => $this->checkDates($availability),
            default => null,
        };
    }

    /**
     * @throws ValidationException
     */
    private function checkDates(AvailabilityService $availability): void
    {
        $mode = $this->option()->availability_mode;
        $needsDate = $mode === AvailabilityMode::Capacity && ! $this->isTour();

        $this->validate([
            'starts_on' => $mode === AvailabilityMode::Nightly || $needsDate ? ['required', 'date_format:Y-m-d', 'after_or_equal:'.Settings::current()->today()] : ['nullable'],
            'ends_on' => $mode === AvailabilityMode::Nightly ? ['required', 'date_format:Y-m-d', 'after:starts_on'] : ['nullable'],
            'adults' => ['required', 'integer', 'min:1', 'max:100'],
            'kids' => ['required', 'integer', 'min:0', 'max:100'],
            ...$this->bookingAnswers()->rules($this->questions),
        ], [
            'starts_on.after_or_equal' => __('The booking cannot start in the past.'),
            'ends_on.after' => __('Check-out is at least one night after check-in.'),
            ...$this->bookingAnswers()->messages($this->questions),
        ]);

        $tooMany = GuestLimits::of($this->option(), (int) $this->quantity)->problems((int) $this->adults, (int) $this->kids);

        if ($tooMany !== []) {
            throw ValidationException::withMessages($tooMany);
        }

        try {
            $availability->assertCanAllocate($this->option(), (int) $this->quantity, $this->stay() ?? $this->tourDay());
        } catch (OptionUnavailableException $exception) {
            throw ValidationException::withMessages(['availability' => $this->unavailableMessage($exception)]);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['ends_on' => __(':option is booked for :min to :max nights.', [
                'option' => $this->option()->name,
                'min' => $this->option()->min_nights ?? 1,
                'max' => $this->option()->max_nights ?? '∞',
            ])]);
        }
    }

    private function bookingAnswers(): BookingAnswers
    {
        return app(BookingAnswers::class);
    }

    private function unavailableMessage(OptionUnavailableException $exception): string
    {
        return trans_choice('{0} :option has nothing left for these dates.|[1,*] Only :count of :option left for these dates.', $exception->available, [
            'option' => $exception->option->name,
        ]);
    }

    /**
     * The stay the guest asks for: the nights of a room, the date of a
     * package; none for a tour (it departs on its own dates) or a visa.
     */
    private function stay(): ?DateRange
    {
        return match (true) {
            $this->option()->availability_mode === AvailabilityMode::Nightly => DateRange::of($this->starts_on, $this->ends_on),
            $this->option()->availability_mode === AvailabilityMode::Capacity && ! $this->isTour() => DateRange::of($this->starts_on, $this->starts_on),
            default => null,
        };
    }

    /**
     * A tour's departure day, which is what its availability is counted on.
     */
    private function tourDay(): ?DateRange
    {
        $departsOn = $this->option()->item?->tourProfile?->departs_on;

        return $this->isTour() && $departsOn !== null ? DateRange::of($departsOn, $departsOn) : null;
    }

    private function isTour(): bool
    {
        return $this->option()->item?->item_type === ItemType::Tour;
    }

    private function customer(): User
    {
        return $this->customerQuery()->findOrFail($this->customer_id);
    }

    private function option(): Option
    {
        return $this->bookableOptions->firstOrFail('id', $this->option_id);
    }

    /**
     * The agency's active customers.
     *
     * @return Builder<User>
     */
    private function customerQuery(): Builder
    {
        return User::query()
            ->where('tenant_id', tenant()?->getTenantKey())
            ->where('role', Role::Customer)
            ->where('is_active', true);
    }

    /**
     * The agency's customers matching the search, by name, for the picker.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function customers(): Collection
    {
        $search = trim($this->customer_search);

        return $this->customerQuery()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('email', 'like', "%{$search}%")
                ->orWhere('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(50)
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'email']);
    }

    /**
     * Every option open for booking: active, on an active published listing.
     *
     * @return Collection<int, Option>
     */
    #[Computed]
    public function bookableOptions(): Collection
    {
        return Option::query()
            ->where('is_active', true)
            ->whereHas('item', fn (Builder $item) => $item->where('is_active', true)->where('item_status', ItemStatus::Published))
            ->with(['item.tourProfile', 'item.hotelProfile'])
            ->get()
            ->sortBy(fn (Option $option): string => "{$option->item?->name} {$option->name}")
            ->values();
    }

    /**
     * What the chosen listing asks the guest when they book, in order.
     *
     * @return Collection<int, BookingQuestion>
     */
    #[Computed]
    public function questions(): Collection
    {
        return $this->bookableOptions->firstWhere('id', $this->option_id)?->item?->bookingQuestions()->get() ?? new Collection;
    }

    /**
     * The guest's answers as the review step shows them: each answered
     * question and its answer.
     *
     * @return list<array{question: string, answer: string}>
     */
    #[Computed]
    public function answered(): array
    {
        return $this->questions
            ->filter(fn (BookingQuestion $question): bool => ! in_array($this->answers[$question->id] ?? null, [null, ''], true))
            ->map(fn (BookingQuestion $question): array => [
                'question' => $question->label,
                'answer' => $question->question_type->display($question->question_type->normalize($this->answers[$question->id])),
            ])
            ->values()
            ->all();
    }

    /**
     * What the review step shows: the guest, the line and its price.
     *
     * @return array{guest: string, email: string, listing: string, option: string, dates: string|null, units: string, total: Money}|null
     */
    #[Computed]
    public function summary(): ?array
    {
        if ($this->option_id === '' || $this->step < 4) {
            return null;
        }

        $option = $this->option();
        $stay = $this->stay();
        $nights = $option->availability_mode === AvailabilityMode::Nightly ? $stay?->nights() : null;
        $departure = $this->isTour() ? $option->item?->tourProfile : null;
        $guest = $this->guest_mode === 'new' ? null : $this->customer();

        return [
            'guest' => $guest?->full_name ?? collect([$this->first_name, $this->middle_name, $this->last_name])->filter()->implode(' '),
            'email' => $guest->email ?? $this->email,
            'listing' => $option->item->name ?? '',
            'option' => $option->name,
            'dates' => match (true) {
                $departure !== null => __(':from to :to', ['from' => $departure->departs_on->toFormattedDateString(), 'to' => $departure->returns_on->toFormattedDateString()]),
                $nights !== null => __(':from to :to', ['from' => $stay->startsOn->toFormattedDateString(), 'to' => $stay->endsOn->toFormattedDateString()]),
                $stay !== null => $stay->startsOn->toFormattedDateString(),
                default => null,
            },
            'units' => $nights === null ? (string) (int) $this->quantity : __(':quantity × :nights', ['quantity' => (int) $this->quantity, 'nights' => trans_choice(':count night|:count nights', $nights)]),
            'total' => $option->price->times((int) $this->quantity * ($nights ?? 1)),
        ];
    }

    /**
     * The chosen option's availability mode and whether it is a tour, which
     * decide the dates step's fields.
     *
     * @return array{mode: AvailabilityMode, departure: string|null}|null
     */
    #[Computed]
    public function chosen(): ?array
    {
        $option = $this->bookableOptions->firstWhere('id', $this->option_id);

        if ($option === null) {
            return null;
        }

        $departure = $option->item?->item_type === ItemType::Tour ? $option->item->tourProfile : null;

        return [
            'mode' => $option->availability_mode,
            'departure' => $departure === null ? null : __(':from to :to', ['from' => $departure->departs_on->toFormattedDateString(), 'to' => $departure->returns_on->toFormattedDateString()]),
        ];
    }

    /**
     * @return array{icon: string, heading: string, subheading: string}
     */
    #[Computed]
    public function stepIntro(): array
    {
        return match ($this->step) {
            1 => ['icon' => 'user-circle', 'heading' => __('Who is the guest?'), 'subheading' => __('One of the agency\'s customers, or someone new you register now.')],
            2 => ['icon' => 'squares-2x2', 'heading' => __('What are they booking?'), 'subheading' => __('A listing on sale, and how many.')],
            3 => ['icon' => 'calendar-days', 'heading' => __('When, and for whom?'), 'subheading' => $this->questions->isEmpty() ? __('The dates it is for, and who is travelling.') : __('The dates it is for, who is travelling, and what the listing asks.')],
            default => ['icon' => 'check-badge', 'heading' => __('Book it?'), 'subheading' => __('You vouch for the guest, so the booking is approved at once.')],
        };
    }

    /**
     * Short names for the steps, listed beside the form on wide screens.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function stepLabels(): array
    {
        return [
            1 => __('Guest'),
            2 => __('Listing'),
            3 => __('Dates & party'),
            4 => __('Review'),
        ];
    }
}; ?>

{{-- The console's onboarding wizard (pages/admin/tenants/⚡create): a tall single-column card on
     phones; on wide screens a landscape card, centred, with the question on the left. --}}
<div class="flex w-full justify-center lg:min-h-[calc(100dvh-4rem)] lg:items-center">
    <form
        wire:submit="nextStep"
        class="flex min-h-[36rem] w-full max-w-lg flex-col overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-xs lg:min-h-[38rem] lg:max-w-6xl dark:border-zinc-700 dark:bg-zinc-900"
    >
        <div class="flex flex-1 flex-col lg:flex-row">
            <div class="flex flex-col px-6 pt-8 sm:px-8 lg:w-2/5 lg:border-e lg:border-zinc-200 lg:bg-zinc-50 lg:px-12 lg:py-12 lg:dark:border-zinc-700 lg:dark:bg-zinc-800/40">
                <div class="flex items-center justify-between">
                    <div class="flex size-12 items-center justify-center rounded-full lg:size-16 bg-zinc-100 ring-1 ring-zinc-200 dark:bg-zinc-800 dark:ring-zinc-700">
                        <flux:icon :name="$this->stepIntro['icon']" class="size-6 text-zinc-700 lg:size-8 dark:text-zinc-200" />
                    </div>

                    <div class="flex items-center gap-3 lg:hidden">
                        <flux:text size="sm">{{ __('Step :step of :total', ['step' => $step, 'total' => count($this->stepLabels)]) }}</flux:text>

                        <div class="flex gap-1">
                            @foreach ($this->stepLabels as $position => $label)
                                <div @class([
                                    'h-1.5 w-6 rounded-full',
                                    'bg-zinc-800 dark:bg-white' => $position <= $step,
                                    'bg-zinc-200 dark:bg-zinc-700' => $position > $step,
                                ])></div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <flux:heading size="xl" class="mt-6 lg:mt-8 lg:text-3xl!">{{ $this->stepIntro['heading'] }}</flux:heading>
                <flux:text class="mt-1 lg:mt-3 lg:text-base!">{{ $this->stepIntro['subheading'] }}</flux:text>

                <ol class="mt-auto hidden space-y-4 pt-12 lg:block">
                    @foreach ($this->stepLabels as $position => $label)
                        <li class="flex items-center gap-3">
                            <span @class([
                                'flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-medium',
                                'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' => $position <= $step,
                                'bg-zinc-200 text-zinc-500 dark:bg-zinc-700 dark:text-zinc-400' => $position > $step,
                            ])>
                                @if ($position < $step)
                                    <flux:icon.check variant="micro" />
                                @else
                                    {{ $position }}
                                @endif
                            </span>

                            <flux:text @class(['text-base!', 'font-medium text-zinc-800 dark:text-white' => $position === $step])>{{ $label }}</flux:text>
                        </li>
                    @endforeach
                </ol>
            </div>

            <div class="flex-1 space-y-6 px-6 py-8 sm:px-8 lg:space-y-8 lg:px-12 lg:py-12" wire:key="step-{{ $step }}">
                @if ($step === 1)
                    <flux:radio.group wire:model.live="guest_mode" :label="__('The guest is')" variant="segmented">
                        <flux:radio value="existing" :label="__('A customer already')" />
                        <flux:radio value="new" :label="__('Someone new')" />
                    </flux:radio.group>

                    @if ($guest_mode === 'existing')
                        <flux:input wire:model.live.debounce.300ms="customer_search" icon="magnifying-glass" :label="__('Find the guest')" :placeholder="__('Name or email')" autofocus autocomplete="off" />

                        @if ($this->customers->isEmpty())
                            <flux:text>{{ __('No customer matches. Register them as someone new instead.') }}</flux:text>
                        @else
                            <flux:select wire:model="customer_id" :label="__('Guest')" :placeholder="__('Choose the guest…')" required>
                                @foreach ($this->customers as $customer)
                                    <flux:select.option :value="$customer->id" wire:key="customer-{{ $customer->id }}">{{ $customer->full_name }} · {{ $customer->email }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                    @else
                        <div class="grid gap-6 sm:grid-cols-2">
                            <flux:input wire:model="first_name" :label="__('First name')" type="text" required autofocus autocomplete="off" />
                            <flux:input wire:model="last_name" :label="__('Last name')" type="text" required autocomplete="off" />
                        </div>

                        <flux:input wire:model="middle_name" :label="__('Middle name')" :badge="__('Optional')" type="text" autocomplete="off" />

                        <flux:field>
                            <flux:label>{{ __('Email') }}</flux:label>
                            <flux:description>{{ __('Taken as verified. They set their own password through "forgot password" in the agency\'s app.') }}</flux:description>
                            <flux:input wire:model="email" type="email" required autocomplete="off" />
                            <flux:error name="email" />
                        </flux:field>

                        <flux:input wire:model="contact_number" :label="__('Contact number')" :badge="__('Optional')" type="tel" autocomplete="off" />
                    @endif
                @elseif ($step === 2)
                    @if ($this->bookableOptions->isEmpty())
                        <flux:text>{{ __('Nothing is on sale yet. Publish a listing first.') }}</flux:text>
                    @else
                        <flux:select wire:model.live="option_id" :label="__('Listing and option')" :placeholder="__('Choose what they book…')" required>
                            @foreach ($this->bookableOptions as $option)
                                <flux:select.option :value="$option->id" wire:key="option-{{ $option->id }}">{{ $option->item?->name }} · {{ $option->name }} · {{ $option->price->format() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif

                    <flux:input wire:model="quantity" :label="$this->chosen && $this->chosen['mode'] === AvailabilityMode::Nightly ? __('Rooms') : __('How many')" type="number" min="1" max="100" required class="max-w-40" />
                @elseif ($step === 3)
                    @if ($this->chosen['mode'] === AvailabilityMode::Nightly)
                        <div class="grid gap-6 sm:grid-cols-2">
                            <flux:input wire:model="starts_on" :label="__('Check-in')" type="date" required autofocus />
                            <flux:input wire:model="ends_on" :label="__('Check-out')" type="date" required />
                        </div>
                    @elseif ($this->chosen['departure'] !== null)
                        <flux:callout icon="calendar-days" :heading="__('Departs with the tour')">
                            <flux:callout.text>{{ $this->chosen['departure'] }}</flux:callout.text>
                        </flux:callout>
                    @elseif ($this->chosen['mode'] === AvailabilityMode::Capacity)
                        <flux:input wire:model="starts_on" :label="__('Date')" type="date" required autofocus class="max-w-56" />
                    @else
                        <flux:text>{{ __('This is not booked for dates.') }}</flux:text>
                    @endif

                    <div class="grid gap-6 sm:grid-cols-2">
                        <flux:input wire:model="adults" :label="__('Adults')" type="number" min="1" max="100" required />
                        <flux:input wire:model="kids" :label="__('Children')" type="number" min="0" max="100" required />
                    </div>

                    @foreach ($this->questions as $question)
                        <div wire:key="question-{{ $question->id }}">
                            @switch ($question->question_type)
                                @case (BookingQuestionType::LongText)
                                    <flux:textarea wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" rows="3" />
                                    @break
                                @case (BookingQuestionType::Number)
                                    <flux:input wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" type="number" step="any" class="max-w-56" />
                                    @break
                                @case (BookingQuestionType::YesNo)
                                    <flux:radio.group wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" variant="segmented" class="max-w-56">
                                        <flux:radio value="yes" :label="__('Yes')" />
                                        <flux:radio value="no" :label="__('No')" />
                                    </flux:radio.group>
                                    @break
                                @case (BookingQuestionType::Date)
                                    <flux:input wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" type="date" class="max-w-56" />
                                    @break
                                @case (BookingQuestionType::Choice)
                                    <flux:select wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" :placeholder="__('Choose…')">
                                        @foreach ($question->choices ?? [] as $choice)
                                            <flux:select.option :value="$choice">{{ $choice }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @break
                                @default
                                    <flux:input wire:model="answers.{{ $question->id }}" :label="$question->label" :badge="$question->is_required ? null : __('Optional')" type="text" autocomplete="off" />
                            @endswitch
                        </div>
                    @endforeach

                    <flux:error name="availability" />
                @else
                    <dl class="grid gap-6 sm:grid-cols-2">
                        <div>
                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Guest') }}</dt>
                            <dd class="font-medium">{{ $this->summary['guest'] }}</dd>
                            <flux:text size="sm">{{ $this->summary['email'] }}@if ($guest_mode === 'new') · {{ __('registered as they are booked') }}@endif</flux:text>
                        </div>
                        <div>
                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Booking') }}</dt>
                            <dd class="font-medium">{{ $this->summary['listing'] }}</dd>
                            <flux:text size="sm">{{ $this->summary['option'] }}</flux:text>
                        </div>
                        <div>
                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Dates') }}</dt>
                            <dd class="font-medium">{{ $this->summary['dates'] ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Quantity') }}</dt>
                            <dd class="font-medium">{{ $this->summary['units'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Total') }}</dt>
                            <dd class="font-semibold tabular-nums">{{ $this->summary['total']->format() }}</dd>
                        </div>

                        @foreach ($this->answered as $answer)
                            <div wire:key="answered-{{ $loop->index }}">
                                <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ $answer['question'] }}</dt>
                                <dd class="font-medium whitespace-pre-line">{{ $answer['answer'] }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    <flux:error name="availability" />
                @endif
            </div>
        </div>

        <div class="flex items-center justify-between border-t border-zinc-200 px-6 py-4 sm:px-8 lg:px-12 lg:py-6 dark:border-zinc-700">
            @if ($step > 1)
                <flux:button icon="chevron-left" wire:click="previousStep">{{ __('Go back') }}</flux:button>
            @else
                <flux:button :href="route('tenant.bookings')" wire:navigate variant="ghost">{{ __('Cancel') }}</flux:button>
            @endif

            <flux:button variant="primary" type="submit">
                {{ $step < count($this->stepLabels) ? __('Continue') : __('Book and approve') }}
            </flux:button>
        </div>
    </form>
</div>
