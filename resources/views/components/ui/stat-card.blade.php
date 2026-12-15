@props([
    'label',
    'value',
    'unit' => null, // e.g. 'XAF', shown smaller on the same line as the value
    'icon' => null, // svg <path d="…"> data
    'tone' => 'primary', // primary | success | warning | accent
])
@php
    $tones = [
        'primary' => 'bg-primary-50 text-primary-600',
        'success' => 'bg-success-50 text-success-600',
        'warning' => 'bg-warning-50 text-warning-700',
        'accent'  => 'bg-accent-50 text-accent-600',
    ];
    $chip = $tones[$tone] ?? $tones['primary'];
@endphp
<div {{ $attributes->merge(['class' => 'rounded-2xl border border-line bg-white p-5 shadow-card']) }}>
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <div class="text-sm font-semibold text-ink-muted">{{ $label }}</div>
            <div class="mt-2 flex flex-wrap items-baseline gap-x-1.5 gap-y-1 leading-none">
                <span class="font-display text-3xl font-extrabold text-ink">{{ $value }}</span>
                @if ($unit)
                    <span class="whitespace-nowrap font-mono text-sm font-semibold text-ink-muted">{{ $unit }}</span>
                @endif
            </div>
        </div>
        @if ($icon)
            <div class="flex h-10 w-10 flex-none items-center justify-center rounded-xl {{ $chip }}" aria-hidden="true">
                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $icon }}"/></svg>
            </div>
        @endif
    </div>
    {{ $slot }}
</div>
