<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'light') === 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(0.9844 0.0059 59.7);
            }

            html.dark {
                background-color: oklch(0.1807 0.0143 51.2);
            }
        </style>

        @php($mark = \App\Models\Setting::get('mark_path'))
        @if ($mark)
            {{-- The uploaded Mark logo is the app icon (png or jpg, never svg). --}}
            <link rel="icon" href="{{ Storage::disk('public')->url($mark) }}">
            <link rel="apple-touch-icon" href="{{ Storage::disk('public')->url($mark) }}">
        @else
            <link rel="icon" href="/favicon.ico?v=2" sizes="any">
            <link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png?v=2">
        @endif

        {{-- Installable app (Chrome "Install app"): full screen, locked to landscape. --}}
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="#FCF8F4">

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ \App\Models\Setting::get('app_name') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
