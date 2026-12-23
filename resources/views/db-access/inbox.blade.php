<x-app-layout>
    {{--
        Входящие запросы на подключение базы (admin).
        Данные: $requests — страница пагинатора, $status — выбранный фильтр (pending|approved|rejected|cancelled|revoked|expired|all),
        $counts — число запросов по статусам, $currentConnection — [host, database, username] или null.
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Подключение базы"
            title="Входящие запросы"
            description="Запросы сотрудников на подключение базы данных. Здесь вы проверяете доступ, разрешаете или отклоняете."
        >
            @can('manage-one-c')
                <a href="{{ route('one-c.index') }}" class="btn-secondary">
                    <x-page.icon name="database" class="h-4 w-4" /> Страница «1С»
                </a>
            @endcan
        </x-page.header>
    </x-slot>

    @php
        $tabs = [
            'pending' => 'Ожидают решения',
            'approved' => 'Подключено',
            'rejected' => 'Отклонены',
            'cancelled' => 'Отменены',
            'revoked' => 'Отозваны',
            'expired' => 'Срок истёк',
            'all' => 'Все',
        ];
        $countOf = fn (string $key): int => $key === 'all' ? (int) array_sum($counts) : (int) ($counts[$key] ?? 0);
        $activeTab = array_key_exists((string) $status, $tabs) ? (string) $status : 'pending';
        $pendingTotal = $countOf('pending');
    @endphp

    <div class="g-page dba-page space-y-5">
        <x-page.dbaccess-flash />

        {{-- Текущее подключение платформы: одно на всю компанию. --}}
        <section class="dba-current" aria-label="Текущее подключение">
            <span class="stat-icon"><x-page.icon name="plug" /></span>
            <div class="min-w-0 flex-1">
                <p class="eyebrow">Текущее подключение</p>
                @if ($currentConnection)
                    <p class="dba-mono mt-1 break-all text-base font-semibold text-graphite-950">{{ $currentConnection['host'] ?? '—' }} / {{ $currentConnection['database'] ?? '—' }}</p>
                    <p class="mt-0.5 text-sm text-graphite-600">Учётная запись: <span class="dba-mono font-medium text-graphite-800">{{ $currentConnection['username'] ?? '—' }}</span></p>
                @else
                    <p class="mt-1 text-base font-semibold text-graphite-950">Не настроено</p>
                    <p class="mt-0.5 text-sm text-graphite-600">Подключение появится после того, как вы разрешите первый запрос.</p>
                @endif
            </div>
            <span @class(['badge max-sm:hidden', 'badge-success' => $currentConnection, 'badge-neutral' => ! $currentConnection])>
                <span class="dba-status-dot" aria-hidden="true"></span>{{ $currentConnection ? 'Подключено' : 'Нет подключения' }}
            </span>
        </section>

        {{-- Фильтры по статусам: ссылки со счётчиками. --}}
        <nav class="dba-tabs" aria-label="Фильтр запросов по статусу">
            @foreach ($tabs as $key => $label)
                @php $count = $countOf($key); @endphp
                <a
                    href="{{ route('db-access.inbox', ['status' => $key]) }}"
                    @class(['dba-tab', 'dba-tab-active' => $activeTab === $key])
                    @if ($activeTab === $key) aria-current="page" @endif
                >
                    {{ $label }}
                    <span @class(['dba-tab-count', 'dba-tab-count-hot' => $key === 'pending' && $count > 0])>{{ $count }}</span>
                </a>
            @endforeach
        </nav>

        @if ($requests->isEmpty())
            @if ($activeTab === 'pending')
                <x-page.empty icon="inbox" title="Новых запросов нет" text="Все запросы рассмотрены. Когда сотрудник отправит новый, он появится здесь, а у пункта меню загорится значок." />
            @elseif ($activeTab === 'all')
                <x-page.empty icon="inbox" title="Запросов пока не было" text="Сотрудники отправляют запросы из раздела «Подключение базы»." />
            @else
                <x-page.empty icon="inbox" title="В этом разделе пусто" text="Запросов с таким статусом нет.">
                    <a href="{{ route('db-access.inbox', ['status' => 'all']) }}" class="btn-secondary">Показать все запросы</a>
                </x-page.empty>
            @endif
        @else
            <section class="table-wrap dba-table-wrap" aria-label="Запросы на подключение">
                <div class="table-scroll">
                    <table class="table max-sm:block">
                        <thead class="max-sm:hidden">
                            <tr>
                                <th>Автор</th>
                                <th>База</th>
                                <th class="hidden xl:table-cell">Цель</th>
                                <th>Статус</th>
                                <th class="relative text-right"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody class="max-sm:block">
                            @foreach ($requests as $item)
                                @php $isPending = $item->status === \App\Enums\DatabaseAccessStatus::Pending; @endphp
                                <tr @class(['dba-row', 'dba-row-pending' => $isPending, 'max-sm:grid max-sm:grid-cols-[minmax(0,1fr)_auto] max-sm:items-start max-sm:gap-x-3 max-sm:gap-y-3 max-sm:border-b max-sm:border-line max-sm:px-4 max-sm:py-4'])>
                                    <td class="max-sm:col-span-2 max-sm:!border-0 max-sm:!p-0">
                                        <div class="flex min-w-0 max-w-[9.5rem] items-center gap-3 max-sm:max-w-none xl:max-w-[14rem]">
                                            <x-page.avatar :name="$item->requester?->name" />
                                            <div class="min-w-0">
                                                <p class="truncate font-semibold text-graphite-950">{{ $item->requester?->name ?? 'Пользователь удалён' }}</p>
                                                @if ($item->requester?->email)
                                                    <p class="hidden truncate text-xs text-graphite-600 max-sm:block xl:block">{{ $item->requester->email }}</p>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                    <td class="max-sm:col-span-2 max-sm:!border-0 max-sm:!p-0">
                                        <x-page.dbaccess-target :request="$item" />
                                    </td>
                                    <td class="hidden max-w-[16rem] xl:table-cell">
                                        <p class="line-clamp-2 text-graphite-700">{{ filled($item->purpose) ? $item->purpose : 'Цель не указана' }}</p>
                                    </td>
                                    <td class="whitespace-nowrap max-sm:col-start-1 max-sm:row-start-3 max-sm:!border-0 max-sm:!p-0">
                                        <x-page.dbaccess-status :status="$item->status" />
                                        <p class="mt-1.5 text-xs text-graphite-600" title="{{ $item->created_at?->companyTime()->format('d.m.Y H:i') }}">{{ $item->created_at?->locale('ru')->diffForHumans() }}</p>
                                    </td>
                                    <td class="max-sm:col-start-2 max-sm:row-start-3 max-sm:!border-0 max-sm:!p-0">
                                        <div class="flex items-center justify-end gap-3">
                                            <a href="{{ route('db-access.show', $item) }}" @class(['btn-sm', 'btn-soft' => $isPending, 'btn-secondary' => ! $isPending])>
                                                {{ $isPending ? 'Рассмотреть' : 'Открыть' }}
                                                <span class="sr-only"> запрос на базу {{ $item->database }}</span>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($requests->hasPages())
                    <div class="border-t border-line px-5 py-4">
                        <x-page.pagination :paginator="$requests->withQueryString()" />
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-app-layout>
