@props(['grantUrl' => null, 'readPasswordField' => null])

{{--
    «Нет прав на базу»: помощь администратору, когда проверка базы ответила отказом в правах.
    Блок невидим, пока проверка не пришлёт событие dba-grant-needed (ответ с needs_grant и grant).
    Проверка живёт в другом месте страницы (панель решения или «1С»), поэтому связь — события окна:
      dba-grant-needed (detail = grant), dba-grant-clear (новая проверка), dba-grant-done (права выданы — перепроверить).
    $grantUrl — маршрут выдачи прав (db-access.grant или one-c.grant). Без него остаётся только SQL.
    В блоке нет полей формы: окно выдачи прав переносится в body, чтобы не оказаться внутри чужой формы.
--}}
<div {{ $attributes->class(['dba-grant']) }}
    x-data="dbaGrantHelp({ grantUrl: @js($grantUrl), readPasswordField: @js($readPasswordField) })"
    x-on:dba-grant-needed.window="onNeeded($event.detail)"
    x-on:dba-grant-clear.window="clear()"
>
    <div aria-live="polite" aria-atomic="true" class="space-y-3">
        <template x-if="grant">
            <section class="dba-grant-card" aria-labelledby="dba-grant-title">
                <div class="flex items-start gap-3">
                    <span class="dba-grant-icon"><x-page.icon name="lock" class="h-5 w-5" /></span>
                    <div class="min-w-0 flex-1">
                        <h3 id="dba-grant-title" class="text-sm font-bold text-amber-950">Нет прав на базу</h3>
                        <p class="mt-1 text-sm leading-6 text-amber-950/85">
                            Учётная запись <code class="dba-mono font-semibold" x-text="grant.username"></code>
                            не может читать базу <code class="dba-mono font-semibold" x-text="grant.database"></code>.
                            Администратор СУБД может выдать ей право только на чтение (SELECT).
                        </p>

                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button type="button" class="btn-secondary btn-sm max-w-full !whitespace-normal !py-1.5 text-left" :aria-expanded="showSql ? 'true' : 'false'" aria-controls="dba-grant-sql" x-on:click="showSql = !showSql">
                                <x-page.icon name="terminal" class="h-4 w-4" />
                                <span x-text="showSql ? 'Скрыть SQL' : 'Показать SQL для выдачи прав'">Показать SQL для выдачи прав</span>
                            </button>
                            <button type="button" class="btn-soft btn-sm max-w-full !whitespace-normal !py-1.5 text-left" x-show="canExecute" x-cloak x-on:click="openModal()">
                                <x-page.icon name="key" class="h-4 w-4" /> Выдать права здесь
                            </button>
                        </div>

                        <div id="dba-grant-sql" class="mt-3" x-show="showSql" x-cloak>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs font-medium text-graphite-700">Выполните от имени администратора СУБД:</p>
                                <button type="button" class="btn-secondary btn-sm" x-on:click="copySql()">
                                    <x-page.icon name="file" class="h-4 w-4" />
                                    <span x-text="copied ? 'Скопировано' : 'Копировать'">Копировать</span>
                                </button>
                            </div>
                            <pre class="dba-code mt-2" tabindex="0" aria-label="SQL для выдачи прав" x-text="grant.sql"></pre>

                            <div class="mt-3" x-show="createSql !== ''" x-cloak>
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-xs font-medium text-graphite-700">Такой учётной записи на сервере нет. Сначала создайте её (замените пароль-заглушку):</p>
                                    <button type="button" class="btn-secondary btn-sm" x-on:click="copySql('create')">
                                        <x-page.icon name="file" class="h-4 w-4" /> Копировать
                                    </button>
                                </div>
                                <pre class="dba-code mt-2" tabindex="0" aria-label="SQL для создания учётной записи" x-text="createSql"></pre>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </template>

        <template x-if="granted">
            <div class="dba-result dba-result-ok">
                <div class="flex items-start gap-2.5">
                    <x-page.icon name="check-circle" class="mt-0.5 h-5 w-5 flex-none" />
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold" x-text="granted.message"></p>
                        <p class="mt-1 text-sm" x-show="granted.probe">
                            Проверка подключения: <span x-text="granted.probe ? granted.probe.message : ''"></span>
                        </p>
                        <p class="mt-2 text-xs" x-show="granted.executed">Выполнено:</p>
                        <pre class="dba-code mt-1" x-show="granted.executed" x-text="granted.executed"></pre>
                    </div>
                </div>
            </div>
        </template>
    </div>

    <template x-teleport="body">
        <x-page.dbaccess-grant-modal />
    </template>
</div>
