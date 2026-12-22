@extends('layouts.public')

{{-- Retour du client après paiement : l'état vient de nos données, confirmé auprès de PVit, jamais de l'URL. --}}
@php
    $state = match ((int) $payment->status) {
        5 => 'paid',
        3, 4 => 'declined', // refusé, ou expiré sans confirmation
        default => 'pending',
    };
    $heading = [
        'paid' => 'Paiement confirmé',
        'pending' => 'Paiement en cours de confirmation',
        'declined' => 'Paiement non abouti',
    ][$state];
    $entity = $folder ?? $quote;
    $entityLabel = $folder ? 'Dossier médical N°' . $folder->id : 'Devis N°' . $quote->id;
    $retryUrl = $quote ? url('quote/payment/' . $quote->id) : route('profil');
    $amount = number_format((float) $payment->amount, 0, ',', ' ') . ' XAF';
    $paidAt = $payment->paid_at ? \Illuminate\Support\Carbon::parse($payment->paid_at)->format('d/m/Y H:i') : '—';
    // Auto-reload only for a recent payment: past 10 min, the client reloads by hand.
    $autoRefresh = $state === 'pending' && $payment->created_at?->gt(now()->subMinutes(10));
@endphp

@section('title', $heading)

@section('content')
    <section class="bg-canvas">
        <div class="mx-auto max-w-2xl px-4 py-16 lg:py-20">
            <span class="eyebrow">Espace client · Paiement</span>
            <h1 class="mt-3 font-display text-3xl font-extrabold text-ink sm:text-4xl">{{ $heading }}</h1>

            @if ($state === 'paid')
                <p class="mt-3 text-base text-ink-muted">Votre paiement a bien été reçu. Un reçu récapitulatif est disponible ci-dessous.</p>
            @elseif ($state === 'pending')
                <p class="mt-3 text-base text-ink-muted">
                    @if ($autoRefresh)
                        Nous attendons la confirmation de votre opérateur, en général en moins de 3 minutes. Cette page se met à jour automatiquement ; vous pouvez aussi la quitter, votre espace client sera mis à jour dès la confirmation.
                    @else
                        Votre opérateur n'a pas encore confirmé ce paiement. Rechargez cette page dans quelques minutes ; votre espace client sera mis à jour dès la confirmation.
                    @endif
                </p>
            @else
                <p class="mt-3 text-base text-ink-muted">Votre opérateur n'a pas confirmé ce paiement. Vous pouvez réessayer depuis votre espace client.</p>
            @endif

            <x-ui.card class="mt-6" padding="p-0">
                {{-- En-tête reçu --}}
                <div class="flex flex-col gap-4 border-b border-line p-6 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-center gap-4">
                        @if ($state === 'paid')
                            <div class="flex h-12 w-12 flex-none items-center justify-center rounded-full bg-success-50 text-success-600">
                                <svg class="h-6 w-6" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                            </div>
                        @endif
                        <div>
                            <div class="font-display text-lg font-bold text-ink">{{ $entityLabel }}</div>
                            <div class="font-mono text-sm text-primary-600">{{ $entity->reference }}</div>
                        </div>
                    </div>
                    <div class="sm:text-right">
                        <div class="text-base font-semibold text-ink">{{ $entity->firstname }} {{ $entity->lastname }}</div>
                        <div class="text-base text-ink-muted">{{ $entity->email }}</div>
                    </div>
                </div>

                {{-- Détails --}}
                <div class="grid gap-6 p-6 sm:grid-cols-3">
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Date</div>
                        <div class="mt-1 text-base font-semibold text-ink">{{ $payment->created_at?->format('d/m/Y H:i') }}</div>
                    </div>
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Référence du paiement</div>
                        <div class="mt-1 break-all font-mono text-base font-semibold text-ink">{{ $payment->reference }}</div>
                    </div>
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Statut</div>
                        <div class="mt-1">
                            @if ($state === 'paid')
                                <x-ui.badge status="COMPLETED" label="Payé" />
                            @elseif ($state === 'pending')
                                <x-ui.badge status="IN_REVIEW" label="En attente" />
                            @else
                                <x-ui.badge status="CANCELLED" label="Non abouti" />
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Ligne facturée --}}
                <div class="border-t border-line px-6 py-5">
                    <div class="flex items-center justify-between gap-4">
                        <span class="text-base text-ink-muted">{{ $payment->description }}</span>
                        <span class="whitespace-nowrap font-display text-lg font-bold text-ink">{{ $amount }}</span>
                    </div>
                </div>

                {{-- Transaction --}}
                <div class="grid gap-6 border-t border-line bg-canvas p-6 sm:grid-cols-4">
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Opérateur</div>
                        <div class="mt-1 text-base font-semibold text-ink">{{ $payment->operatorLabel() ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">N° transaction</div>
                        <div class="mt-1 break-all font-mono text-base font-semibold text-ink">{{ $payment->transaction_id ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Payé le</div>
                        <div class="mt-1 text-base font-semibold text-ink">{{ $paidAt }}</div>
                    </div>
                    <div>
                        <div class="font-mono text-xs uppercase tracking-[0.14em] text-ink-muted">Total</div>
                        <div class="mt-1 whitespace-nowrap font-display text-base font-extrabold text-ink">{{ $amount }}</div>
                    </div>
                </div>
            </x-ui.card>

            <div class="mt-6 flex flex-wrap gap-3">
                @if ($state === 'declined')
                    <x-ui.button variant="accent" href="{{ $retryUrl }}">Réessayer le paiement</x-ui.button>
                @endif
                <x-ui.button variant="primary" href="{{ route('profil') }}">Retour à mon espace</x-ui.button>
                @if ($state === 'paid')
                    <button type="button" onclick="window.print();"
                        class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-canvas px-5 text-[15px] font-bold text-ink-muted transition-colors hover:bg-line-subtle">Imprimer le reçu</button>
                @endif
            </div>
        </div>
    </section>
@endsection

@if ($autoRefresh)
    @push('scripts')
        {{-- Chaque rechargement redemande le statut à PVit (au plus une fois toutes les 15 s). --}}
        <script>setTimeout(function () { window.location.reload(); }, 10000);</script>
    @endpush
@endif
