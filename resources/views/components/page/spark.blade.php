@props(['values', 'label' => 'Динамика по дням', 'accent' => false])

{{--
    Мини-график тренда без скриптов. Значения — как пришли со страницы; null (нет данных за день)
    разрывает линию, а не превращается в ноль. Масштаб — от минимума до максимума ряда.
--}}
@php
    $points = collect($values)->values();
    $known = $points->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);
    $count = $points->count();
    $min = $known->isEmpty() ? 0.0 : (float) $known->min();
    $max = $known->isEmpty() ? 0.0 : (float) $known->max();
    $span = $max - $min;
    $width = 100;
    $height = 32;
    $pad = 3;
    $x = fn (int $i): float => $count > 1 ? $pad + ($width - 2 * $pad) * $i / ($count - 1) : $width / 2;
    $y = fn (float $v): float => $span > 0 ? $pad + ($height - 2 * $pad) * (1 - ($v - $min) / $span) : $height / 2;

    $runs = [];
    $current = [];
    foreach ($points as $i => $v) {
        if ($v === null) {
            if ($current !== []) {
                $runs[] = $current;
                $current = [];
            }

            continue;
        }
        $current[] = [round($x($i), 2), round($y((float) $v), 2)];
    }
    if ($current !== []) {
        $runs[] = $current;
    }

    $lastRun = $runs === [] ? [] : $runs[array_key_last($runs)];
    $lastPoint = $lastRun === [] ? null : $lastRun[array_key_last($lastRun)];
@endphp

@if ($known->isNotEmpty())
    @php($gradient = 'sg'.substr(md5(json_encode($runs).$label), 0, 8))
    <svg {{ $attributes->class(['g-spark', 'g-spark-v2' => $accent]) }} viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" role="img" aria-label="{{ $label }}">
        @if ($accent)
            <defs>
                <linearGradient id="{{ $gradient }}" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" style="stop-color: var(--acc); stop-opacity: 0.28" />
                    <stop offset="100%" style="stop-color: var(--acc); stop-opacity: 0" />
                </linearGradient>
            </defs>
        @endif
        @foreach ($runs as $run)
            @if (count($run) > 1)
                @if ($accent)
                    <polygon points="{{ collect($run)->map(fn ($p) => $p[0].','.$p[1])->implode(' ') }} {{ $run[array_key_last($run)][0] }},{{ $height }} {{ $run[0][0] }},{{ $height }}" class="g-spark-area" fill="url(#{{ $gradient }})" />
                @endif
                <polyline points="{{ collect($run)->map(fn ($p) => $p[0].','.$p[1])->implode(' ') }}" class="g-spark-line" vector-effect="non-scaling-stroke" />
            @endif
        @endforeach
        @if ($lastPoint)
            <circle cx="{{ $lastPoint[0] }}" cy="{{ $lastPoint[1] }}" r="2.6" class="g-spark-dot" />
        @endif
    </svg>
@endif
