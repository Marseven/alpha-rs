@extends('layouts.client')

@section('title', 'Mes devis')
@section('page_title', 'Mes devis')

@php
    $statusStyles = [
        'primary'   => 'text-primary-700 bg-primary-50 border-primary-200',
        'success'   => 'text-success-700 bg-success-50 border-success-200',
        'warning'   => 'text-warning-700 bg-warning-50 border-warning-200',
        'danger'    => 'text-accent-700 bg-accent-50 border-accent-100',
        'secondary' => 'text-ink-muted bg-line-subtle border-line',
        'info'      => 'text-primary-700 bg-primary-50 border-primary-200',
    ];
@endphp

@section('content')
    <div class="mx-auto max-w-[1400px] space-y-6">

        <p class="text-base text-ink-muted">Suivez vos demandes de devis et réglez-les en ligne.</p>

        <div class="rounded-2xl border border-line bg-white shadow-card">
            @if ($quotes->count())
                @php
                    $rows = $quotes->map(function ($quote) use ($statusStyles) {
                        $st = App\Http\Controllers\Controller::status($quote->status);

                        return (object) [
                            'quote' => $quote,
                            'name' => trim($quote->firstname . ' ' . $quote->lastname) ?: '—',
                            'service' => $quote->service->label ?? '—',
                            'date' => $quote->created_at?->format('d/m/Y'),
                            'status' => $st['message'] ?? '—',
                            'pill' => $st ? ($statusStyles[$st['type']] ?? $statusStyles['secondary']) : $statusStyles['secondary'],
                        ];
                    });
                    $downloadIcon = 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3';
                @endphp

                {{-- Small screens: one card per quote instead of a sideways-scrolling table. --}}
                <ul class="divide-y divide-line-subtle md:hidden">
                    @foreach ($rows as $row)
                        <li class="px-4 py-4">
                            <div class="flex items-start justify-between gap-3">
                                <span class="font-mono text-sm font-semibold text-primary-600">{{ $row->quote->reference }}</span>
                                <span class="inline-flex flex-none items-center rounded-full border px-3 py-1 text-[13px] font-bold {{ $row->pill }}">{{ $row->status }}</span>
                            </div>
                            <div class="mt-1.5 font-semibold text-ink">{{ $row->name }}</div>
                            <div class="text-[15px] text-ink-muted">{{ $row->service }} · {{ $row->date }}</div>
                            <div class="mt-2 flex flex-wrap items-center gap-x-5">
                                @if ($row->quote->devis)
                                    <a href="{{ route('files.quote', [$row->quote, 'devis']) }}" class="inline-flex min-h-[44px] items-center gap-1.5 text-[15px] font-semibold text-ink-muted hover:text-primary-600">
                                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $downloadIcon }}"/></svg>
                                        Télécharger
                                    </a>
                                @endif
                                <a href="{{ url('quote/payment/' . $row->quote->id) }}" class="inline-flex min-h-[44px] items-center gap-1.5 text-[15px] font-semibold text-primary-600 hover:text-primary-700">
                                    Voir le devis <span aria-hidden="true">→</span>
                                </a>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div class="hidden overflow-x-auto md:block">
                    {{-- Search and pagination only pay off past one page. --}}
                    <table @if ($quotes->count() > 10) data-datatable @endif class="w-full text-left text-base">
                        <thead>
                            <tr class="border-b border-line bg-canvas text-[13px] uppercase tracking-wide text-ink-muted">
                                <th scope="col" class="px-6 py-3 font-semibold">Référence</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Demandeur</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Service</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Date</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Statut</th>
                                <th scope="col" class="px-6 py-3"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr class="border-b border-line-subtle last:border-0 hover:bg-canvas">
                                    <td class="whitespace-nowrap px-6 py-4 font-mono text-sm font-semibold text-primary-600">{{ $row->quote->reference }}</td>
                                    <td class="px-6 py-4 font-medium text-ink">{{ $row->name }}</td>
                                    <td class="px-6 py-4 text-ink-muted">{{ $row->service }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-ink-muted">{{ $row->date }}</td>
                                    <td class="px-6 py-4">
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full border px-3 py-1 text-[13px] font-bold {{ $row->pill }}">{{ $row->status }}</span>
                                    </td>
                                    <td class="px-6 py-4 text-right">
                                        <div class="inline-flex items-center justify-end gap-5 whitespace-nowrap">
                                            @if ($row->quote->devis)
                                                <a href="{{ route('files.quote', [$row->quote, 'devis']) }}" class="inline-flex items-center gap-1.5 text-[15px] font-semibold text-ink-muted transition-colors hover:text-primary-600">
                                                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $downloadIcon }}"/></svg>
                                                    Télécharger
                                                </a>
                                            @endif
                                            <a href="{{ url('quote/payment/' . $row->quote->id) }}" class="inline-flex items-center gap-1.5 text-[15px] font-semibold text-primary-600 hover:text-primary-700">
                                                Voir le devis <span aria-hidden="true">→</span>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="flex flex-col items-center justify-center px-6 py-16 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-50 text-primary-600" aria-hidden="true">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Zm0 0v6h6"/></svg>
                    </div>
                    <h2 class="mt-4 font-display text-lg font-bold text-ink">Aucun devis pour le moment</h2>
                    <p class="mt-1 max-w-sm text-base text-ink-muted">Vos demandes de devis apparaîtront ici. Lancez-en une pour commencer.</p>
                    <x-ui.button variant="primary" href="{{ route('quote') }}" class="mt-5">Demander un devis</x-ui.button>
                </div>
            @endif
        </div>

    </div>
@endsection
