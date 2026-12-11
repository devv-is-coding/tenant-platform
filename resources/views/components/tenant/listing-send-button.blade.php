@props(['ready', 'publishesAtOnce', 'done', 'total', 'describedBy' => null])

{{--
    The listing page's Send for approval (or Publish now) button (UX-7), in
    the aside and in the bar along a phone's bottom edge.

        <x-tenant.listing-send-button :ready="$this->isReadyToSend" :publishes-at-once="$this->publishesAtOnce" :done="$this->readinessDone" :total="count($this->readiness)" />

    Ready, it opens the confirmation. Not ready, it is an outline with how
    many checks are done, and stays reachable to a screen reader
    (aria-disabled rather than disabled, so its hint is read); pressing it
    moves to the first thing the listing still needs.
--}}
@php
    $label = $publishesAtOnce ? __('Publish now') : __('Send for approval');
@endphp

@if ($ready)
    <flux:modal.trigger name="send-listing">
        <flux:button variant="primary" icon="paper-airplane" :aria-describedby="$describedBy" {{ $attributes->class('w-full') }}>{{ $label }}</flux:button>
    </flux:modal.trigger>
@else
    <flux:button
        variant="outline"
        icon="paper-airplane"
        aria-disabled="true"
        :aria-describedby="$describedBy"
        x-on:click="const next = document.querySelector('#listing-ready [data-still-needed]'); document.getElementById('listing-ready')?.scrollIntoView({ block: 'start', behavior: 'smooth' }); next?.focus({ preventScroll: true })"
        {{ $attributes->class('w-full') }}
    >
        {{ $label }}
        <span class="text-zinc-500 tabular-nums dark:text-zinc-400" data-test="send-count">· {{ __(':done of :total done', ['done' => $done, 'total' => $total]) }}</span>
    </flux:button>
@endif
