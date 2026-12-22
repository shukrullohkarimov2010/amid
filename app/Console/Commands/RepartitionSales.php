<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Data\ClickHouseService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Перевести таблицу продаж на подневные партиции, не потеряв данные.
 *
 * `ensureTables()` создаёт таблицы через CREATE TABLE IF NOT EXISTS,
 * поэтому на установке, где витрина уже наполнена, схема сама не изменится:
 * новые установки получат партиции, а старая продолжит работать без них —
 * и без повторяемости выгрузки.
 *
 * Партиции нужны не ради скорости, а ради неё: продажи заливаются
 * скользящим окном, и перезалить это окно можно только сбросом партиции.
 * Пока их нет, повторный прогон ETL добавляет тот же месяц ещё раз,
 * и выручка растёт с каждым запуском — молча, потому что числа честно
 * приходят из витрины и все проверки происхождения их пропускают.
 *
 * Перевод сделан переносом, а не правкой на месте: ClickHouse не умеет
 * менять ключ партиционирования у существующей таблицы. Прежняя таблица
 * остаётся под именем sales_before_<дата> — удалять её команда не берётся, это
 * решение человека, который сверит числа.
 */
final class RepartitionSales extends Command
{
    protected $signature = 'analytics:repartition-sales
        {--force : Не спрашивать подтверждения}';

    protected $description = 'Перевести analytics.sales на подневные партиции (данные сохраняются)';

