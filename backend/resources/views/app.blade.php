<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-mode="{{ auth()->user()?->mode() ?? config('memorylane.default_mode') }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title data-inertia>{{ config('app.name', 'MemoryLane') }}</title>

        <!-- PWA -->
        <link rel="manifest" href="/manifest.json">
        <meta name="theme-color" content="#dadfd6">
        <link rel="icon" href="/favicon.ico?v=2" sizes="32x32">
        <link rel="icon" href="/icons/favicon.svg?v=2" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png?v=2">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="MemoryLane">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">

        <!-- Thème clair/sombre : appliqué avant le rendu pour éviter tout flash (FOUC) -->
        <script>
            (function () {
                try {
                    var stored = localStorage.getItem('theme');
                    var dark = stored
                        ? stored === 'dark'
                        : window.matchMedia('(prefers-color-scheme: dark)').matches;
                    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
                    if (dark) {
                        var meta = document.querySelector('meta[name="theme-color"]');
                        if (meta) meta.setAttribute('content', '#1a1b1c');
                    }
                } catch (e) {}
            })();
        </script>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Anton&family=Besley:ital,wght@0,500;0,600;0,700;1,500&family=Figtree:wght@400;500;600;700&family=Kalam&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @if (app()->getLocale() !== 'fr')
            {{-- Dictionnaire de l'interface, avant l'application (script classique, mis en cache) --}}
            <script src="{{ route('i18n.script', ['locale' => app()->getLocale(), 'v' => \App\Http\Controllers\LocaleController::version(app()->getLocale())]) }}"></script>
        @endif
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
