@props(['listing', 'rejectedBy' => null])

{{--
    A rejected listing's reason, with who sent it back and when (UX-2). The
    listing page shows it at the top and again beside sending, so the writer
    reads it where they fix the listing and where they send it.

        <x-tenant.listing-sent-back :listing="$this->listing" :rejected-by="$this->rejectedBy" />

    The manager is unnamed when their account is gone, and the date is left
    out when it was not recorded.
--}}
@php
    $who = $rejectedBy?->full_name ?? __('A manager');
    $heading = $listing->rejected_at
        ? __(':name sent it back on :date', ['name' => $who, 'date' => $listing->rejected_at->toFormattedDateString()])
        : __(':name sent it back', ['name' => $who]);
@endphp

<flux:callout variant="warning" icon="exclamation-triangle" :heading="$heading" {{ $attributes }}>
    <flux:callout.text>{{ $listing->rejection_reason }}</flux:callout.text>
</flux:callout>
