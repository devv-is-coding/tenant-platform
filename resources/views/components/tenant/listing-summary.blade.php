@props(['listing'])

{{--
    A listing's details, read-only (UX-4): what the listing page shows in
    place of its form while the listing cannot be changed, so a waiting or
    published listing reads as what customers see rather than as a form
    with every field greyed out.

        <x-tenant.listing-summary :listing="$this->listing" />

    Its type's profile fills the list; a value never given reads as a dash.
--}}
@php
    use App\Enums\ItemType;

    $profile = $listing->profile();
    $none = '—';
    $lines = fn (?array $values): array => array_values(array_filter($values ?? [], fn ($value): bool => filled($value)));

    $facts = match ($listing->item_type) {
        ItemType::Tour => [
            __('Departs') => $profile?->departs_on?->toFormattedDateString() ?? $none,
            __('Returns') => $profile?->returns_on?->toFormattedDateString() ?? $none,
            __('Adults, at most') => $profile?->max_adults ?? $none,
            __('Children, at most') => $profile?->max_kids ?? $none,
            __('Baggage') => $profile?->baggage_allowance_kg !== null ? __(':kg kg', ['kg' => $profile->baggage_allowance_kg]) : $none,
            __('Meeting point') => filled($profile?->meeting_point) ? $profile->meeting_point : $none,
        ],
        ItemType::Visa => [
            __('Processing') => $profile ? __(':min to :max days', ['min' => $profile->processing_days_min, 'max' => $profile->processing_days_max]) : $none,
            __('Valid for') => $profile ? __(':days days', ['days' => $profile->validity_days]) : $none,
        ],
        ItemType::Hotel => [
            __('Adults per room, at most') => $profile?->max_adults ?? $none,
            __('Check-in') => $profile ? substr((string) $profile->check_in_time, 0, 5) : $none,
            __('Check-out') => $profile ? substr((string) $profile->check_out_time, 0, 5) : $none,
        ],
    };

    [$listLabel, $list] = match ($listing->item_type) {
        ItemType::Tour => [__('Inclusions'), $lines($profile?->inclusions)],
        ItemType::Visa => [__('Requirements'), $lines($profile?->requirements)],
        ItemType::Hotel => [__('Amenities'), $lines($profile?->amenities)],
    };
@endphp

<flux:card {{ $attributes->class('flex flex-col gap-4') }}>
    <div>
        <flux:heading size="lg" level="2">{{ __('Details') }}</flux:heading>
        <flux:text class="mt-1">{{ __('What customers read about the listing in the app.') }}</flux:text>
    </div>

    @if (filled($listing->description))
        <flux:text class="whitespace-pre-line text-zinc-800 dark:text-white">{{ $listing->description }}</flux:text>
    @endif

    <dl class="grid grid-cols-[max-content_1fr] gap-x-8 gap-y-3 text-sm">
        @foreach ($facts as $label => $value)
            <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
            <dd>{{ $value }}</dd>
        @endforeach

        <dt class="text-zinc-500 dark:text-zinc-400">{{ $listLabel }}</dt>
        <dd>
            @if ($list === [])
                {{ $none }}
            @else
                <ul class="flex flex-col gap-1">
                    @foreach ($list as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>
            @endif
        </dd>
    </dl>
</flux:card>
