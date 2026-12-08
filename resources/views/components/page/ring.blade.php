@props(['value', 'label' => 'Доля', 'size' => 'h-36 w-36'])

{{-- Кольцевой индикатор доли (0–100). Число и в центре, и в aria-label для скринридера. --}}
@php($percent = max(0, min(100, (float) $value)))
<div {{ $attributes->class(['g-ring', $size]) }} role="img" aria-label="{{ $label }}: {{ round($percent) }}%">
    <svg viewBox="0 0 36 36" class="h-full w-full -rotate-90" aria-hidden="true">
        <circle cx="18" cy="18" r="15.9155" fill="none" class="g-ring-track" stroke-width="3.2" />
        <circle cx="18" cy="18" r="15.9155" fill="none" class="g-ring-value" stroke-width="3.2" stroke-linecap="round" pathLength="100" stroke-dasharray="{{ round($percent, 2) }} 100" />
    </svg>
    <span class="g-ring-text" aria-hidden="true">{{ round($percent) }}<small>%</small></span>
</div>
