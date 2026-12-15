@extends('layouts.client')

@section('title', 'Mes dossiers')
@section('page_title', 'Mes dossiers')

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

        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-base text-ink-muted">Suivez l'avancement de vos demandes de prise en charge.</p>
            @if ($folders->count())
                <span class="inline-flex items-center gap-2 rounded-full border border-line bg-white px-3.5 py-1.5 text-[15px] font-semibold text-ink-muted shadow-card">
                    <span class="font-display text-base font-extrabold text-ink">{{ $folders->count() }}</span>
                    dossier{{ $folders->count() > 1 ? 's' : '' }}
                </span>
            @endif
        </div>

        <div class="rounded-2xl border border-line bg-white shadow-card">
            @if ($folders->count())
                @php
                    $rows = $folders->map(function ($folder) use ($statusStyles) {
                        $st = App\Http\Controllers\Controller::status($folder->status);

                        return (object) [
                            'reference' => $folder->reference,
                            'name' => trim($folder->firstname . ' ' . $folder->lastname) ?: '—',
                            'service' => $folder->service->label ?? '—',
                            'date' => $folder->created_at?->format('d/m/Y'),
                            // Narrow no-break space keeps "250 000 XAF" on one line.
                            'amount' => $folder->price ? number_format($folder->price, 0, ',', "\u{202F}") . "\u{00A0}XAF" : '—',
                            'status' => $st['message'] ?? '—',
                            'pill' => $st ? ($statusStyles[$st['type']] ?? $statusStyles['secondary']) : $statusStyles['secondary'],
                        ];
                    });
                @endphp

                {{-- Small screens: one card per folder instead of a sideways-scrolling table. --}}
                <ul class="divide-y divide-line-subtle md:hidden">
                    @foreach ($rows as $row)
                        <li class="px-4 py-4">
                            <div class="flex items-start justify-between gap-3">
                                <span class="font-mono text-sm font-semibold text-primary-600">{{ $row->reference }}</span>
                                <span class="inline-flex flex-none items-center rounded-full border px-3 py-1 text-[13px] font-bold {{ $row->pill }}">{{ $row->status }}</span>
                            </div>
                            <div class="mt-1.5 font-semibold text-ink">{{ $row->name }}</div>
                            <div class="text-[15px] text-ink-muted">{{ $row->service }} · {{ $row->date }}</div>
                            <div class="mt-1.5 font-semibold text-ink">{{ $row->amount }}</div>
                        </li>
                    @endforeach
                </ul>

                <div class="hidden overflow-x-auto md:block">
                    {{-- Search and pagination only pay off past one page. --}}
                    <table @if ($folders->count() > 10) data-datatable @endif class="w-full text-left text-base">
                        <thead>
                            <tr class="border-b border-line bg-canvas text-[13px] uppercase tracking-wide text-ink-muted">
                                <th scope="col" class="px-6 py-3 font-semibold">Référence</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Patient</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Service</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Date</th>
                                <th scope="col" class="px-6 py-3 text-right font-semibold">Montant</th>
                                <th scope="col" class="px-6 py-3 font-semibold">Statut</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr class="border-b border-line-subtle last:border-0 hover:bg-canvas">
                                    <td class="whitespace-nowrap px-6 py-4 font-mono text-sm font-semibold text-primary-600">{{ $row->reference }}</td>
                                    <td class="px-6 py-4 font-medium text-ink">{{ $row->name }}</td>
                                    <td class="px-6 py-4 text-ink-muted">{{ $row->service }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-ink-muted">{{ $row->date }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right font-semibold text-ink">{{ $row->amount }}</td>
                                    <td class="px-6 py-4">
                                        <span class="inline-flex items-center whitespace-nowrap rounded-full border px-3 py-1 text-[13px] font-bold {{ $row->pill }}">{{ $row->status }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="flex flex-col items-center justify-center px-6 py-16 text-center">
                    <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-50 text-primary-600" aria-hidden="true">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h6l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z"/></svg>
                    </div>
                    <h2 class="mt-4 font-display text-lg font-bold text-ink">Aucun dossier pour le moment</h2>
                    <p class="mt-1 max-w-sm text-base text-ink-muted">Vos demandes de prise en charge apparaîtront ici dès leur création.</p>
                    <x-ui.button variant="primary" href="{{ route('quote') }}" class="mt-5">Nouvelle demande</x-ui.button>
                </div>
            @endif
        </div>

    </div>
@endsection
