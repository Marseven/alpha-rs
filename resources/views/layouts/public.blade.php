<!DOCTYPE html>
<html lang="fr" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @php
        $siteName = config('relief.name');
        // Inline @section('x','val') escapes its value once; decode then re-escape
        // exactly once so apostrophes/ampersands aren't double-encoded.
        $decode = fn ($v) => trim(html_entity_decode((string) $v, ENT_QUOTES));
        $pageName = $decode($__env->yieldContent('title', $siteName));
        $metaTitle = e($pageName === $siteName ? $siteName . ' — Conciergerie médicale & évacuation sanitaire' : $pageName . ' — ' . $siteName);
        $metaDesc = e($decode($__env->yieldContent('meta_description', config('relief.seo.description'))));
        $metaImage = asset($decode($__env->yieldContent('meta_image', config('relief.seo.og_image'))));
        $canonical = url()->current();
        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'MedicalOrganization',
            'name' => $siteName,
            'url' => url('/'),
            'logo' => asset('images/LogoRSA.png'),
            'image' => $metaImage,
            'description' => config('relief.seo.description'),
            'telephone' => config('relief.contact_phone') ?: '+241 76 55 57 81',
            'email' => config('relief.contact_email') ?: 'info@reliefservices.net',
            'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Libreville', 'addressCountry' => 'GA'],
            'areaServed' => ['@type' => 'Country', 'name' => 'Gabon'],
        ];
    @endphp

    <title>{!! $metaTitle !!}</title>
    <meta name="description" content="{!! $metaDesc !!}">
    <meta name="keywords" content="{{ config('relief.seo.keywords') }}">
    <meta name="author" content="{{ $siteName }}">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="{{ $canonical }}">

    {{-- Open Graph --}}
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $siteName }}">
    <meta property="og:locale" content="{{ config('relief.seo.locale') }}">
    <meta property="og:title" content="{!! $metaTitle !!}">
    <meta property="og:description" content="{!! $metaDesc !!}">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ $metaImage }}">

    {{-- Twitter --}}
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{!! $metaTitle !!}">
    <meta name="twitter:description" content="{!! $metaDesc !!}">
    <meta name="twitter:image" content="{{ $metaImage }}">

    <link rel="shortcut icon" type="image/png" href="{{ asset('images/LogoRSA.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <script type="application/ld+json">{!! json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
    @stack('styles')
