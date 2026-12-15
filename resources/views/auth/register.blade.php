@extends('layouts.login')

@section('title', 'Créer un compte')

@section('content')
    <div class="mb-6">
        <span class="eyebrow text-primary-600">Espace client</span>
        <h1 class="mt-2 font-display text-2xl font-extrabold text-ink">Créer votre compte</h1>
        <p class="mt-1.5 text-sm text-ink-muted">Quelques informations et vous pourrez suivre vos dossiers.</p>
    </div>

    @if (session('status'))
        <x-ui.alert type="success" class="mb-5">{{ session('status') }}</x-ui.alert>
    @endif
    @if (session('success'))
        <x-ui.alert type="success" class="mb-5">{{ session('success') }}</x-ui.alert>
    @endif
    @if (session('error'))
        <x-ui.alert type="danger" class="mb-5">{{ session('error') }}</x-ui.alert>
    @endif

    <form method="POST" action="{{ route('register') }}" class="space-y-4">
        @csrf

        <div>
            <label for="name" class="mb-1.5 block text-sm font-semibold text-ink">
                Nom complet <span class="text-accent-600">*</span>
            </label>
            <input type="text" id="name" name="name" value="{{ old('name') }}" required autofocus
                   autocomplete="name" placeholder="Nom complet"
                   class="field">
            @error('name')
                <p class="mt-1.5 text-sm text-accent-600">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="email" class="mb-1.5 block text-sm font-semibold text-ink">
                Email <span class="text-accent-600">*</span>
            </label>
            <input type="email" id="email" name="email" value="{{ old('email') }}" required
                   autocomplete="email" placeholder="hello@example.com"
                   class="field">
            @error('email')
                <p class="mt-1.5 text-sm text-accent-600">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="phone" class="mb-1.5 block text-sm font-semibold text-ink">Téléphone</label>
            <input type="text" id="phone" name="phone" value="{{ old('phone') }}"
                   autocomplete="tel" placeholder="074010203"
                   class="field">
            @error('phone')
                <p class="mt-1.5 text-sm text-accent-600">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="password" class="mb-1.5 block text-sm font-semibold text-ink">
                Mot de passe <span class="text-accent-600">*</span>
            </label>
            <input type="password" id="password" name="password" required
                   autocomplete="new-password" placeholder="Mot de passe"
                   class="field">
            @error('password')
                <p class="mt-1.5 text-sm text-accent-600">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="password_confirmation" class="mb-1.5 block text-sm font-semibold text-ink">
                Confirmer le mot de passe <span class="text-accent-600">*</span>
            </label>
            <input type="password" id="password_confirmation" name="password_confirmation" required
                   autocomplete="new-password" placeholder="Confirmer le mot de passe"
                   class="field">
            @error('password_confirmation')
                <p class="mt-1.5 text-sm text-accent-600">{{ $message }}</p>
            @enderror
        </div>

        <x-ui.button type="submit" variant="accent" class="mt-2 w-full">S'enregistrer</x-ui.button>
    </form>

    <p class="mt-6 text-center text-sm text-ink-muted">
        Déjà un compte ?
        <a href="{{ route('login') }}" class="font-semibold text-primary-600 hover:text-primary-700">Connexion</a>
    </p>
@endsection