    public function handle(ClickHouseService $clickHouse): int
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        try {
            // Через command(), а не readQuery(): рубеж read-only запрещает
            // ключевое слово SYSTEM, и обращение к служебной базе system.*
            // он отвергает вместе с командой SYSTEM. Ослаблять рубеж ради
            // одной справки нельзя — в этом проекте защита дважды
            // выключалась именно такими послаблениями. Команда и так
            // консольная и всё равно выполняет DDL, поэтому идёт тем же
            // путём, что и остальные её запросы.
            $current = $clickHouse->command(sprintf(
                "SELECT partition_key FROM system.tables WHERE database = '%s' AND name = 'sales'",
                $database,
            ));
        } catch (Throwable $e) {
            $this->error('Витрина недоступна: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($current === []) {
            $this->error("Таблицы {$database}.sales нет — сначала создайте её (ensureTables).");

            return self::FAILURE;
        }

        // Проверяется гранулярность, а не сам факт партиционирования.
        //
        // Прежняя проверка спрашивала «есть ли ключ» и на месячной таблице
        // отвечала «делать нечего» — то есть отказывалась переводить её
        // на дни ровно там, где это и нужно. Вопрос не в наличии партиций,
        // а в их размере: перезаливается партиция целиком, и месяц стоит
        // тридцати дней выгрузки из 1С ради одного.
        $key = trim((string) ($current[0]['partition_key'] ?? ''));

        if (str_contains($key, 'toYYYYMMDD')) {
            $this->info('Таблица уже разложена по дням — делать нечего.');

            return self::SUCCESS;
        }

        $rows = (int) ($clickHouse->command("SELECT count() AS n FROM {$database}.sales")[0]['n'] ?? 0);

        $this->warn("Будет перенесено строк: {$rows}.");
        $this->line($key === ''
            ? 'Сейчас партиций нет вовсе.'
            : "Сейчас ключ партиционирования: {$key}.");
        $this->line('Прежняя таблица останется под именем sales_before_<дата> — сверьте числа и удалите её сами.');

        if (! $this->option('force') && ! $this->confirm('Продолжить?', false)) {
            return self::SUCCESS;
        }

        // Порядок шагов важен: новая таблица наполняется ДО переименования,
        // и до последнего шага чтение идёт из прежней. Оборвись команда
        // посередине — витрина останется рабочей, лишней окажется только
        // недозаполненная sales_new.
        $this->info('📦 Создаю партиционированную таблицу…');
        $clickHouse->command("DROP TABLE IF EXISTS {$database}.sales_new");
        $clickHouse->command("
            CREATE TABLE {$database}.sales_new (
                date Date,
                sku String,
                product_name String,
                category String,
                warehouse String,
                quantity Float64,
                revenue Float64,
                cost Float64,
                margin Float64,
                document_id String,
                line_id UInt64 DEFAULT 0,
                hour Nullable(UInt8)
            ) ENGINE = MergeTree()
            -- День, а не месяц: размер партиции задаёт цену ночного
            -- прогона. С месячной приходилось тянуть из 1С весь месяц ради
            -- одного дня, потому что перезаливается партиция целиком.
            PARTITION BY toYYYYMMDD(date)
            ORDER BY (date, sku)
        ");

        // Переносится помесячно, а не одним запросом.
        //
        // Пять миллионов строк одной вставкой не проходят: запрос обрывается
        // по времени, и переносится ноль. Проверка это поймала и отменила
        // переименование — но сама перекладка при этом не делалась вовсе.
        // Помесячные шаги укладываются в тот же предел и на порядок большем
        // объёме.
        $this->info('📥 Переношу данные помесячно…');

        $bounds = $clickHouse->command(
            "SELECT toYYYYMM(min(date)) AS a, toYYYYMM(max(date)) AS b FROM {$database}.sales"
        )[0] ?? [];

        $month = \DateTimeImmutable::createFromFormat('Ymd', ((string) ($bounds['a'] ?? '')).'01');
        $last = \DateTimeImmutable::createFromFormat('Ymd', ((string) ($bounds['b'] ?? '')).'01');

        if ($month === false || $last === false) {
            $this->error('Не удалось определить границы дат — перенос отменён.');

            return self::FAILURE;
        }

        while ($month <= $last) {
            $stamp = $month->format('Ym');

            $clickHouse->command(
                'INSERT INTO '.$database.'.sales_new (date, sku, product_name, category, warehouse, quantity, revenue, cost, margin, document_id, line_id, hour) '
                    .'SELECT date, sku, product_name, category, warehouse, quantity, revenue, cost, margin, document_id, line_id, hour FROM '.$database.'.sales '
                    ."WHERE toYYYYMM(date) = {$stamp}"
            );

            $done = (int) ($clickHouse->command(
                "SELECT count() AS n FROM {$database}.sales_new"
            )[0]['n'] ?? 0);

            $this->output->write("\r  {$stamp}: перенесено {$done} из {$rows}   ");

            $month = $month->modify('+1 month');
        }

        $this->newLine();

        $moved = (int) ($clickHouse->command("SELECT count() AS n FROM {$database}.sales_new")[0]['n'] ?? 0);

        // Сверка до переименования. Расхождение означает, что перенос
        // неполон, и подменять рабочую таблицу неполной нельзя.
        if ($moved !== $rows) {
            $this->error("Перенесено {$moved} строк из {$rows} — переименование отменено.");
            $this->line("Незавершённая таблица осталась как {$database}.sales_new.");

            return self::FAILURE;
        }

        // Имя резерва с отметкой времени, а не «sales_old».
        //
        // Постоянное имя переживает только одну перекладку: со второй
        // переименование падает, потому что sales_old уже занят прошлым
        // резервом. Падает оно посередине — рабочая таблица уже подменена
        // либо ещё нет, и разбираться приходится вручную.
        $backup = 'sales_before_'.date('Ymd_His');

        $this->info('🔁 Меняю таблицы местами…');
        $clickHouse->command(
            "RENAME TABLE {$database}.sales TO {$database}.{$backup}, {$database}.sales_new TO {$database}.sales"
        );

        $this->info("✅ Готово: {$moved} строк, партиции по дням.");
        $this->line("Проверьте числа и удалите прежнюю таблицу: DROP TABLE {$database}.{$backup}");

        return self::SUCCESS;
    }
}
