{{-- Numbered section heading of the quote form. Expects $number (int) and $step (id, title, hint). --}}
<div class="flex items-start gap-3">
    <span class="mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-full bg-primary-600 font-display text-[15px] font-bold text-white" aria-hidden="true">{{ $number }}</span>
    <div>
        <h2 class="font-display text-lg font-bold text-ink"><span class="sr-only">Étape {{ $number }} sur 3 : </span>{{ $step['title'] }}</h2>
        <p class="mt-1 text-[15px] text-ink-muted">{{ $step['hint'] }}</p>
    </div>
</div>
