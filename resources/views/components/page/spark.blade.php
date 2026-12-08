@props(['values', 'label' => 'Динамика по дням'])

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
    <svg {{ $attributes->class(['g-spark']) }} viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" role="img" aria-label="{{ $label }}">
        @foreach ($runs as $run)
            @if (count($run) > 1)
                <polyline points="{{ collect($run)->map(fn ($p) => $p[0].','.$p[1])->implode(' ') }}" class="g-spark-line" vector-effect="non-scaling-stroke" />
            @endif
        @endforeach
        @if ($lastPoint)
            <circle cx="{{ $lastPoint[0] }}" cy="{{ $lastPoint[1] }}" r="2.6" class="g-spark-dot" />
        @endif
    </svg>
@endif
