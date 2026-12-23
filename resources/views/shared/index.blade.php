<x-app-layout>
    {{--
        Переданные диалоги (все роли). Данные: $received (переданные мне, не отозванные) и $sent (переданные мной).
        Скрипт внизу отзывает передачу по data-revoke — атрибут и обработчик не менять.
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Переписка"
            title="Переданные диалоги"
            description="Снимок переписки на момент передачи — с теми же графиками и показателями, которые видел отправитель. Числа в нём не пересчитываются."
        >
            <a href="{{ route('chat') }}" class="btn-secondary">
                <x-page.icon name="chat" class="h-4 w-4" /> Открыть чат
            </a>
        </x-page.header>
    </x-slot>

    <div class="grid gap-6 xl:grid-cols-2">
        <x-page.section eyebrow="Входящие" title="Переданные мне" flush>
            <x-slot name="actions">
                <span class="badge-neutral tabular-nums">{{ count($received) }}</span>
            </x-slot>

            @forelse ($received as $export)
                @if ($loop->first)
                    <ul class="divide-y divide-line border-t border-line">
                @endif
                <li>
                    <a href="{{ route('shared.show', $export) }}" class="group flex items-center gap-3.5 px-5 py-4 transition-colors duration-150 hover:bg-brand-50/70 sm:px-6">
                        <x-page.avatar :name="$export->sender?->name ?? '?'" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-graphite-950 group-hover:text-brand-800">{{ $export->title }}</p>
                            <p class="mt-1 text-xs leading-5 text-graphite-600">
                                От {{ $export->sender?->name ?? 'неизвестного пользователя' }}
                                @if ($export->sender_role)
                                    <span class="text-graphite-400">·</span> {{ \App\Enums\WorkspaceRole::titlesFor($export->sender_role) }}
                                @endif
                                <span class="text-graphite-400">·</span>
                                <time class="tabular-nums" datetime="{{ $export->created_at?->toDateTimeString() }}">{{ $export->created_at?->companyTime()->format('d.m.Y H:i') }}</time>
                            </p>
                        </div>
                        <span class="flex flex-none flex-col items-end gap-1.5 text-xs text-graphite-600">
                            <span class="tabular-nums">{{ count($export->messages()) }} сообщ.</span>
                            {{-- Непрочитанное помечается и у получателя: иначе
                                 в списке из десятка передач непонятно, что новое. --}}
                            @unless ($export->isRead())
                                <span class="badge-brand">новое</span>
                            @endunless
                        </span>
                    </a>
                </li>
                @if ($loop->last)
                    </ul>
                @endif
            @empty
                <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                    <x-page.empty icon="inbox" title="Вам пока ничего не передавали" text="Когда коллега передаст диалог, он появится здесь." />
                </div>
            @endforelse
        </x-page.section>

        <x-page.section eyebrow="Исходящие" title="Переданные мной" flush>
            <x-slot name="actions">
                <span class="badge-neutral tabular-nums">{{ count($sent) }}</span>
            </x-slot>

            @forelse ($sent as $export)
                @if ($loop->first)
                    <ul class="divide-y divide-line border-t border-line">
                @endif
                <li class="flex items-start gap-3.5 px-5 py-4 sm:px-6">
                    <div class="min-w-0 flex-1">
                        <a href="{{ route('shared.show', $export) }}" class="block truncate text-sm font-semibold text-graphite-950 hover:text-brand-800">
                            {{ $export->title }}
                        </a>
                        <p class="mt-1 text-xs leading-5 text-graphite-600">
                            Кому: {{ $export->recipient?->name ?? 'удалённому пользователю' }}
                            @if ($export->recipient_role)
                                <span class="text-graphite-400">·</span> {{ \App\Enums\WorkspaceRole::titlesFor($export->recipient_role) }}
                            @endif
                            <span class="text-graphite-400">·</span>
                            отправлено <time class="tabular-nums" datetime="{{ $export->created_at?->toDateTimeString() }}">{{ $export->created_at?->companyTime()->format('d.m.Y H:i') }}</time>
                            @if ($export->isRevoked())
                                <span class="badge-neutral ml-1.5">отозвано</span>
                            @endif
                        </p>

                        {{--
                            Отправлено и прочитано — разные вещи, и стоят они
                            отдельными строками. Пока статуса не было, отправитель
                            не мог отличить «дошло» от «лежит непрочитанным»
                            и либо напоминал лишний раз, либо ждал молча.
                        --}}
                        <p class="mt-2 text-xs">
                            @if ($export->isRead())
                                <span class="inline-flex items-center gap-1.5 font-semibold text-brand-700">
                                    <x-page.icon name="check-circle" class="h-4 w-4" />
                                    Открыт получателем {{ $export->read_at?->companyTime()->format('d.m.Y в H:i') }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 font-medium text-graphite-600">
                                    <x-page.icon name="clock" class="h-4 w-4" />
                                    Ещё не открыт получателем
                                </span>
                            @endif
                        </p>
                    </div>

                    @unless ($export->isRevoked())
                        <button type="button"
                                class="btn-secondary btn-sm flex-none hover:!border-rose-300 hover:!bg-rose-50 hover:!text-rose-700"
                                data-revoke="{{ route('shared.revoke', $export) }}">
                            Отозвать
                        </button>
                    @endunless
                </li>
                @if ($loop->last)
                    </ul>
                @endif
            @empty
                <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                    <x-page.empty icon="share" title="Вы пока никому не передавали диалоги" text="Передать диалог можно из чата." />
                </div>
            @endforelse
        </x-page.section>
    </div>

    <script>
        // Отзыв закрывает доступ получателю, но снимок остаётся: журнал
        // обязан помнить, что передача была.
        document.querySelectorAll('[data-revoke]').forEach((button) => {
            button.addEventListener('click', async () => {
                if (! confirm('Отозвать передачу? Получатель потеряет доступ к диалогу.')) {
                    return;
                }

                button.disabled = true;

                const response = await fetch(button.dataset.revoke, {
                    method: 'DELETE',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                        'Accept': 'application/json',
                    },
                });

                if (response.ok) {
                    window.location.reload();
                } else {
                    button.disabled = false;
                    alert('Не удалось отозвать передачу.');
                }
            });
        });
    </script>
</x-app-layout>
