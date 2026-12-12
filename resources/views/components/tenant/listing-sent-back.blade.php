@props(['listing', 'rejectedBy' => null])

{{--
    A rejected listing's reason, with who sent it back and when (UX-2). The
    listing page shows it once, at the top of the aside above sending, so the
    writer reads it beside the checklist they fix the listing from.

        <x-tenant.listing-sent-back :listing="$this->listing" :rejected-by="$this->rejectedBy" />

    It is red like the Sent back badge (UX-7), one colour for one status; red
    700 on red 50 keeps the heading above AA in the light theme. Only the
    heading and icon are red: the reason is the manager's own words in
    neutral ink (UX-8), so a long one reads as instructions, not a wall of alarm.
    The manager is unnamed when their account is gone, and the date is left
    out when it was not recorded.
--}}
@php
    $who = $rejectedBy?->full_name ?? __('A manager');
    $heading = $listing->rejected_at
        ? __(':name sent it back on :date', ['name' => $who, 'date' => $listing->rejected_at->toFormattedDateString()])
        : __(':name sent it back', ['name' => $who]);
@endphp

<flux:callout variant="danger" icon="arrow-uturn-left" :heading="$heading" {{ $attributes }}>
    <flux:callout.text class="text-zinc-700! dark:text-zinc-200!">{{ $listing->rejection_reason }}</flux:callout.text>
</flux:callout>