</head>
<body class="bg-white text-ink">

    {{-- Topbar --}}
    <div class="bg-primary-900 text-primary-100">
        <div class="mx-auto flex max-w-container items-center justify-between gap-4 px-4 py-1.5 text-sm font-medium lg:px-6">
            <div class="flex flex-wrap items-center gap-x-6 gap-y-1">
                <span class="hidden items-center gap-1.5 min-[420px]:inline-flex">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                    Gabon · Congo · France
                </span>
                <span class="hidden items-center gap-1.5 sm:inline-flex">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92Z"/></svg>
                    (+241) 76 55 57 81
                </span>
                <span class="hidden items-center gap-1.5 md:inline-flex">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 5L2 7"/></svg>
                    info@reliefservices.net
                </span>
            </div>
            <div class="ml-auto flex items-center gap-5">
                <a href="{{ route('faq') }}" class="inline-flex min-h-[32px] items-center hover:text-white">FAQ</a>
                <a href="{{ route('track.form') }}" class="inline-flex min-h-[32px] items-center hover:text-white">Suivre mon dossier</a>
            </div>
        </div>
    </div>

    {{-- Nav --}}
    @php
        $navLinks = [
            ['url' => route('home'), 'label' => 'Accueil', 'active' => request()->routeIs('home')],
            ['url' => route('home') . '#services', 'label' => 'Nos services', 'active' => false],
            ['url' => route('simulator'), 'label' => 'Simulateur', 'active' => request()->routeIs('simulator', 'simulation.show')],
            ['url' => route('list-hospitals'), 'label' => 'Hôpitaux', 'active' => request()->routeIs('list-hospitals')],
            ['url' => route('contact.form'), 'label' => 'Contact', 'active' => request()->routeIs('contact.form')],
        ];
        // Red belongs to the page's own main action (hero, form submit), so the header CTA stays blue;
        // it is hidden on the quote page, which already is the quote.
        $showQuoteCta = ! request()->routeIs('quote');
    @endphp
    <header class="sticky top-0 z-40 border-b border-line bg-white/95 backdrop-blur">
        <nav class="mx-auto flex max-w-container items-center justify-between gap-3 px-4 py-3 lg:px-6" aria-label="Navigation principale">
            <a href="{{ route('home') }}" class="flex min-w-0 items-center gap-2.5 sm:gap-3">
                <img src="{{ asset('images/LogoRSA.png') }}" alt="" class="h-10 w-auto sm:h-11">
                <span class="whitespace-nowrap font-display text-base font-extrabold text-ink sm:text-lg">Relief Services</span>
            </a>

            <div class="hidden items-center gap-7 text-base font-semibold text-ink lg:flex">
                @foreach ($navLinks as $link)
                    <a href="{{ $link['url'] }}" @if ($link['active']) aria-current="page" @endif
                       class="py-2 transition-colors {{ $link['active'] ? 'text-primary-600' : 'hover:text-primary-600' }}">{{ $link['label'] }}</a>
                @endforeach
            </div>

            <div class="flex flex-none items-center gap-2 sm:gap-3">
                @auth
                    @if (auth()->user()->isPlatformAdmin())
                        <x-ui.button variant="outline" href="{{ url('/admin/dashboard') }}" class="hidden sm:inline-flex">Administration</x-ui.button>
                    @else
                        <x-ui.button variant="outline" href="{{ route('profil') }}" class="hidden sm:inline-flex">Mon espace</x-ui.button>
                    @endif
                @else
                    <x-ui.button variant="outline" href="{{ route('login') }}" class="hidden sm:inline-flex">Espace client</x-ui.button>
                @endauth
                @if ($showQuoteCta)
                    <x-ui.button variant="primary" href="{{ route('quote') }}" class="px-4 sm:px-5">
                        <span class="sm:hidden">Devis</span>
                        <span class="hidden sm:inline">Demander un devis</span>
                    </x-ui.button>
                @endif

                {{-- Mobile menu toggle --}}
                <button type="button" aria-controls="mobile-menu" aria-expanded="false" aria-label="Menu"
                        onclick="const m=document.getElementById('mobile-menu');m.classList.toggle('hidden');this.setAttribute('aria-expanded', String(!m.classList.contains('hidden')))"
                        class="inline-flex h-11 w-11 flex-none items-center justify-center rounded-lg border border-line-strong text-ink lg:hidden">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
            </div>
        </nav>

        {{-- Mobile menu panel --}}
        <div id="mobile-menu" class="hidden border-t border-line bg-white lg:hidden">
            <div class="mx-auto flex max-w-container flex-col px-4 py-2 text-base font-semibold text-ink">
                @foreach ($navLinks as $link)
                    <a href="{{ $link['url'] }}" @if ($link['active']) aria-current="page" @endif
                       class="flex min-h-[44px] items-center {{ $link['active'] ? 'text-primary-600' : '' }}">{{ $link['label'] }}</a>
                @endforeach
                @auth
                    @if (auth()->user()->isPlatformAdmin())
                        <a href="{{ url('/admin/dashboard') }}" class="flex min-h-[44px] items-center text-primary-600">Administration</a>
                    @else
                        <a href="{{ route('profil') }}" class="flex min-h-[44px] items-center text-primary-600">Mon espace</a>
                    @endif
                @else
                    <a href="{{ route('login') }}" class="flex min-h-[44px] items-center text-primary-600">Espace client</a>
                @endauth
            </div>
        </div>
    </header>

    @include('layouts.flash')

    <main>
        @yield('content')
        {{ $slot ?? '' }}
    </main>

    {{-- Footer --}}
    <footer id="contact" class="bg-primary-950 text-primary-100">
        <div class="brand-line"></div>
        <div class="mx-auto grid max-w-container gap-10 px-4 py-14 lg:grid-cols-4 lg:px-6">
            <div class="lg:col-span-1">
                <div class="mb-4 flex items-center gap-3">
                    <img src="{{ asset('images/LogoRSA.png') }}" alt="Relief Services" class="h-10 w-auto">
                    <span class="font-display text-lg font-extrabold text-white">Relief Services</span>
                </div>
                <p class="text-[15px] leading-relaxed text-primary-200">Assistance médicale et évacuation sanitaire depuis le Gabon : du devis jusqu'au retour, en toute confiance.</p>
            </div>

            <div>
                <div class="eyebrow mb-4 text-primary-300">Navigation</div>
                <ul class="space-y-2.5 text-[15px]">
                    <li><a href="{{ route('home') }}" class="hover:text-white">Accueil</a></li>
                    <li><a href="{{ route('simulator') }}" class="hover:text-white">Simulateur</a></li>
                    <li><a href="{{ route('list-hospitals') }}" class="hover:text-white">Hôpitaux partenaires</a></li>
                    <li><a href="{{ route('quote') }}" class="hover:text-white">Demander un devis</a></li>
                    <li><a href="{{ route('track.form') }}" class="hover:text-white">Suivre mon dossier</a></li>
                </ul>
            </div>

            <div>
                <div class="eyebrow mb-4 text-primary-300">Nos bureaux</div>
                <ul class="space-y-2 text-[15px] text-primary-200">
                    @foreach (config('relief.offices') as $office)
                        <li>
                            <span class="font-semibold text-white">{{ $office['city'] }}</span>
                            @if (!empty($office['phones']))
                                <span class="text-primary-300"> — {{ implode(' · ', $office['phones']) }}</span>
                            @endif
                        </li>
                    @endforeach
                    <li class="pt-1.5">
                        <a href="mailto:{{ config('relief.contact_email') }}" class="hover:text-white">{{ config('relief.contact_email') }}</a>
                    </li>
                </ul>
            </div>

            <div>
                <div class="eyebrow mb-4 text-primary-300">Informations</div>
                <ul class="space-y-2.5 text-[15px]">
                    <li><a href="{{ route('faq') }}" class="hover:text-white">FAQ</a></li>
                    <li><a href="{{ route('cgu') }}" class="hover:text-white">Conditions générales</a></li>
                    <li><a href="{{ route('pc') }}" class="hover:text-white">Politique de confidentialité</a></li>
                </ul>
            </div>
        </div>
        <div class="border-t border-white/10">
            <div class="mx-auto max-w-container px-4 py-5 text-center text-sm text-primary-300 lg:px-6">
                © {{ date('Y') }} Relief Services. Tous droits réservés.
            </div>
        </div>
    </footer>

    <x-chatbot />

    @stack('scripts')
</body>
</html>
