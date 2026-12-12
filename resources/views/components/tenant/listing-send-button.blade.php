@props(['ready', 'publishesAtOnce', 'done', 'total', 'next' => null, 'describedBy' => null])

{{--
    The listing page's Send for approval (or Publish now) button (UX-7), in
    the aside and in the bar along a phone's bottom edge.

        <x-tenant.listing-send-button :ready="$this->isReadyToSend" :publishes-at-once="$this->publishesAtOnce" :done="$this->readinessDone" :total="count($this->readiness)" :next="$this->firstStillNeeded" />

    Ready, it opens the confirmation. Not ready, it is an outline with how
    many checks are done, and stays reachable to a screen reader
    (aria-disabled rather than disabled, so its hint is read); pressing it
    goes straight to the section of the first thing the listing still needs
    (`next`, a readiness key) and focuses the control there that meets it,
    marked `data-readiness-control` (UX-8). Without one, it goes to the
    Ready to send? checklist. In the dark theme Flux fills an outline button
    zinc 700, close to a ready button; the not-ready one keeps a clear face
    there, so it reads as not yet (UX-8).
--}}
@php
    $label = $publishesAtOnce ? __('Publish now') : __('Send for approval');
    $target = $next !== null ? 'listing-'.$next : 'listing-ready';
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
        :data-goes-to="$target"
        x-on:click="
            const section = document.getElementById($el.dataset.goesTo);
            const control = section?.querySelector('[data-readiness-control]') ?? section?.querySelector('[data-still-needed]');
            section?.scrollIntoView({ block: 'start', behavior: 'smooth' });
            control?.focus({ preventScroll: true })
        "
        {{ $attributes->class('w-full dark:bg-transparent! dark:hover:bg-white/5!') }}
    >
        {{ $label }}
        <span class="text-zinc-500 tabular-nums dark:text-zinc-400" data-test="send-count">· {{ __(':done of :total done', ['done' => $done, 'total' => $total]) }}</span>
    </flux:button>
@endif
