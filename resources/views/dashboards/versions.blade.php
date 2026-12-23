<x-app-layout>
    {{--
        История версий дашборда. Данные: $dashboard, $versions (от новых к старым, с автором), $canRestore.
        Старая версия не правится: «Восстановить» дописывает историю — состав выбранной версии становится новой версией.
    --}}
    <x-slot name="header">
        <x-page.header eyebrow="Дашборд" :title="'История: '.$dashboard->title" description="Каждое изменение состава виджетов — новая версия. Старые остаются, их можно открыть и вернуть.">
            <a href="{{ route('dashboards.show', $dashboard) }}" class="btn-secondary btn-sm"><x-page.icon name="arrow-left" class="h-4 w-4" /> К дашборду</a>
        </x-page.header>
    </x-slot>

    <div class="g-page space-y-5">
        <section class="table-wrap" aria-label="Версии дашборда">
            <div class="table-scroll">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Версия</th>
                            <th>Когда</th>
                            <th class="hidden md:table-cell">Кто</th>
                            <th>Что изменилось</th>
                            <th>Виджетов</th>
                            <th class="relative text-right"><span class="sr-only">Действия</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($versions as $version)
                            <tr>
                                <td class="whitespace-nowrap font-semibold tabular-nums">№ {{ $version->number }} @if ($loop->first)<span class="badge-success ml-1">текущая</span>@endif</td>
                                <td class="whitespace-nowrap tabular-nums text-graphite-600">{{ $version->created_at?->companyTime()->format('d.m.Y H:i') }}</td>
                                <td class="hidden md:table-cell">{{ $version->author?->name ?? '—' }}</td>
                                <td>{{ $version->note ?: '—' }}</td>
                                <td class="tabular-nums">{{ count((array) $version->widgets) }}</td>
                                <td>
                                    <div class="flex items-center justify-end gap-2">
                                        <a href="{{ route('dashboards.show', ['dashboard' => $dashboard, 'version' => $version->number]) }}" class="btn-secondary btn-sm">Открыть</a>
                                        @if ($canRestore && ! $loop->first)
                                            <form method="POST" action="{{ route('dashboards.versions.restore', [$dashboard, $version->number]) }}">
                                                @csrf
                                                <button type="submit" class="btn-soft btn-sm"><x-page.icon name="refresh" class="h-4 w-4" /> Восстановить</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-app-layout>
