<!DOCTYPE html>
<html lang="fr" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Espace client') — Relief Services</title>

    <link rel="shortcut icon" type="image/png" href="{{ asset('images/LogoRSA.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
</head>
<body class="min-h-screen bg-canvas text-ink">

    @php
        $navItems = [
            ['route' => 'list-folder', 'label' => 'Mes dossiers', 'icon' => 'M9 12h6m-6 4h6M9 8h6M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1Z'],
            ['route' => 'list-quotes', 'label' => 'Mes devis', 'icon' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Zm0 0v6h6'],
            ['route' => 'payments', 'label' => 'Paiements', 'icon' => 'M3 10h18M7 15h1m4 0h1M5 5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z'],
            ['route' => 'profil', 'label' => 'Mon profil', 'icon' => 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z'],
        ];
        // Medical staff (doctor/cnamgs) have their own dedicated space (layouts.medical),
        // not a link inside the client area.
    @endphp

    <div class="flex min-h-screen">
        {{-- Sidebar --}}
        <aside id="client-sidebar" class="fixed inset-y-0 left-0 z-40 hidden w-64 flex-col bg-primary-900 text-primary-100 lg:flex">
            <a href="{{ route('home') }}" class="flex items-center gap-3 border-b border-white/10 px-5 py-4">
                <img src="{{ asset('images/LogoRSA.png') }}" alt="Relief Services" class="h-9 w-auto">
                <span class="font-display text-base font-extrabold text-white">Relief Services</span>
            </a>

            <nav class="flex-1 space-y-1 px-3 py-5">
                @foreach ($navItems as $item)
                    @php $active = Route::has($item['route']) && request()->routeIs($item['route']); @endphp
                    <a href="{{ Route::has($item['route']) ? route($item['route']) : '#' }}" @if ($active) aria-current="page" @endif
                       class="relative flex min-h-[44px] items-center gap-3 rounded-lg px-3 py-2.5 text-[15px] font-semibold transition-colors {{ $active ? 'bg-white/[.12] text-white' : 'text-primary-200 hover:bg-white/[.06] hover:text-white' }}">
                        @if ($active)<span class="absolute left-0 top-1/2 h-6 -translate-y-1/2 rounded-r bg-[#2E9BE8]" style="width:3px"></span>@endif
                        <svg class="h-5 w-5 flex-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $item['icon'] }}"/></svg>
                        {{ $item['label'] }}
                    </a>
                @endforeach
            </nav>

            <div class="border-t border-white/10 p-3">
                <div class="flex items-center gap-3 rounded-lg px-3 py-2">
                    <div class="flex h-9 w-9 flex-none items-center justify-center rounded-full bg-white/15 font-display text-sm font-bold text-white">
                        {{ strtoupper(mb_substr(auth()->user()->name ?? 'U', 0, 1)) }}
                    </div>
                    <div class="min-w-0">
                        <div class="truncate text-[15px] font-semibold text-white">{{ auth()->user()->name ?? '' }}</div>
                        <div class="truncate text-sm text-primary-300">{{ auth()->user()->email ?? '' }}</div>
                    </div>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="mt-1">
                    @csrf
                    <button type="submit" class="flex min-h-[44px] w-full items-center gap-3 rounded-lg px-3 py-2.5 text-[15px] font-semibold text-primary-200 transition-colors hover:bg-white/[.06] hover:text-white">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                        Se déconnecter
                    </button>
                </form>
            </div>
        </aside>

        {{-- Main --}}
        <div class="flex min-h-screen min-w-0 flex-1 flex-col lg:pl-64">
            {{-- Topbar --}}
            {{-- The page title and the single "Nouvelle demande" CTA live here, not in each page. --}}
            <header class="sticky top-0 z-30 flex items-center justify-between gap-3 border-b border-line bg-white/95 px-4 py-3 backdrop-blur lg:px-8">
                <div class="flex min-w-0 items-center gap-3">
                    <button type="button" aria-controls="client-sidebar" aria-expanded="false" aria-label="Menu"
                            onclick="const s=document.getElementById('client-sidebar');s.classList.toggle('hidden');s.classList.toggle('flex');this.setAttribute('aria-expanded', String(!s.classList.contains('hidden')))"
                            class="inline-flex h-11 w-11 flex-none items-center justify-center rounded-lg border border-line-strong text-ink lg:hidden">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                    </button>
                    <h1 class="truncate font-display text-lg font-bold text-ink">@yield('page_title', 'Espace client')</h1>
                </div>
                <div class="flex flex-none items-center gap-2">
                    @if (auth()->check() && auth()->user()->isPlatformAdmin())
                        <x-ui.button variant="outline" href="{{ url('/admin/dashboard') }}" class="hidden sm:inline-flex">Espace admin</x-ui.button>
                    @endif
                    {{-- One red button per screen: a page whose main action is red sets @section('page_primary_action', 'true') and this CTA turns blue. --}}
                    <x-ui.button :variant="$__env->hasSection('page_primary_action') ? 'primary' : 'accent'" href="{{ route('quote') }}" class="px-3 sm:px-5" aria-label="Nouvelle demande">
                        <svg class="h-5 w-5 sm:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                        <span class="hidden sm:inline">Nouvelle demande</span>
                    </x-ui.button>
                </div>
            </header>

            @include('layouts.flash')

            {{-- Extra bottom room on small screens so the assistant button never hides the last row. --}}
            <main class="flex-1 px-4 pb-24 pt-6 lg:px-8 lg:py-8">
                @yield('content')
                {{ $slot ?? '' }}
            </main>
        </div>
    </div>

    <x-chatbot />

    @stack('scripts')
</body>
</html>
