{{--
    Схематичная миниатюра карточки дашборда, собранная из типов его виджетов: сверху плитки-числа, под ними до двух диаграмм.
    Данные: $layout — результат DashboardPresenter::thumbLayout (kpis, panels, empty).
    Рисунок только показывает состав дашборда и ничего не считает: числа здесь не нужны, а запрос в витрину на каждую
    карточку сделал бы список медленным.
--}}
@if ($layout['empty'])
    <div class="dx-thumb-empty"><span>+</span> Виджетов пока нет</div>
@else
    @if ($layout['kpis'] > 0)
        <div class="dx-thumb-kpis {{ $layout['panels'] === [] ? 'is-solo' : '' }}" style="--n: {{ $layout['kpis'] }}">
            @foreach (range(1, $layout['kpis']) as $i)
                <i></i>
            @endforeach
        </div>
    @endif
    @if ($layout['panels'] !== [])
        <div class="dx-thumb-panels n{{ count($layout['panels']) }}">
            @foreach ($layout['panels'] as $kind)
                <div class="dx-mini dx-mini-{{ $kind }}">
                    @switch($kind)
                        @case('line')
                            <svg viewBox="0 0 100 40" preserveAspectRatio="none" aria-hidden="true"><polyline points="0,30 12,26 25,28 38,18 50,22 63,12 76,16 88,6 100,10" fill="none" stroke="#2f6f2a" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>
                            @break
                        @case('bar')
                            @foreach ([38, 62, 34, 50, 74, 44, 82] as $height)
                                <b style="height: {{ $height }}%"></b>
                            @endforeach
                            @break
                        @case('hbar')
                            @foreach ([96, 78, 60, 44, 32] as $width)
                                <b style="width: {{ $width }}%"></b>
                            @endforeach
                            @break
                        @case('pie')
                        @case('doughnut')
                            <svg viewBox="0 0 64 64" aria-hidden="true"><g transform="rotate(-90 32 32)" fill="none" stroke-width="{{ $kind === 'pie' ? 26 : 12 }}"><circle cx="32" cy="32" r="{{ $kind === 'pie' ? 13 : 20 }}" stroke="#15694f" stroke-dasharray="{{ $kind === 'pie' ? '51 82' : '78 126' }}"/><circle cx="32" cy="32" r="{{ $kind === 'pie' ? 13 : 20 }}" stroke="#9cc88f" stroke-dasharray="{{ $kind === 'pie' ? '18 82' : '27 126' }}" stroke-dashoffset="{{ $kind === 'pie' ? '-51' : '-78' }}"/><circle cx="32" cy="32" r="{{ $kind === 'pie' ? 13 : 20 }}" stroke="#e5c76b" stroke-dasharray="{{ $kind === 'pie' ? '13 82' : '21 126' }}" stroke-dashoffset="{{ $kind === 'pie' ? '-69' : '-105' }}"/></g></svg>
                            @break
                        @default
                            <i></i><i></i><i></i><i></i><i></i>
                    @endswitch
                </div>
            @endforeach
        </div>
    @endif
@endif
