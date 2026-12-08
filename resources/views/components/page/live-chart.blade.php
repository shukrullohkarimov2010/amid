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

        <details class="g-data-table mt-4">
            <summary class="cursor-pointer text-sm font-semibold text-brand-700 hover:text-brand-800">Показать данные таблицей</summary>
            <div class="table-wrap mt-3">
                <div class="table-scroll">
                    <table class="table">
                        <caption class="sr-only">{{ $label }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ $tableHead }}</th>
                                @foreach ($datasets as $dataset)
                                    <th scope="col" class="text-right">{{ $dataset['label'] }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($labels as $i => $name)
                                <tr>
                                    <th scope="row" class="font-medium text-graphite-800">{{ $tooltipTitles[$i] ?? $name }}</th>
                                    @foreach ($datasets as $dataset)
                                        <td class="text-right tabular-nums">{{ $format($dataset['data'][$i] ?? null) }}</td>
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
