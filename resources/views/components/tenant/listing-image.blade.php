@props(['src', 'alt'])

{{--
    A listing's image at 16:9, with a plain stand-in when the file cannot be
    shown (UX-8): in the gallery, and as the featured image atop the aside.

        <x-tenant.listing-image :src="$media->url()" :alt="$alt" class="rounded-md" />

    Classes land on the image and its stand-in alike, so both keep one shape.
--}}
<div x-data="{ broken: false }" x-init="broken = $refs.image.complete && $refs.image.naturalWidth === 0">
    <img
        x-ref="image"
        x-show="! broken"
        x-on:error="broken = true"
        src="{{ $src }}"
        alt="{{ $alt }}"
        {{ $attributes->class('aspect-video w-full object-cover') }}
    />
    <div x-show="broken" style="display: none" {{ $attributes->class('flex aspect-video flex-col items-center justify-center gap-1 bg-zinc-100 text-center dark:bg-white/10') }}>
        <flux:icon.photo class="text-zinc-400 dark:text-zinc-500" />
        <flux:text size="sm">{{ __('This image cannot be shown') }}</flux:text>
    </div>
</div>
