@props(['items', 'unit' => '', 'label' => 'График', 'decimals' => 0])

{{--
    Столбчатый график без скриптов: высота столбца — доля от «круглого» максимума оси.

    items — список [label, caption, value]: подпись под столбцом, вторая строка подписи
    (дата) и число. Числа приходят из контроллера как есть; здесь они только
    масштабируются. Пустой набор или одни нули — честное пустое состояние,
    а не плоская линия, которую можно принять за данные.
--}}
@php
    $items = collect($items)->values();
    $peak = (float) $items->max(fn (array $item): float => (float) $item[2]);
    $hasData = $peak > 0;

    // Шаг оси — «круглое» число (1, 2, 2.5, 5 × 10^n), чтобы подписи делений были ровными;
    // верх оси — ближайшее кратное шагу не меньше пика. Для целых данных шаг не бывает дробным.
    $step = 1.0;
    if ($hasData) {
        $rawStep = $peak / 4;
        $magnitude = 10 ** floor(log10($rawStep));
        foreach ([1, 2, 2.5, 5, 10] as $candidate) {
            if ($candidate * $magnitude >= $rawStep) {
                $step = $candidate * $magnitude;
                break;
            }
        }
        if ($decimals === 0) {
            $step = max(1, ceil($step));
        }
    }
    $axisTop = $hasData ? $step * ceil($peak / $step) : 1.0;
    $tickCount = max(1, (int) round($axisTop / $step));
    $ticks = array_map(fn (int $i): float => $i / $tickCount, range($tickCount, 0));

    $format = fn (float $value): string => number_format($value, $decimals, ',', "\u{00A0}");
@endphp

@if (! $hasData)
    <x-page.empty icon="chart" title="За этот период данных нет" text="График появится, когда в журнале будут запросы." />
@else
    <figure {{ $attributes }} aria-label="{{ $label }}">
        <div class="flex gap-3">
            {{-- Подписи оси --}}
            <div class="relative h-56 w-11 flex-none text-right text-[0.6875rem] tabular-nums text-graphite-600" aria-hidden="true">
                @foreach ($ticks as $tick)
                    <span class="absolute right-0 -translate-y-1/2" style="top: {{ (1 - $tick) * 100 }}%">{{ $format($axisTop * $tick) }}</span>
                @endforeach
            </div>

            <div class="min-w-0 flex-1">
                <div class="relative h-56">
                    @foreach ($ticks as $tick)
                        <div class="absolute inset-x-0 border-t {{ $tick == 0 ? 'border-graphite-300' : 'border-dashed border-line' }}" style="top: {{ (1 - $tick) * 100 }}%" aria-hidden="true"></div>
                    @endforeach

                    <div class="absolute inset-0 flex items-end gap-2 sm:gap-4">
                        @foreach ($items as $index => [$name, $caption, $value])
                            @php($share = $axisTop > 0 ? min(100, ((float) $value / $axisTop) * 100) : 0)
                            <div class="group relative flex h-full min-w-0 flex-1 items-end justify-center" title="{{ $name }}, {{ $caption }}: {{ $format((float) $value) }} {{ $unit }}">
                                <div
                                    class="w-full max-w-[3.25rem] origin-bottom rounded-t-lg bg-brand-600 transition-colors duration-150 ease-swift group-hover:bg-brand-800 motion-safe:animate-fade-up"
                                    style="height: {{ $value > 0 ? max(2, $share) : 0 }}%; animation-delay: {{ $index * 40 }}ms"
                                ></div>
                                @if ($value > 0)
                                    <span class="pointer-events-none absolute left-1/2 z-10 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-graphite-900 px-2 py-1 text-[0.6875rem] font-semibold tabular-nums text-white shadow-e2 group-hover:block" style="bottom: calc({{ max(2, $share) }}% + 6px)">{{ $format((float) $value) }} {{ $unit }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- Подписи дней --}}
                <div class="mt-2 flex gap-2 sm:gap-4">
                    @foreach ($items as [$name, $caption, $value])
                        <div class="min-w-0 flex-1 text-center">
                            <p class="text-xs font-semibold text-graphite-800">{{ $name }}</p>
                            <p class="text-[0.6875rem] text-graphite-600">{{ $caption }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </figure>
@endif
