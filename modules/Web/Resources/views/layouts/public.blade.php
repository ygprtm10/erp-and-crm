<!DOCTYPE html>
<!-- Clean mobile-first public layout for tenant storefront, QR ordering, and laundry tracking -->
<html lang="id">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="description" content="{{ $metaDescription ?? '' }}" />
        <title>{{ $title ?? config('app.name') }}</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
        <!-- Main public Livewire page content -->
        <main>
            {{ $slot }}
        </main>

        @livewireScripts
    </body>
</html>

