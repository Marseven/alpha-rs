@extends('layouts.client')

@section('title', 'Mon devis')
@section('page_title', 'Mon devis')

@php
    $statusStyles = [
        'primary'   => 'text-primary-700 bg-primary-50 border-primary-200',
        'success'   => 'text-success-700 bg-success-50 border-success-200',
        'warning'   => 'text-warning-700 bg-warning-50 border-warning-200',
        'danger'    => 'text-accent-700 bg-accent-50 border-accent-100',
        'secondary' => 'text-ink-muted bg-line-subtle border-line',
        'info'      => 'text-primary-700 bg-primary-50 border-primary-200',
    ];
    $st = App\Http\Controllers\Controller::status($quote->status);
    $pill = $st ? ($statusStyles[$st['type']] ?? $statusStyles['secondary']) : $statusStyles['secondary'];
    $isPaid = in_array((int) $quote->status, [STATUT_PAID, STATUT_DO], true);
@endphp

{{-- While « Payer » is shown it is the page's red action: the top-bar CTA turns blue. --}}
@unless ($isPaid || $operators === [])
    @section('page_primary_action', 'true')
@endunless

@section('content')
    <div class="mx-auto max-w-2xl space-y-6">

        {{-- En-tête --}}
        <div>
            <a href="{{ route('list-quotes') }}" class="inline-flex min-h-[44px] items-center gap-1.5 text-[15px] font-semibold text-ink-muted transition-colors hover:text-primary-600">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                Mes devis
            </a>
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <span class="eyebrow">Devis</span>
                    <h2 class="mt-2 font-display text-2xl font-extrabold text-ink">{{ $quote->reference ?: 'Demande de devis' }}</h2>
                </div>
                <span class="inline-flex items-center whitespace-nowrap rounded-full border px-3 py-1 text-[13px] font-bold {{ $pill }}">
                    {{ $st['message'] ?? '—' }}
                </span>
            </div>
        </div>

        {{-- Récapitulatif de la demande --}}
        <x-ui.card padding="p-0">
            <div class="border-b border-line px-6 py-4">
                <h3 class="font-display text-base font-bold text-ink">Détails de la demande</h3>
            </div>
            <dl class="px-6 py-2">
                <div class="flex items-center justify-between border-b border-line-subtle py-3">
                    <dt class="text-base text-ink-muted">Patient</dt>
                    <dd class="text-base font-semibold text-ink">{{ trim($quote->firstname . ' ' . $quote->lastname) ?: '—' }}</dd>
                </div>
                <div class="flex items-center justify-between border-b border-line-subtle py-3">
                    <dt class="text-base text-ink-muted">Service</dt>
                    <dd class="text-base font-semibold text-ink">{{ $service?->label ?? '—' }}</dd>
                </div>
                <div class="flex items-center justify-between py-3">
                    <dt class="text-base text-ink-muted">Date de la demande</dt>
                    <dd class="text-base font-semibold text-ink">{{ $quote->created_at?->format('d/m/Y') ?? '—' }}</dd>
                </div>
            </dl>
        </x-ui.card>

        {{-- Le devis --}}
        <x-ui.card padding="p-0">
            <div class="border-b border-line px-6 py-4">
                <h3 class="font-display text-base font-bold text-ink">Votre devis</h3>
            </div>
            <div class="px-6 py-5">
                @if ($quote->devis)
                    <a href="{{ route('files.quote', [$quote, 'devis']) }}" class="inline-flex items-center gap-2 rounded-lg border-[1.5px] border-primary-200 bg-primary-50 px-4 py-2.5 text-base font-semibold text-primary-700 transition-colors hover:bg-primary-100">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Zm0 0v6h6"/></svg>
                        Télécharger le devis (PDF)
                    </a>
                    @if ($quote->response)
                        <div class="mt-4 rounded-lg border border-line bg-canvas px-4 py-3">
                            <div class="text-xs font-semibold uppercase tracking-wide text-ink-muted">Message de notre équipe</div>
                            <p class="mt-1 whitespace-pre-line text-base text-ink">{{ $quote->response }}</p>
                        </div>
                    @endif
                @else
                    <div class="flex items-start gap-3 text-base text-ink-muted">
                        <svg class="mt-0.5 h-5 w-5 flex-none text-warning-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v4m0 4h.01"/></svg>
                        <p>Votre devis sera disponible ici dès que votre demande aura été traitée par nos équipes. Vous serez notifié par e-mail.</p>
                    </div>
                @endif
            </div>
        </x-ui.card>

        {{-- Paiement des frais de service --}}
        <x-ui.card :featured="true" padding="p-0">
            <div class="border-b border-line px-6 py-5">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <div class="text-[13px] font-medium text-ink-muted">Frais de service</div>
                        <div class="mt-0.5 font-display text-lg font-bold text-ink">{{ $service?->label ?? 'Relief Services' }}</div>
                    </div>
                    @if (!empty($quote->reference))
                        <span class="inline-flex items-center rounded-full border border-line bg-canvas px-3 py-1 font-mono text-[13px] font-semibold text-primary-600">{{ $quote->reference }}</span>
                    @endif
                </div>
            </div>

            @if ($isPaid)
                <div class="px-6 py-8 text-center">
                    <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-success-50 text-success-600">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                    </div>
                    <div class="mt-3 font-display text-lg font-bold text-ink">Frais de service réglés</div>
                    <p class="mt-1 text-base text-ink-muted">Merci, votre paiement a bien été reçu.</p>
                </div>
            @else
                <div class="px-6 py-8 text-center">
                    <div class="text-[13px] font-medium uppercase tracking-wide text-ink-muted">Montant à régler</div>
                    <div class="mt-2 font-display text-4xl font-extrabold leading-none text-ink">
                        {{ number_format($amount ?? 0, 0, ',', ' ') }} <span class="text-2xl text-ink-muted">XAF</span>
                    </div>
                </div>

                <div class="border-t border-line bg-canvas px-6 py-6">
                    @if (config('services.pvit.lab') && auth()->user()?->isPlatformAdmin())
                        {{-- PVIT_LAB : seuls les administrateurs peuvent lancer un paiement. --}}
                        <x-ui.alert type="warning" class="mb-5">
                            <span><strong>Mode test PVit</strong> : paiement simulé, aucun débit réel. Les clients ne peuvent pas payer tant que <code>PVIT_LAB</code> est actif.</span>
                        </x-ui.alert>
                    @endif
                    @if ($operators === [])
                        <x-ui.alert type="warning">Le paiement en ligne est momentanément indisponible.</x-ui.alert>
                    @else
                        <p class="text-center text-base text-ink-muted">Réglez vos frais d'assistance pour la poursuite de votre procédure.</p>
                        {{-- POST + CSRF : lancer un paiement appelle PVit, jamais sur un simple lien. --}}
                        <form method="POST" action="{{ url('quote/pay/' . $quote->id) }}" class="mt-5">
                            @csrf
                            {{-- Le moyen choisi décide du compte PVit encaissé (un compte par moyen). --}}
                            <fieldset @error('operator') aria-describedby="operator-error" @enderror>
                                <legend class="mb-2 text-base font-semibold text-ink">Votre moyen de paiement</legend>
                                <div class="grid gap-3 {{ count($operators) === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }}">
                                    @foreach ($operators as $operator)
                                        <label class="flex min-h-[56px] cursor-pointer items-center gap-3 rounded-lg border-[1.5px] border-line bg-white px-4 py-3 transition-colors hover:border-primary-200 has-[:checked]:border-primary-600 has-[:checked]:bg-primary-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary-600 has-[:focus-visible]:ring-offset-2">
                                            <input type="radio" name="operator" value="{{ $operator->value }}" required
                                                @checked(old('operator') === $operator->value || count($operators) === 1)
                                                class="h-5 w-5 border-line text-primary-600 focus:ring-0 focus:ring-offset-0">
                                            <span>
                                                <span class="block text-base font-semibold text-ink">{{ $operator->label() }}</span>
                                                @if ($operator->hint())
                                                    <span class="block text-sm text-ink-muted">{{ $operator->hint() }}</span>
                                                @endif
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('operator')
                                    <p id="operator-error" class="mt-2 text-sm font-semibold text-accent-700">{{ $message }}</p>
                                @enderror
                            </fieldset>
                            <div class="mt-5 flex justify-center">
                                <x-ui.button variant="accent" type="submit" class="w-full sm:w-auto">
                                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 10h18M5 5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z"/></svg>
                                    Payer {{ number_format($amount ?? 0, 0, ',', ' ') }} XAF
                                </x-ui.button>
                            </div>
                        </form>
                        <p class="mt-3 text-center text-sm text-ink-muted">Vous validez le paiement sur la page sécurisée de PVit. Les frais de transaction s'ajoutent à ce montant.</p>
                        <p class="mt-4 flex items-center justify-center gap-1.5 text-[13px] text-ink-muted">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/></svg>
                            Paiement sécurisé
                        </p>
                    @endif
                </div>
            @endif
        </x-ui.card>

    </div>
@endsection
