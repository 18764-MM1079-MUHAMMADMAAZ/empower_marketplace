<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Empower') }} — @yield('title', 'Compliance Marketplace')</title>
    <link rel="icon" type="image/x-icon" href="{{ asset('images/favicon.ico') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="min-h-screen bg-page font-sans antialiased">

    {{-- Public navbar --}}
    <nav class="sticky top-0 z-50 bg-white/95 backdrop-blur border-b border-empower-border shadow-sm">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex h-16 items-center justify-between">
                <a href="{{ route('home') }}" class="flex items-center gap-2">
                    <img src="{{ asset('images/logo.png') }}" alt="Empower" class="h-[34px] sm:h-[45px] w-auto" data-img-fallback="hide">
                    <span class="text-xl font-semibold text-navy">Empower</span>
                </a>

                <div class="hidden md:flex items-center gap-8">
                    <a href="{{ route('home') }}#services" class="text-sm text-empower-muted hover:text-accent transition-colors">Services</a>
                    <a href="{{ route('home') }}#pricing" class="text-sm text-empower-muted hover:text-accent transition-colors">Pricing</a>
                    <a href="{{ route('home') }}#process" class="text-sm text-empower-muted hover:text-accent transition-colors">Process</a>
                    <a href="{{ route('contact') }}" class="text-sm text-empower-muted hover:text-accent transition-colors">Contact</a>
                </div>

                <div class="flex items-center gap-3">
                    @auth
                        <a href="{{ route('portal') }}" wire:navigate class="text-sm font-medium text-accent hover:underline">My Portal</a>
                    @else
                        <a href="{{ route('login') }}" class="text-sm font-medium text-empower-muted hover:text-accent transition-colors">Log in</a>
                        <a href="{{ route('register') }}" class="rounded-lg bg-[#2299dd] px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-[#087fa9] transition-colors">Get Started</a>
                    @endauth
                </div>
            </div>
        </div>
    </nav>

    <main>
        {{ $slot }}
    </main>

    <footer class="bg-navy-dark text-white py-10 mt-16">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                <p class="text-sm text-white/50">&copy; {{ date('Y') }} Empower Marketplace. All rights reserved.</p>
                <div class="flex gap-6">
                    <a href="{{ route('home') }}#pricing" class="text-sm text-white/50 hover:text-white transition-colors">Pricing</a>
                    <a href="{{ route('contact') }}" class="text-sm text-white/50 hover:text-white transition-colors">Contact</a>
                </div>
            </div>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
