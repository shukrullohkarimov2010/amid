@props([
    'title', 'eyebrow' => null, 'description' => null,
    'type' => 'line', 'labels' => [], 'datasets' => [], 'unit' => '', 'decimals' => 0,
    'label', 'summary' => null, 'tooltipTitles' => [], 'tableHead' => 'Период',
    'empty' => false, 'emptyTitle' => 'Данных пока нет', 'emptyText' => null, 'emptyIcon' => 'chart',
    'height' => 'h-64',
])

{{--
    Интерактивный график (Chart.js, resources/js/page-widgets.js) в карточке раздела.
    Данные — только те, что пришли на страницу: ни одно значение не достраивается.
    datasets — [['label' =>, 'data' => [..., null], 'color' => индекс палитры или список индексов]].
    null — «данных нет»: линия разрывается. Пустой набор — понятное пустое состояние с подсказкой
    (действие — в слоте), а не пустая рамка. Текстовая альтернатива: aria-label, подпись под
    графиком и таблица значений.
--}}
@php
    $spec = [
        'type' => $type,
        'labels' => array_values($labels),
        'datasets' => array_values($datasets),
        'unit' => $unit,
        'decimals' => $decimals,
        'tooltipTitles' => array_values($tooltipTitles),
    ];
    $format = fn ($v): string => $v === null ? 'нет данных' : number_format((float) $v, $decimals, ',', "\u{00A0}").($unit !== '' ? "\u{00A0}".$unit : '');

    /*
     * Полоска доли и подсветка пика — только когда показатель один, значения неотрицательные
     * и не все одинаковы: иначе полоска ничего не сравнивает.
     */
    $values = count($datasets) === 1
        ? array_map(fn ($v) => is_numeric($v) ? (float) $v : null, array_values($datasets[0]['data'] ?? []))
        : [];
    $known = array_values(array_filter($values, fn ($v) => $v !== null));
    $peak = $known === [] ? 0.0 : max($known);
    $withBars = $known !== [] && min($known) >= 0 && $peak > 0 && count(array_unique($known)) > 1;
@endphp

<x-page.section :eyebrow="$eyebrow" :title="$title" :description="$description" {{ $attributes }}>
    @if ($empty)
        <x-page.empty :icon="$emptyIcon" :title="$emptyTitle" :text="$emptyText" class="!py-9">{{ $slot }}</x-page.empty>
    @else
        <figure aria-label="{{ $label }}">
            <div class="g-chart relative {{ $height }}" data-page-chart data-chart="{{ json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) }}">
                <canvas role="img" aria-label="{{ $label }}">{{ $summary ?? $label }}</canvas>
            </div>
            @if ($summary)
                <figcaption class="mt-3 text-sm leading-6 text-graphite-600">{{ $summary }}</figcaption>
            @endif
        </figure>

        <details class="g-data-table dt-details mt-4">
            <summary class="dt-toggle">
                <x-page.icon name="chevron-right" class="dt-toggle-icon h-4 w-4" />
                <span class="dt-toggle-closed">Показать данные таблицей</span>
                <span class="dt-toggle-open">Скрыть таблицу</span>
            </summary>
            <div class="dt-wrap">
                <div class="table-scroll">
                    <table class="dt">
                        <caption class="sr-only">{{ $label }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ $tableHead }}</th>
                                @if ($withBars)
                                    <th scope="col" class="dt-bar-col"><span class="sr-only">Доля от наибольшего значения</span></th>
                                @endif
                                @foreach ($datasets as $dataset)
                                    <th scope="col" class="dt-num">{{ $dataset['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($labels as $i => $name)
                                <tr @class(['is-peak' => $withBars && ($values[$i] ?? null) === $peak])>
                                    <th scope="row">{{ $tooltipTitles[$i] ?? $name }}</th>
                                    @if ($withBars)
                                        <td class="dt-bar-col" aria-hidden="true">
                                            <span class="dt-bar"><span class="dt-bar-fill" style="width: {{ round((($values[$i] ?? 0) / $peak) * 100, 1) }}%"></span></span>
                                        </td>
                                    @endif
                                    @foreach ($datasets as $dataset)
                                        @php($cell = $dataset['data'][$i] ?? null)
                                        <td @class(['dt-num', 'is-zero' => is_numeric($cell) && (float) $cell === 0.0, 'is-empty' => $cell === null])>{{ $format($cell) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
    @endif
</x-page.section>
