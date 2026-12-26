<?php

use App\Services\Analytics\MartRefresher;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes (Расписание задач)
|--------------------------------------------------------------------------
|
| ТЗ v2.1 — Раздел 6.3: Ночная выгрузка 1С → ClickHouse
|
*/

// Ежедневная ночная выгрузка из 1С в ClickHouse в 03:00
Schedule::command('etl:1c-to-clickhouse')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/etl-1c.log'));

// Данные «почти в реальном времени»: каждые пять минут подтягиваются свежие
// продажи, остатки и номенклатура подключённой базы. Полная перезагрузка
// ниже и кнопка «Загрузить данные» остаются: они заменяют витрину целиком.
// Обновление само пропускается, если идёт полная загрузка или витрина
// выгружена из другой базы, и записывает причину в журнал.
Schedule::command('mart:refresh')
    ->everyFiveMinutes()
    ->when(fn (): bool => (bool) config('one-c.auto_refresh', true))
    ->withoutOverlapping(10)
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/mart-refresh.log'));

// Сохраняем историю чеков, перечитываем последние дни и весь пропущенный период.
Schedule::command('mart:sync --preserve-history')
    ->timezone((string) config('one-c.sqlserver.timezone', 'Asia/Dushanbe'))
    ->dailyAt((string) config('one-c.sqlserver.full_load_at', '02:00'))
    ->when(fn (): bool => (bool) config('one-c.auto_refresh', true) && MartRefresher::connectedToSqlServer())
    ->withoutOverlapping(240)
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/mart-sync.log'));

// Закупки, списания, перемещения и остальные документы 1С. Выключено, пока не задано время MART_SQLSERVER_DOCUMENTS_AT.
$documentsAt = trim((string) config('one-c.sqlserver.documents_at', ''));

if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $documentsAt) === 1) {
    foreach (['etl:sqlserver-extras', 'etl:sqlserver-supply'] as $documents) {
        Schedule::command($documents.' --preserve-history')
            ->timezone((string) config('one-c.sqlserver.timezone', 'Asia/Dushanbe'))
            ->dailyAt($documentsAt)
            ->when(fn (): bool => (bool) config('one-c.auto_refresh', true) && MartRefresher::connectedToSqlServer())
            ->withoutOverlapping(480)
            ->sendOutputTo(storage_path('logs/'.str_replace(':', '-', $documents).'.log'));
    }
}

// Еженедельная полная перезагрузка данных в воскресенье в 04:00
Schedule::command('etl:1c-to-clickhouse --full')
    ->weeklyOn(0, '04:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/etl-1c-full.log'));

/*
|--------------------------------------------------------------------------
| Наблюдение за контуром
|--------------------------------------------------------------------------
|
| Проверки идут ПОСЛЕ ночной выгрузки и в таком порядке: сначала готовность
| контура, потом работоспособность инструментов. Порядок существенный —
| упавшая витрина делает второй отчёт бессмысленным, и читать его пришлось бы
| зря.
|
| Журналы перезаписываются (не дописываются) намеренно: нужен ответ на
| вопрос «что сейчас», а история отказов лежит в laravel.log. Растущий
| без предела файл отчёта никто не читает.
|
| Приёмка ответов (agent:evaluate) сюда не ставится: она занимает языковую
| модель на десять минут, и запускать её ночью на боевой установке значило бы
| отнимать модель у тех, кто работает. Её место — в проверке перед выкладкой.
*/
Schedule::command('analytics:preflight')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/preflight.log'));

// Загруженные таблицы живут ограниченное время (uploads.ttl_days), а разбор,
// за которым давно никто не стоит, помечается неудачным.
Schedule::command('uploads:purge')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Запросы на подключение базы без ответа за 14 дней помечаются истёкшими.
// Страницы и значок и без этого не считают просроченное живым.
Schedule::command('db-access:expire')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('analytics:tools-selftest')
    ->dailyAt('05:10')
    ->withoutOverlapping()
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/tools-selftest.log'));

/*
|--------------------------------------------------------------------------
| Оповещения и отчёты по расписанию
|--------------------------------------------------------------------------
|
| Обе команды идемпотентны: правило или отчёт выполняется, только если после последнего
| выполнения наступило новое место расписания, поэтому частый запуск безопасен. Расчёт идёт
| по правам владельца; сбой источника даёт «не проверено», а не «ок» и не нули.
| Правило, которое не удалось проверить, перепроверяется через 15 минут.
|
| Отчёт запускается каждые пять минут: время в отчёте любое (например, 00:14), и раз в час он пришёл бы
| до 46 минут позже заданного. Отчёт, который не удалось построить, пробуется заново не чаще раза в час.
*/
Schedule::command('alerts:run')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/alerts-run.log'));

Schedule::command('reports:run')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->sendOutputTo(storage_path('logs/reports-run.log'));
