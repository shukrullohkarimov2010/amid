@props(['request', 'drivers' => []])

{{-- Что запрошено: сервер:порт/база и тип СУБД. Значения только из модели запроса. --}}
@php
    $driverNames = $drivers + ['mysql' => 'MySQL', 'pgsql' => 'PostgreSQL', 'sqlsrv' => 'Microsoft SQL Server'];
    $driverLabel = $driverNames[$request->db_driver] ?? $request->db_driver;
@endphp
<div {{ $attributes->class(['min-w-0']) }}>
    <p class="dba-mono truncate font-semibold text-graphite-950" title="{{ $request->host }}:{{ $request->port }}/{{ $request->database }}">{{ $request->database }}</p>
    <p class="dba-mono mt-0.5 truncate text-xs text-graphite-600">{{ $request->host }}:{{ $request->port }}</p>
    <p class="mt-1 text-xs font-medium text-graphite-600">{{ $driverLabel }}</p>
</div>
