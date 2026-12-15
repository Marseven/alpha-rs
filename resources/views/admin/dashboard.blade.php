@extends('layouts.backoffice')

@section('title', 'Tableau de bord')
@section('page_title', 'Tableau de bord')

@section('content')
    <div class="mx-auto max-w-[1400px] space-y-8">

        <p class="text-base text-ink-muted">Suivi de l'activité, des dossiers et des paiements Relief Services.</p>

        @php
            // Narrow no-break space: an amount never splits across two lines.
            $money = fn ($amount) => number_format((float) $amount, 0, ',', "\u{202F}");
            $figures = [
                ['label' => 'Dossiers au total', 'value' => $folders],
                ['label' => 'Montant facturé', 'value' => $money($payment_total), 'unit' => 'XAF'],
                ['label' => 'Pays de destination', 'value' => $countries],
                ['label' => 'Hôpitaux partenaires', 'value' => $hospitals],
                ['label' => 'Utilisateurs', 'value' => $users],
            ];
        @endphp

        {{-- What needs attention first, then the reference figures in one quiet band. --}}
        <section aria-labelledby="kpi-activity" class="space-y-5">
            <h2 id="kpi-activity" class="sr-only">Activité</h2>
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                <x-ui.stat-card label="Dossiers en attente" :value="$folders_pending ?? 0" tone="warning"
                    icon="M12 6v6l4 2M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z" />
                <x-ui.stat-card label="Dossiers traités" :value="$folders_end ?? 0" tone="success"
                    icon="M22 11.08V12a10 10 0 1 1-5.93-9.14M22 4 12 14.01l-3-3" />
                <x-ui.stat-card label="Total encaissé" :value="$money($payment_pay)" unit="XAF" tone="success" class="sm:col-span-2 lg:col-span-1"
                    icon="M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" />
            </div>

            <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-line bg-line shadow-card sm:grid-cols-3 xl:grid-cols-5">
                @foreach ($figures as $figure)
                    <div class="bg-white px-5 py-4 {{ $loop->first ? 'col-span-2 sm:col-span-1' : '' }}">
                        <dt class="text-sm font-semibold text-ink-muted">{{ $figure['label'] }}</dt>
                        <dd class="mt-1.5 flex flex-wrap items-baseline gap-x-1.5 leading-none">
                            <span class="font-display text-2xl font-extrabold text-ink">{{ $figure['value'] }}</span>
                            @isset($figure['unit'])<span class="font-mono text-[13px] font-semibold text-ink-muted">{{ $figure['unit'] }}</span>@endisset
                        </dd>
                    </div>
                @endforeach
            </dl>
        </section>

        {{-- Derniers devis --}}
        <section aria-labelledby="latest-quotes" class="rounded-2xl border border-line bg-white shadow-card">
            <div class="flex items-center justify-between border-b border-line px-6 py-4">
                <h2 id="latest-quotes" class="font-display text-lg font-bold text-ink">Derniers devis</h2>
                <a href="{{ url('admin/list-quotes') }}" class="inline-flex min-h-[44px] items-center text-[15px] font-semibold text-primary-600 hover:text-primary-700">Tout voir <span class="ml-1" aria-hidden="true">→</span></a>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-[15px]">
                    <thead>
                        <tr class="border-b border-line bg-canvas text-[13px] uppercase tracking-wide text-ink-muted">
                            <th scope="col" class="px-6 py-3 font-semibold">Référence</th>
                            <th scope="col" class="px-6 py-3 font-semibold">Client</th>
                            <th scope="col" class="px-6 py-3 font-semibold">Service</th>
                            <th scope="col" class="px-6 py-3 font-semibold">Destination</th>
                            <th scope="col" class="px-6 py-3 font-semibold">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($quotes as $quote)
                            <tr class="border-b border-line-subtle last:border-0 hover:bg-canvas">
                                <td class="whitespace-nowrap px-6 py-3.5 font-mono text-sm text-primary-600">{{ $quote->reference }}</td>
                                <td class="px-6 py-3.5 font-medium text-ink">{{ $quote->firstname }} {{ $quote->lastname }}</td>
                                <td class="px-6 py-3.5 text-ink-muted">{{ $quote->service->label ?? '—' }}</td>
                                <td class="px-6 py-3.5 text-ink-muted">{{ $quote->country->label ?? '—' }}</td>
                                <td class="whitespace-nowrap px-6 py-3.5 text-ink-muted">{{ $quote->created_at?->format('d/m/Y') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-6 py-8 text-center text-ink-muted">Aucun devis pour le moment.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

    </div>
@endsection
