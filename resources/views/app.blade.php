<!DOCTYPE html>
@php($locale = $page['props']['seo']['locale'] ?? 'ar')
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: #F3F6FA;
            }

            html.dark {
                background-color: #0d1117;
            }
        </style>

        @if ($logoUrl = $page['props']['settings']['hospital_logo_url'] ?? null)
            <link rel="icon" href="{{ $logoUrl }}">
            <link rel="apple-touch-icon" href="{{ $logoUrl }}">
        @else
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @endif

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=cairo:400,500,600,700|tajawal:400,500,700" rel="stylesheet" />
        @if ($page['component'] === 'hms/Landing')
            <link href="https://fonts.bunny.net/css?family=ibm-plex-sans-arabic:400,500,600,700|plus-jakarta-sans:400,500,600,700" rel="stylesheet" />
        @endif
        @foreach ($page['props']['seo']['alternates'] ?? [] as $alternateLocale => $alternateUrl)
            <link rel="alternate" hreflang="{{ $alternateLocale }}" href="{{ $alternateUrl }}">
        @endforeach

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ $page['props']['seo']['title'] ?? config('app.name', 'Laravel') }}</title>
            @isset($page['props']['seo'])
                <meta data-inertia="description" name="description" content="{{ $page['props']['seo']['description'] }}">
                <meta property="og:title" content="{{ $page['props']['seo']['title'] }}">
                <meta property="og:description" content="{{ $page['props']['seo']['description'] }}">
            @endisset
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
