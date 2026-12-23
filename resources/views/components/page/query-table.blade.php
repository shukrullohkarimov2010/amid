@props(['queries', 'emptyTitle' => 'Запросов ещё не было', 'emptyText' => 'История появится после первого сообщения в чате.'])

{{--
    Таблица «Последние обращения»: вопрос, автор, источник ответа, время и дата. Строки — из коллекции QueryLog
    (query, source, execution_time_ms, created_at, user); ничего не досчитывается. На узком экране строки складываются в карточки.
--}}
@if ($queries->isEmpty())
    <x-page.empty icon="chat" :title="$emptyTitle" :text="$emptyText">
        <a href="{{ route('chat') }}" class="btn-primary">Задать вопрос</a>
    </x-page.empty>
@else
    <div class="overflow-x-auto">
        <table class="qt">
            <thead>
                <tr>
                    <th scope="col">Вопрос</th>
                    <th scope="col">Сотрудник</th>
                    <th scope="col">Источник</th>
                    <th scope="col">Время ответа</th>
                    <th scope="col">Дата</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($queries as $query)
                    @php
                        $author = $query->user?->name;
                        $tone = $author === null ? 0 : crc32($author) % 4;
                        $badge = \App\Support\QuerySources::badge($query->source);
                    @endphp
                    <tr>
                        <td class="qt-q" title="{{ $query->query }}">{{ $query->query }}</td>
                        <td>
                            @if ($author !== null)
                                <span class="qt-user"><span class="qt-avatar qt-avatar--{{ $tone }}" aria-hidden="true">{{ mb_strtoupper(mb_substr($author, 0, 1)) }}</span>{{ $author }}</span>
                            @else
                                <span class="text-graphite-500">—</span>
                            @endif
                        </td>
                        <td><span class="qt-badge {{ $badge !== '' ? 'qt-badge--'.$badge : '' }}">{{ \App\Support\QuerySources::label($query->source) }}</span></td>
                        <td class="qt-num">{{ $query->execution_time_ms === null ? '—' : number_format($query->execution_time_ms / 1000, 1, ',', ' ').' с' }}</td>
                        <td class="qt-num"><time datetime="{{ $query->created_at?->toDateTimeString() }}">{{ $query->created_at?->companyTime()->translatedFormat('j M, H:i') }}</time></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
