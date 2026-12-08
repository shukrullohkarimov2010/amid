@props(['status'])

{{--
    Статус запроса на подключение базы: бейдж с точкой.
    Подпись и тон берутся у перечисления DatabaseAccessStatus (label(), tone()), здесь только оформление.
--}}
@php
    $tone = $status->tone();
    $class = ['success' => 'badge-success', 'warning' => 'badge-warning', 'danger' => 'badge-danger'][$tone] ?? 'badge-neutral';
@endphp
<span {{ $attributes->class([$class, 'dba-status']) }} data-tone="{{ $tone }}"><span class="dba-status-dot" aria-hidden="true"></span>{{ $status->label() }}</span>
