{{--
    Группы данных: какие области бизнеса в витрине есть целиком, какие частично, каких нет.

    Снимок строит TableGroups (php artisan semantic:groups) и запоминает на полчаса. Таблицы, которых в витрине нет,
    названы «нет данных»; если источник не ответил, группа помечена «не проверено», а не «нет».
    Красного нет намеренно: отсутствие данных — это пробел, а не авария.
--}}
@php
    $badges = [
        'full' => ['badge-success', 'Есть целиком'],
        'partial' => ['badge-warning', 'Есть частично'],
        'absent' => ['badge-neutral', 'Нет данных'],
        'unknown' => ['badge-neutral', 'Не проверено'],
    ];
@endphp

<x-page.section eyebrow="Данные" title="Группы данных" description="Таблицы витрины, разложенные по смыслу: по этим группам чат знает, о чём может ответить.">
    @if (empty($tableGroups))
        <x-page.empty icon="database" title="Проверка ещё не выполнялась" text="Группы появятся после первой загрузки данных. Проверить сразу: php artisan semantic:groups." class="!py-8" />
    @else
        <ul class="divide-y divide-line" data-table-groups>
            @foreach ($tableGroups['groups'] as $group)
                @php
                    [$badgeClass, $badgeText] = $badges[$group['state']] ?? $badges['unknown'];
                    $absent = collect($group['tables'])->where('state', 'absent')->pluck('label');
                    $emptyTables = collect($group['tables'])->where('state', 'empty');
                    $unchecked = collect($group['tables'])->where('state', 'unknown')->count();
                @endphp
                <li class="flex flex-wrap items-start justify-between gap-x-6 gap-y-2 py-4 first:pt-0 last:pb-0" data-group="{{ $group['id'] }}">
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-bold text-graphite-950">{{ $group['label'] }}</p>
                        <p class="mt-0.5 text-sm leading-6 text-graphite-600">{{ $group['description'] }}</p>
                        @if ($absent->isNotEmpty())
                            <p class="mt-1 text-sm leading-6 text-graphite-500">Нет в витрине: {{ $absent->implode(', ') }}.</p>
                        @endif
                        @foreach ($emptyTables as $table)
                            <p class="mt-1 text-sm leading-6 text-graphite-500">
                                @if ($table['name'] === 'orders' && isset($settings) && $settings->sqlDriver() === 'sqlsrv')
                                    Суммы и статусы заказов клиентов не подключены к загрузке из SQL Server. Движения товаров по заказам учитываются отдельно.
                                @else
                                    В таблице «{{ $table['label'] }}» пока нет строк.
                                @endif
                            </p>
                        @endforeach
                        @if ($unchecked > 0)
                            <p class="mt-1 text-sm leading-6 text-graphite-500">Источник не ответил, таблиц не проверено: {{ $unchecked }}.</p>
                        @endif
                    </div>
                    <div class="flex flex-none flex-col items-end gap-1 text-right">
                        <span class="badge {{ $badgeClass }}">{{ $badgeText }}</span>
                        <span class="text-sm tabular-nums text-graphite-600">{{ $group['present'] }} из {{ $group['total'] }} таблиц</span>
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="mt-4 text-xs text-graphite-500">Проверено {{ \Illuminate\Support\Carbon::parse($tableGroups['checked_at'])->companyTime()->format('d.m.Y H:i') }}.</p>
    @endif
</x-page.section>
