@props(['items', 'unit' => 'ответов', 'label' => 'Распределение'])

{{--
    Кольцо с долями и подписями. items — [['label' =>, 'value' =>, 'color' =>], ...]; доли и итог считаются здесь же
    из переданных значений (метод наибольшего остатка: сумма долей ровно 100%). Без скриптов, цвет не единственный носитель смысла:
    у каждой доли есть подпись и число.
--}}
@php
    $rows = collect($items)->values();
    $total = (int) $rows->sum('value');
    $shares = [];
    if ($total > 0) {
        $raw = $rows->map(fn ($row): float => (int) $row['value'] / $total * 100)->all();
        $shares = array_map(fn (float $v): int => (int) floor($v), $raw);
        $rest = 100 - array_sum($shares);
        $order = array_keys($raw);
        usort($order, fn (int $a, int $b): int => ($raw[$b] - floor($raw[$b])) <=> ($raw[$a] - floor($raw[$a])));
        foreach (array_slice($order, 0, max(0, $rest)) as $index) {
            $shares[$index]++;
        }
    }
    $offset = 0.0;
    $word = fn (int $n): string => ($n % 10 === 1 && $n % 100 !== 11) ? 'ответ' : (in_array($n % 10, [2, 3, 4], true) && ! in_array($n % 100, [12, 13, 14], true) ? 'ответа' : 'ответов');
@endphp

<div class="donut-wrap" role="group" aria-label="{{ $label }}">
    <div class="donut-ring">
        <svg viewBox="0 0 36 36" aria-hidden="true">
            <circle cx="18" cy="18" r="15.9155" fill="none" stroke="#edf1ea" stroke-width="4.2" />
            @foreach ($rows as $index => $row)
                @php
                    $part = $total > 0 ? (int) $row['value'] / $total * 100 : 0;
                    $gap = $rows->count() > 1 ? 0.8 : 0;
                @endphp
                @if ($part > 0)
                    <circle cx="18" cy="18" r="15.9155" fill="none" stroke="{{ $row['color'] }}" stroke-width="4.2" stroke-dasharray="{{ round(max($part - $gap, 0.1), 3) }} {{ round(100 - max($part - $gap, 0.1), 3) }}" stroke-dashoffset="{{ round(-$offset, 3) }}" />
                @endif
                @php($offset += $part)
            @endforeach
        </svg>
        <div class="donut-center">
            <span class="donut-total">{{ number_format($total, 0, ',', "\u{00A0}") }}</span>
            <span class="donut-unit">{{ $word($total) }}</span>
        </div>
    </div>

    <ul class="donut-legend">
        @foreach ($rows as $index => $row)
            <li>
                <span class="donut-swatch" style="background: {{ $row['color'] }}" aria-hidden="true"></span>
                <span>{{ $row['label'] }}</span>
                <span class="donut-share">{{ $shares[$index] ?? 0 }}%</span>
            </li>
        @endforeach
    </ul>
</div>
