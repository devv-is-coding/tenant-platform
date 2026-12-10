{{--
    A page shown on its own, full screen: the guide's tour stop QR and the
    showcase after it. No navigation or footer, so nothing on screen but the
    page; the staff go back with the page's own link or by closing the tab.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-svh bg-ground text-zinc-800 dark:text-zinc-100">
        {{ $slot }}

        @fluxScripts
    </body>
</html>
