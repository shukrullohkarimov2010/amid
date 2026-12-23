<x-app-layout>
    {{--
        Запрос на подключение базы: детали, история решения и действия.
        Данные: $requestModel, $currentConnection (только admin), $canAnswer, $canCancel, $canRevoke, $drivers.
        Пароль в запросе не хранится: логин и пароль только на чтение вводит администратор в панели решения.
    --}}
    @php
        $isAdmin = auth()->user()->hasRole('admin');
        $status = $requestModel->status;
        $driverNames = $drivers + ['mysql' => 'MySQL', 'pgsql' => 'PostgreSQL', 'sqlsrv' => 'Microsoft SQL Server'];
        $driverLabel = $driverNames[$requestModel->db_driver] ?? $requestModel->db_driver;
        $isApproved = $status === \App\Enums\DatabaseAccessStatus::Approved;
        $decisionTitle = match ($status) {
            \App\Enums\DatabaseAccessStatus::Approved => 'Запрос одобрен, база подключена',
            \App\Enums\DatabaseAccessStatus::Rejected => 'Запрос отклонён',
            \App\Enums\DatabaseAccessStatus::Cancelled => 'Запрос отменён автором',
            \App\Enums\DatabaseAccessStatus::Revoked => 'Подключение отозвано',
            \App\Enums\DatabaseAccessStatus::Expired => 'Срок запроса истёк',
            default => null,
        };
        $backRoute = $isAdmin ? route('db-access.inbox') : route('db-access.index');
        $backLabel = $isAdmin ? 'Входящие' : 'Мои запросы';
    @endphp

    <x-slot name="header">
        <x-page.header
            eyebrow="Запрос на подключение базы"
            :title="'База «'.$requestModel->database.'»'"
            :description="'Сервер '.$requestModel->host.':'.$requestModel->port.' · '.$driverLabel"
        >
            <x-page.dbaccess-status :status="$status" class="!px-3 !py-1.5 !text-sm" />
            <a href="{{ $backRoute }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> {{ $backLabel }}
            </a>
        </x-page.header>
    </x-slot>

    <div class="g-page dba-page space-y-5">
        <x-page.dbaccess-flash />

        {{-- Следующий шаг после согласования: данные не загружаются сами. --}}
        @if ($isApproved)
            <section class="dba-next" aria-labelledby="dba-next-title">
                <span class="dba-next-icon"><x-page.icon name="check-circle" class="h-6 w-6" /></span>
                <div class="min-w-0 flex-1">
                    <h2 id="dba-next-title" class="text-base font-bold text-graphite-950">Следующий шаг: загрузите данные на странице «1С»</h2>
                    <p class="mt-1 text-sm leading-6 text-graphite-700">
                        База подключена, но данные из неё автоматически не загружаются.
                        @can('manage-one-c')
                            Откройте страницу «1С» и запустите загрузку.
                        @else
                            Загрузку запустит администратор на странице «1С».
                        @endcan
                    </p>
                </div>
                @can('manage-one-c')
                    <a href="{{ route('one-c.index') }}" class="btn-primary flex-none">
                        Перейти на страницу «1С» <x-page.icon name="arrow-right" class="h-4 w-4" />
                    </a>
                @endcan
            </section>
        @endif

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                {{-- Что запрошено --}}
                <section class="card" aria-labelledby="dba-details-title">
                    <div class="flex items-center gap-4 border-b border-line px-5 py-5 sm:px-6">
                        <x-page.avatar :name="$requestModel->requester?->name" size="lg" />
                        <div class="min-w-0">
                            <p class="eyebrow">Автор запроса</p>
                            <h2 id="dba-details-title" class="mt-0.5 truncate text-lg font-bold text-graphite-950">{{ $requestModel->requester?->name ?? 'Пользователь удалён' }}</h2>
                            @if ($requestModel->requester?->email)
                                <p class="truncate text-sm text-graphite-600">{{ $requestModel->requester->email }}</p>
                            @endif
                        </div>
                    </div>

                    <dl class="divide-y divide-line">
                        <div class="dba-dl-row">
                            <dt>Тип СУБД</dt>
                            <dd>{{ $driverLabel }}</dd>
                        </div>
                        <div class="dba-dl-row">
                            <dt>Сервер</dt>
                            <dd class="dba-mono break-all">{{ $requestModel->host }}:{{ $requestModel->port }}</dd>
                        </div>
                        <div class="dba-dl-row">
                            <dt>Имя базы</dt>
                            <dd class="dba-mono break-all">{{ $requestModel->database }}</dd>
                        </div>
                        <div class="dba-dl-row">
                            <dt>Цель подключения</dt>
                            <dd class="whitespace-pre-line break-words">{{ filled($requestModel->purpose) ? $requestModel->purpose : 'Цель не указана' }}</dd>
                        </div>
                        <div class="dba-dl-row">
                            <dt>Отправлен</dt>
                            <dd class="tabular-nums">{{ $requestModel->created_at?->companyTime()->format('d.m.Y в H:i') }}</dd>
                        </div>
                        @if ($requestModel->expires_at && $status === \App\Enums\DatabaseAccessStatus::Pending)
                            <div class="dba-dl-row">
                                <dt>Ждёт решения до</dt>
                                <dd class="tabular-nums">{{ $requestModel->expires_at->companyTime()->format('d.m.Y в H:i') }}</dd>
                            </div>
                        @endif
                    </dl>
                </section>

                {{-- Панель решения: только админ и только пока запрос ждёт ответа. --}}
                @if ($canAnswer)
                    <x-page.dbaccess-decision :request="$requestModel" :current-connection="$currentConnection" :drivers="$drivers" :connection-warnings="$connectionWarnings ?? []" />
                @endif
            </div>

            <aside class="space-y-6">
                {{-- История решения --}}
                <section class="card p-5 sm:p-6" aria-labelledby="dba-history-title">
                    <h2 id="dba-history-title" class="card-title">История</h2>
                    <ol class="dba-timeline mt-4">
                        <li>
                            <span class="dba-timeline-dot" aria-hidden="true"></span>
                            <p class="text-sm font-semibold text-graphite-900">Запрос отправлен</p>
                            <p class="text-xs text-graphite-600">{{ $requestModel->requester?->name ?? 'Пользователь удалён' }}, <span class="tabular-nums">{{ $requestModel->created_at?->companyTime()->format('d.m.Y H:i') }}</span></p>
                        </li>

                        @if ($requestModel->decided_at && $decisionTitle)
                            <li>
                                <span @class(['dba-timeline-dot', 'dba-timeline-dot-ok' => $isApproved, 'dba-timeline-dot-bad' => $status === \App\Enums\DatabaseAccessStatus::Rejected]) aria-hidden="true"></span>
                                <p class="text-sm font-semibold text-graphite-900">{{ $decisionTitle }}</p>
                                <p class="text-xs text-graphite-600">
                                    @if ($requestModel->decider && $status !== \App\Enums\DatabaseAccessStatus::Cancelled)
                                        {{ $requestModel->decider->name }},
                                    @endif
                                    <span class="tabular-nums">{{ $requestModel->decided_at->companyTime()->format('d.m.Y H:i') }}</span>
                                </p>
                                @if (filled($requestModel->decision_comment))
                                    <blockquote class="dba-quote">{{ $requestModel->decision_comment }}</blockquote>
                                @endif
                            </li>
                        @elseif ($status === \App\Enums\DatabaseAccessStatus::Pending)
                            <li>
                                <span class="dba-timeline-dot dba-timeline-dot-wait" aria-hidden="true"></span>
                                <p class="text-sm font-semibold text-graphite-900">Ждёт решения администратора</p>
                                <p class="text-xs text-graphite-600">Прошло {{ $requestModel->created_at?->locale('ru')->diffForHumans(null, true) }}</p>
                            </li>
                        @endif
                    </ol>

                    @if ($status === \App\Enums\DatabaseAccessStatus::Pending && ! $isAdmin)
                        <p class="mt-5 text-sm leading-6 text-graphite-600">Ответ придёт в платформу: у пункта меню «Подключение базы» появится значок.</p>
                    @endif
                </section>

                {{-- Действия, которые меняют состояние запроса или подключения --}}
                @if ($canCancel || $canRevoke)
                    <section class="card p-5 sm:p-6" aria-labelledby="dba-actions-title">
                        <h2 id="dba-actions-title" class="card-title">Действия</h2>
                        <div class="mt-4 space-y-3">
                            @if ($canCancel)
                                <p class="text-sm leading-6 text-graphite-600">Передумали или ошиблись в данных? Отмените запрос и отправьте новый.</p>
                                <button type="button" class="btn-secondary w-full" x-data x-on:click="$dispatch('open-modal', 'dba-cancel')">Отменить запрос</button>
                            @endif
                            @if ($canRevoke)
                                <p class="text-sm leading-6 text-graphite-600">Подключение можно отозвать в любой момент: платформа перестанет использовать эту базу.</p>
                                <button type="button" class="btn-secondary dba-btn-reject w-full" x-data x-on:click="$dispatch('open-modal', 'dba-revoke')">Отозвать подключение</button>
                            @endif
                        </div>
                    </section>
                @endif
            </aside>
        </div>
    </div>

    @if ($canAnswer)
        <x-page.dbaccess-reject-modal :request="$requestModel" />
    @endif

    @if ($canCancel)
        <x-page.dbaccess-confirm-modal
            name="dba-cancel"
            :action="route('db-access.cancel', $requestModel)"
            title="Отменить запрос?"
            text="Администратор больше не увидит его среди ожидающих. Позже вы сможете отправить новый запрос."
            confirm="Отменить запрос"
            :danger="false"
        />
    @endif

    @if ($canRevoke)
        <x-page.dbaccess-confirm-modal
            name="dba-revoke"
            :action="route('db-access.revoke', $requestModel)"
            title="Отозвать подключение?"
            text="Статус запроса станет «Отозвано», а платформа перестанет подключаться к этой базе. Чтобы вернуть доступ, потребуется новый запрос."
            confirm="Отозвать подключение"
        />
    @endif
</x-app-layout>
