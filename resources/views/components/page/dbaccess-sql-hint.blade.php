@props(['request'])

{{--
    Готовый SQL для учётной записи только на чтение. Имя базы берётся из запроса,
    логин и пароль-заглушку администратор заменит сам. Кнопка копирует выбранный вариант.
--}}
@php
    $db = (string) $request->database;
    $safe = fn (string $value): string => preg_replace('/[^\w\-. ]/u', '', $value) ?? '';
    $dbName = $safe($db);
    $initial = in_array($request->db_driver, ['mysql', 'pgsql', 'sqlsrv'], true) ? $request->db_driver : 'mysql';
    $variants = [
        'mysql' => 'MySQL',
        'pgsql' => 'PostgreSQL',
        'sqlsrv' => 'MS SQL Server',
    ];
@endphp
<details class="dba-hint group" x-data="dbaSqlHint({ driver: @js($initial) })">
    <summary class="dba-hint-summary">
        <span class="flex min-w-0 items-center gap-2.5">
            <x-page.icon name="terminal" class="h-[18px] w-[18px] flex-none text-brand-700" />
            <span class="min-w-0">
                <span class="block text-sm font-semibold text-graphite-900">Нет учётной записи только на чтение?</span>
                <span class="block text-xs font-normal text-graphite-600">Готовый SQL для создания пользователя</span>
            </span>
        </span>
        <svg class="h-4 w-4 flex-none text-graphite-500 transition-transform duration-150 group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
    </summary>

    <div class="border-t border-line px-4 pb-4 pt-3.5 sm:px-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="dba-seg" role="group" aria-label="Тип СУБД">
                @foreach ($variants as $key => $name)
                    <button type="button" class="dba-seg-btn" :aria-pressed="driver === '{{ $key }}' ? 'true' : 'false'" @click="driver = '{{ $key }}'">{{ $name }}</button>
                @endforeach
            </div>
            <button type="button" class="btn-secondary btn-sm" @click="copy()">
                <x-page.icon name="file" class="h-4 w-4" />
                <span x-text="copied ? 'Скопировано' : 'Копировать'">Копировать</span>
            </button>
        </div>

        <div class="mt-3">
            <pre x-ref="mysql" x-show="driver === 'mysql'" class="dba-code">CREATE USER 'amid_reader'@'%' IDENTIFIED BY 'ЗАМЕНИТЕ_НА_НАДЁЖНЫЙ_ПАРОЛЬ';
GRANT SELECT ON `{{ $dbName }}`.* TO 'amid_reader'@'%';
FLUSH PRIVILEGES;</pre>
            <pre x-ref="pgsql" x-show="driver === 'pgsql'" x-cloak class="dba-code">CREATE ROLE amid_reader LOGIN PASSWORD 'ЗАМЕНИТЕ_НА_НАДЁЖНЫЙ_ПАРОЛЬ';
GRANT CONNECT ON DATABASE "{{ $dbName }}" TO amid_reader;
-- дальше подключитесь к базе "{{ $dbName }}" и выполните:
GRANT USAGE ON SCHEMA public TO amid_reader;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO amid_reader;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT ON TABLES TO amid_reader;</pre>
            <pre x-ref="sqlsrv" x-show="driver === 'sqlsrv'" x-cloak class="dba-code">CREATE LOGIN amid_reader WITH PASSWORD = 'ЗАМЕНИТЕ_НА_НАДЁЖНЫЙ_ПАРОЛЬ';
USE [{{ $dbName }}];
CREATE USER amid_reader FOR LOGIN amid_reader;
ALTER ROLE db_datareader ADD MEMBER amid_reader;</pre>
        </div>
        <p class="field-hint">Замените пароль-заглушку на свой и выполните команды от имени администратора СУБД. Эта учётная запись получает только чтение.</p>
    </div>
</details>
