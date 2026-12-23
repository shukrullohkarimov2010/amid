<x-app-layout>
    {{--
        Мои запросы на подключение базы (не-админ). Админ сюда не попадает: его перенаправляют во «Входящие».
        Данные: $requests — страница пагинатора с запросами автора, $canRequest — можно ли создать новый.
        Новый ответ — решение администратора (isAnswer), которое автор ещё не открывал (requester_seen_at пуст).
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Подключение базы"
            title="Мои запросы"
            description="Запросите подключение базы данных для аналитики. Решение принимает администратор, ответ появится здесь."
        >
            @if ($canRequest)
                <a href="{{ route('db-access.create') }}" class="btn-primary">
                    <x-page.icon name="plus" class="h-4 w-4" /> Новый запрос
                </a>
            @endif
        </x-page.header>
    </x-slot>

    <div class="g-page dba-page space-y-5">
        <x-page.dbaccess-flash />

        @unless ($canRequest)
            <x-page.alert type="info">Новый запрос сейчас создать нельзя. Если один из ваших запросов ещё ожидает решения, дождитесь ответа или отмените его.</x-page.alert>
        @endunless

        @if ($requests->isEmpty())
            <x-page.empty icon="plug" title="Запросов пока нет" text="Нужна база для аналитики? Отправьте запрос: администратор проверит доступ и подключит базу только на чтение.">
                @if ($canRequest)
                    <a href="{{ route('db-access.create') }}" class="btn-primary">
                        <x-page.icon name="plus" class="h-4 w-4" /> Запросить подключение
                    </a>
                @endif
            </x-page.empty>
        @else
            <section class="table-wrap dba-table-wrap" aria-label="Список моих запросов">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3.5">
                    <p class="text-sm text-graphite-600">Всего запросов: <span class="font-bold tabular-nums text-graphite-950">{{ $requests->total() }}</span></p>
                </div>

                <div class="table-scroll">
                    <table class="table max-sm:block">
                        <thead class="max-sm:hidden">
                            <tr>
                                <th>База</th>
                                <th class="hidden md:table-cell">Цель</th>
                                <th>Статус</th>
                                <th class="hidden xl:table-cell">Отправлен</th>
                                <th class="hidden xl:table-cell">Решение</th>
                                <th class="relative text-right"><span class="sr-only">Действия</span></th>
                            </tr>
                        </thead>
                        <tbody class="max-sm:block">
                            @foreach ($requests as $item)
                                @php
                                    $isNewAnswer = $item->requester_seen_at === null && $item->status->isAnswer();
                                @endphp
                                <tr @class(['dba-row', 'dba-row-new' => $isNewAnswer, 'max-sm:grid max-sm:grid-cols-[minmax(0,1fr)_auto] max-sm:items-start max-sm:gap-x-3 max-sm:gap-y-2 max-sm:border-b max-sm:border-line max-sm:px-4 max-sm:py-4'])>
                                    <td class="max-sm:col-span-2 max-sm:!border-0 max-sm:!p-0">
                                        <x-page.dbaccess-target :request="$item" />
                                    </td>
                                    <td class="hidden max-w-[16rem] md:table-cell">
                                        <p class="line-clamp-2 text-graphite-700">{{ filled($item->purpose) ? $item->purpose : 'Цель не указана' }}</p>
                                    </td>
                                    <td class="max-sm:col-start-1 max-sm:row-start-3 max-sm:!border-0 max-sm:!p-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <x-page.dbaccess-status :status="$item->status" />
                                            @if ($isNewAnswer)
                                                <span class="dba-new">Новый ответ</span>
                                            @endif
                                        </div>
                                        <p class="mt-1.5 text-xs tabular-nums text-graphite-600 xl:hidden">{{ ($item->decided_at ?? $item->created_at)?->companyTime()->format('d.m.Y H:i') }}</p>
                                    </td>
                                    <td class="hidden whitespace-nowrap text-graphite-600 xl:table-cell">
                                        <span class="tabular-nums">{{ $item->created_at?->companyTime()->format('d.m.Y H:i') }}</span>
                                    </td>
                                    <td class="hidden text-graphite-600 xl:table-cell">
                                        @if ($item->decided_at)
                                            <span class="block whitespace-nowrap tabular-nums">{{ $item->decided_at->companyTime()->format('d.m.Y H:i') }}</span>
                                            @if ($item->decider)
                                                <span class="block truncate text-xs">{{ $item->decider->name }}</span>
                                            @endif
                                        @elseif ($item->status === \App\Enums\DatabaseAccessStatus::Pending)
                                            <span class="text-graphite-500">Ждёт решения</span>
                                        @else
                                            <span class="text-graphite-500">—</span>
                                        @endif
                                    </td>
                                    <td class="max-sm:col-start-2 max-sm:row-start-3 max-sm:!border-0 max-sm:!p-0">
                                        <div class="flex items-center justify-end gap-3">
                                            <a href="{{ route('db-access.show', $item) }}" @class(['btn-sm', 'btn-soft' => $isNewAnswer, 'btn-secondary' => ! $isNewAnswer])>
                                                Открыть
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
                        <x-page.pagination :paginator="$requests" />
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-app-layout>
