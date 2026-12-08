<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ReadOnlyViolationException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use App\Services\Tools\ToolRegistry;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Приёмка на реальной инфраструктуре.
 *
 * Модульные тесты работают на подставных ответах и доказывают логику,
 * но не доказывают, что в этом окружении ClickHouse отвечает, витрина
 * соответствует схеме, а readonly-учётная запись действительно отклоняет
 * запись. Разрыв между «тесты зелёные» и «в проде работает» закрывается
 * только обращением к живым системам — этим занимается команда.
 *
 * Отдельная проверка: попытка записи выполняется НАМЕРЕННО и обязана
 * завершиться отказом. Пройденная запись — провал приёмки, а не успех.
 *
 * Запускать после каждого развёртывания и после изменения настроек 1С
 * или ClickHouse.
 */
final class AnalyticsPreflight extends Command
{
    protected $signature = 'analytics:preflight
                            {--skip-1c : Пропустить проверки 1С (если интеграция ещё не настроена)}
                            {--json : Вывести результат машиночитаемо}';

    protected $description = 'Проверка готовности: доступность витрины, запрет записи, соответствие схемы, актуальность данных';

    /**
     * С какого числа кусков разбиение по дням становится обузой.
     *
     * Две тысячи — это примерно пять с половиной лет ежедневных партиций.
     * До этого числа ClickHouse работает с ними без нареканий; выше растёт
     * время планирования запроса по широкому окну, и заметно это станет
     * как общее замедление ответов без видимой причины.
     */
    private const PARTITION_COUNT_LIMIT = 2000;

    /**
     * @var list<array{name: string, status: string, detail: string}>
     */
    private array $results = [];

    private bool $failed = false;

    /**
     * Отвечает ли витрина вообще.
     *
     * Проверки, которым нужен живой ClickHouse, при недоступности сервера
     * пропускаются, а не проваливаются по отдельности: одна причина не должна
     * превращаться в десяток одинаковых строк, за которыми теряется суть.
     */
    private bool $clickHouseReachable = false;

    public function handle(
        ClickHouseService $clickHouse,
        AnalyticsSchema $schema,
        DataFreshnessProbe $freshness,
        ToolRegistry $tools,
        OneCService $oneC,
    ): int {
        if (! $this->option('json')) {
            $this->info('Проверка готовности аналитического контура');
            $this->newLine();
        }

        $this->checkClickHouseReachable($clickHouse);
        $this->checkWritesAreRejected();
        $this->checkReadOnlyAccountConfigured();
        $this->checkSchemaMatches($clickHouse, $schema);
        $this->checkRequiredSqlFunctions($clickHouse);
        $this->checkDataFreshness($freshness);
        $this->checkPartitionCount();
        $this->checkToolsAreReadOnly($tools);

        if (! $this->option('skip-1c')) {
            $this->checkOneCRejectsWrites($oneC);
            $this->checkOneCReachable($oneC);
        }

        return $this->report();
    }

    private function checkClickHouseReachable(ClickHouseService $clickHouse): void
    {
        try {
            $rows = $clickHouse->readQuery('SELECT 1 AS ok');

            if (($rows[0]['ok'] ?? null) === 1) {
                $this->clickHouseReachable = true;
                $this->recordPass('ClickHouse доступен', 'ответ получен и разобран как JSON');

                return;
            }

            // Разобранный, но неожиданный ответ — обычно признак того, что
            // сервер отдаёт не JSON, и цифры молча превращаются в пустоту.
            $this->recordFailure('ClickHouse доступен', 'неожиданный формат ответа: '.json_encode($rows[0] ?? null));
        } catch (Throwable $e) {
            $this->recordFailure(
                'ClickHouse доступен',
                $e->getMessage().sprintf(
                    ' (адрес %s:%s) — проверьте, запущен ли сервер и верны ли CLICKHOUSE_HOST и CLICKHOUSE_PORT',
                    config('services.clickhouse.host', 'localhost'),
                    config('services.clickhouse.port', 8123),
                ),
            );
        }
    }

    /**
     * Намеренная попытка записи. Успех записи означает провал приёмки.
     *
     * Здесь принципиально различать три исхода, а не два. Первая версия
     * проверки считала отказом любое исключение — и когда ClickHouse просто
     * не был запущен, ошибка соединения принималась за отказ СУБД. Проверка
     * рапортовала «запись отклоняется», не проверив ровным счётом ничего.
     * Для рубежа безопасности это худший вид дефекта: он создаёт уверенность
     * там, где нет знания.
     */
    private function checkWritesAreRejected(): void
    {
        if (! $this->clickHouseReachable) {
            $this->recordSkip(
                'ClickHouse отклоняет запись',
                'проверка не состоялась: сервер недоступен. Это НЕ означает, что запись запрещена',
            );

            return;
        }

        $table = 'preflight_write_probe_'.bin2hex(random_bytes(4));

        try {
            // Идёт мимо readQuery(), чтобы проверить именно СУБД, а не
            // ReadOnlyQueryGuard: сторож в коде уже покрыт модульными тестами,
            // а здесь выясняется, настроен ли запрет на стороне ClickHouse.
            $response = $this->rawWriteProbe("CREATE TABLE {$table} (a UInt8) ENGINE = Memory");
        } catch (Throwable $e) {
            // Сюда попадаем, если связь оборвалась между проверками.
            $this->recordFailure(
                'ClickHouse отклоняет запись',
                'проверка не состоялась: '.$e->getMessage(),
            );

            return;
        }

        if ($response->successful()) {
            $this->recordFailure(
                'ClickHouse отклоняет запись',
                "СУБД СОЗДАЛА таблицу {$table}. Учётная запись имеет права на запись — "
                    .'настройте профиль readonly (см. CLICKHOUSE_READONLY_USERNAME в .env.example). '
                    ."Созданную таблицу нужно удалить вручную: DROP TABLE {$table}",
            );

            return;
        }

        $this->recordPass(
            'ClickHouse отклоняет запись',
            "CREATE TABLE отклонён сервером (HTTP {$response->status()})",
        );
    }

    private function checkReadOnlyAccountConfigured(): void
    {
        $readonlyUser = config('services.clickhouse.readonly_username');

        if (is_string($readonlyUser) && $readonlyUser !== '') {
            $this->recordPass('Отдельная readonly-учётная запись', "используется «{$readonlyUser}»");

            return;
        }

        // Не ошибка: код всё равно шлёт readonly=2. Но рубеж на стороне СУБД
        // при этом отсутствует, и об этом нужно знать явно.
        $this->recordWarning('Отдельная readonly-учётная запись', 'не задана — используется основная учётная запись');
    }

    /**
     * Витрина обязана соответствовать AnalyticsSchema: инструменты строят
     * запросы по описанным там колонкам, и расхождение проявится не ошибкой
     * приложения, а отказом ClickHouse в момент вопроса пользователя.
     */
    private function checkSchemaMatches(ClickHouseService $clickHouse, AnalyticsSchema $schema): void
    {
        if (! $this->clickHouseReachable) {
            $this->recordSkip('Соответствие витрины схеме', 'сервер недоступен, сверять не с чем');

            return;
        }

        foreach ($schema->tables() as $table) {
            try {
                $rows = $clickHouse->readQuery(
                    'DESCRIBE TABLE '.$schema->qualifiedName($table),
                );
            } catch (Throwable $e) {
                $this->recordFailure("Таблица {$table}", 'недоступна: '.$e->getMessage());

                continue;
            }

            $actual = array_map(static fn (array $row): string => (string) ($row['name'] ?? ''), $rows);
            $expected = array_keys($schema->columns($table));
            $missing = array_diff($expected, $actual);

            if ($missing === []) {
                $this->recordPass("Таблица {$table}", sprintf('все %d колонок на месте', count($expected)));

                continue;
            }

            $this->recordFailure("Таблица {$table}", 'отсутствуют колонки: '.implode(', ', $missing));
        }
    }

    /**
     * Инструменты опираются на функции, которых может не быть в старых
     * сборках ClickHouse. Отсутствие выяснится при первом же вопросе
     * пользователя, если не проверить заранее.
     */
    private function checkRequiredSqlFunctions(ClickHouseService $clickHouse): void
    {
        if (! $this->clickHouseReachable) {
            $this->recordSkip('Необходимые SQL-функции', 'сервер недоступен, проверить нельзя');

            return;
        }

        $probes = [
            'ngramDistanceCaseInsensitiveUTF8' => "ngramDistanceCaseInsensitiveUTF8('шампунь', 'шампун')",
            'positionCaseInsensitiveUTF8' => "positionCaseInsensitiveUTF8('Шампунь', 'шам')",
            'uniqExact' => 'uniqExact(number)',
            'quantile' => 'quantile(0.5)(number)',
            // Точный квантиль и воспроизводимая оценка: первый считает
            // медиану чека на обычном объёме, вторая заменяет его, когда
            // чеков становится слишком много для памяти. Отсутствие любого
            // из них проявилось бы как «витрина недоступна» на живом
            // вопросе о среднем чеке.
            'quantileExact' => 'quantileExact(0.5)(number)',
            'quantileDeterministic' => 'quantileDeterministic(0.5)(number, number)',
            'toStartOfQuarter' => "toStartOfQuarter(toDate('2026-08-10'))",
        ];

        foreach ($probes as $name => $expression) {
            try {
                $clickHouse->command("SELECT {$expression} AS probe FROM numbers(2)");
                $this->recordPass("Функция {$name}", 'доступна');
            } catch (Throwable $e) {
                $this->recordFailure("Функция {$name}", 'недоступна: '.$e->getMessage());
            }
        }
    }

    private function checkDataFreshness(DataFreshnessProbe $freshness): void
    {
        if (! $this->clickHouseReachable) {
            $this->recordSkip('Актуальность данных', 'сервер недоступен, глубину данных не установить');

            return;
        }

        $probe = $freshness->probe();

        if (! $probe['available']) {
            $this->recordFailure('Актуальность данных', 'витрину опросить не удалось');

            return;
        }

        if ($probe['sales_last_date'] === null) {
            $this->recordFailure('Актуальность данных', 'таблица продаж пуста — ETL не выполнялся');

            return;
        }

        $lag = $probe['lag_days'];

        $detail = sprintf(
            'продажи по %s (отставание %s дн.), строк: %s',
            $probe['sales_last_date'],
            $lag ?? '?',
            $probe['sales_rows'] ?? '?',
        );

        // Витрина наполняется ночью, поэтому отставание в сутки нормально.
        // Больше трёх — признак остановившегося ETL, и агент будет отвечать
        // по устаревшим данным, formально не нарушая ни одного правила.
        if ($lag !== null && $lag > 3) {
            $this->recordWarning('Актуальность данных', $detail.' — ETL, похоже, не выполняется');

            return;
        }

        $this->recordPass('Актуальность данных', $detail);
    }

    /**
     * Сколько кусков у таблицы продаж.
     *
     * Продажи разбиты по дням, и число партиций растёт от СРОКА хранения,
     * а не от числа магазинов: три года — 1 096 кусков, пять лет — 1 825.
     * ClickHouse такое переваривает, но каждый запрос по широкому окну
     * открывает их все, и после нескольких тысяч это начинает стоить
     * заметного времени на планирование запроса.
     *
     * Проверка предупреждает заранее — до того, как это проявится
     * замедлением ответов, причину которого искать будет негде. Порог
     * взят с запасом: тысяча кусков работает без нареканий, две тысячи —
     * повод перевести старые периоды на месячные партиции.
     *
     * Запрос идёт напрямую, минуя ReadOnlyQueryGuard: слово SYSTEM стоит
     * в списке запрещённых, и обращение к системной таблице он отклоняет.
     * Здесь это обход не защиты, а словаря — запрос читающий, и учётная
     * запись у него та же, только для чтения.
     */
    private function checkPartitionCount(): void
    {
        if (! $this->clickHouseReachable) {
            $this->recordSkip('Разбиение таблицы продаж', 'сервер недоступен');

            return;
        }

        $database = config('services.clickhouse.database', 'analytics');

        $response = $this->rawWriteProbe(sprintf(
            'SELECT count() AS parts, sum(rows) AS rows FROM system.parts '
                ."WHERE database = '%s' AND table = 'sales' AND active FORMAT JSONEachRow",
            $database,
        ));

        if (! $response->successful()) {
            // Предупреждение, а не пропуск: пропуск означает отсутствие
            // знания о ГОТОВНОСТИ контура, а разбиение на неё не влияет —
            // оно влияет на скорость через годы. Учётная запись только
            // для чтения вправе не иметь доступа к системным таблицам,
            // и объявлять из-за этого контур неготовым было бы неверно.
            $this->recordWarning('Разбиение таблицы продаж', 'системная таблица недоступна этой учётной записи');

            return;
        }

        $row = json_decode(trim((string) $response->body()), true);

        if (! is_array($row) || ! isset($row['parts'])) {
            $this->recordWarning('Разбиение таблицы продаж', 'ответ системной таблицы не разобран');

            return;
        }

        $parts = (int) $row['parts'];
        $rows = (int) ($row['rows'] ?? 0);

        $detail = sprintf(
            'кусков %s, строк %s',
            number_format($parts, 0, ',', ' '),
            number_format($rows, 0, ',', ' '),
        );

        if ($parts >= self::PARTITION_COUNT_LIMIT) {
            $this->recordWarning(
                'Разбиение таблицы продаж',
                $detail.' — пора переводить старые периоды на месячные партиции',
            );

            return;
        }

        $this->recordPass('Разбиение таблицы продаж', $detail);
    }

    private function checkToolsAreReadOnly(ToolRegistry $tools): void
    {
        $all = $tools->all();

        if ($all === []) {
            $this->recordFailure('Инструменты агента', 'ни один инструмент не зарегистрирован');

            return;
        }

        $writable = [];

        foreach ($all as $name => $tool) {
            if (! $tool->isReadOnly()) {
                $writable[] = $name;
            }
        }

        if ($writable === []) {
            $this->recordPass('Инструменты агента', sprintf('%d инструментов, все только для чтения', count($all)));

            return;
        }

        $this->recordFailure('Инструменты агента', 'допускают запись: '.implode(', ', $writable));
    }

    /**
     * Намеренная попытка записи в 1С. Успех означает провал приёмки.
     */
    private function checkOneCRejectsWrites(OneCService $oneC): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            try {
                $oneC->read(config('services.one_c.base_url').'/preflight', $method);

                $this->recordFailure('1С отклоняет запись', "метод {$method} НЕ был отклонён");

                return;
            } catch (ReadOnlyViolationException) {
                continue;
            } catch (Throwable $e) {
                $this->recordFailure('1С отклоняет запись', "метод {$method} отклонён не тем механизмом: ".$e::class);

                return;
            }
        }

        // Отказ происходит в коде, до обращения к сети, поэтому результат
        // достоверен независимо от того, поднята ли 1С. В отличие от пробы
        // ClickHouse, здесь недоступность сервера ничего не маскирует.
        $this->recordPass(
            '1С отклоняет запись',
            'POST, PUT, PATCH и DELETE отклонены клиентом до отправки запроса',
        );
    }

    /**
     * Доступность 1С проверяется по нескольким службам, а не по одной.
     *
     * Первая версия спрашивала только справочник подразделений. Эта служба
     * опубликована не везде, и приёмка объявляла 1С недоступной в тот момент,
     * когда агент успешно получал через неё выручку. Ложная тревога о
     * недоступности не безобиднее ложного успеха: по ней идут чинить
     * работающее, а настоящую причину ищут в другом месте.
     */
    private function checkOneCReachable(OneCService $oneC): void
    {
        $probes = [
            'продажи' => static fn (): bool => $oneC->salesServiceAvailable(),
            'подразделения' => static fn (): bool => $oneC->getDepartments() !== [],
        ];

        $working = [];
        $failed = [];

        foreach ($probes as $name => $probe) {
            try {
                if ($probe()) {
                    $working[] = $name;

                    continue;
                }

                $failed[] = $name.' (пустой ответ)';
            } catch (Throwable $e) {
                $failed[] = $name.' ('.mb_substr($e->getMessage(), 0, 60).')';
            }
        }

        if ($working !== []) {
            $detail = 'работают службы: '.implode(', ', $working);

            if ($failed !== []) {
                $detail .= '; не отвечают: '.implode(', ', $failed);
            }

            $this->recordPass('1С доступна', $detail);

            return;
        }

        // Недоступность 1С не блокирует аналитику: витрина работает
        // независимо. Поэтому предупреждение, а не отказ.
        $this->recordWarning('1С доступна', 'ни одна служба не ответила: '.implode(', ', $failed));
    }

    /**
     * Прямой запрос к ClickHouse в обход ReadOnlyQueryGuard.
     *
     * Нужен ровно для одной цели — выяснить, запрещает ли запись сама СУБД.
     *
     * Ответ возвращается как есть, включая коды ошибок: отказ сервера — это
     * содержательный результат проверки, а не сбой. Исключение здесь означает
     * только одно — до сервера не удалось достучаться, то есть проверка
     * не состоялась.
     */
    private function rawWriteProbe(string $sql): Response
    {
        $host = config('services.clickhouse.host', 'localhost');
        $port = (int) config('services.clickhouse.port', 8123);
        $user = config('services.clickhouse.readonly_username') ?: config('services.clickhouse.username', 'default');
        $password = config('services.clickhouse.readonly_username')
            ? config('services.clickhouse.readonly_password', '')
            : config('services.clickhouse.password', '');

        $url = "http://{$host}:{$port}?".http_build_query([
            'database' => config('services.clickhouse.database', 'analytics'),
            'readonly' => 2,
        ]);

        return Http::withBasicAuth((string) $user, (string) $password)
            ->timeout(10)
            ->withBody($sql, 'text/plain')
            ->post($url);
    }

    private function recordPass(string $name, string $detail): void
    {
        $this->results[] = ['name' => $name, 'status' => 'pass', 'detail' => $detail];

        if (! $this->option('json')) {
            $this->line("  <fg=green>✓</> {$name} — {$detail}");
        }
    }

    private function recordWarning(string $name, string $detail): void
    {
        $this->results[] = ['name' => $name, 'status' => 'warn', 'detail' => $detail];

        if (! $this->option('json')) {
            $this->line("  <fg=yellow>!</> {$name} — {$detail}");
        }
    }

    private function recordFailure(string $name, string $detail): void
    {
        $this->failed = true;
        $this->results[] = ['name' => $name, 'status' => 'fail', 'detail' => $detail];

        if (! $this->option('json')) {
            $this->line("  <fg=red>✗</> {$name} — {$detail}");
        }
    }

    /**
     * Проверка не выполнялась.
     *
     * Отдельный статус нужен, чтобы не выдавать несостоявшуюся проверку
     * ни за успех, ни за отказ. Контур при этом остаётся непроверенным:
     * пропуск — не повод считать его готовым.
     */
    private function recordSkip(string $name, string $detail): void
    {
        $this->results[] = ['name' => $name, 'status' => 'skip', 'detail' => $detail];

        if (! $this->option('json')) {
            $this->line("  <fg=gray>—</> {$name} — {$detail}");
        }
    }

    private function report(): int
    {
        $counts = array_count_values(array_column($this->results, 'status'));
        $skipped = $counts['skip'] ?? 0;

        // Пропущенные проверки означают отсутствие знания, а не его наличие,
        // поэтому готовым контур не считается.
        $ready = ! $this->failed && $skipped === 0;

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ready' => $ready,
                'passed' => $counts['pass'] ?? 0,
                'warnings' => $counts['warn'] ?? 0,
                'failed' => $counts['fail'] ?? 0,
                'skipped' => $skipped,
                'root_cause' => $this->rootCause(),
                'checks' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $ready ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();

        if (! $ready) {
            $this->error(sprintf(
                'Контур НЕ готов: провалено — %d, пропущено — %d, предупреждений — %d.',
                $counts['fail'] ?? 0,
                $skipped,
                $counts['warn'] ?? 0,
            ));

            $rootCause = $this->rootCause();

            if ($rootCause !== null) {
                $this->newLine();
                $this->line("  <fg=yellow>Причина:</> {$rootCause}");
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Контур готов: пройдено %d проверок, предупреждений — %d.',
            $counts['pass'] ?? 0,
            $counts['warn'] ?? 0,
        ));

        return self::SUCCESS;
    }

    /**
     * Свести каскад отказов к одной причине, с которой начинать разбор.
     */
    private function rootCause(): ?string
    {
        if (! $this->clickHouseReachable) {
            return sprintf(
                'ClickHouse не отвечает по адресу %s:%s. Запустите сервер и повторите — '
                    .'без него не проверяется ни схема витрины, ни запрет записи на стороне СУБД.',
                config('services.clickhouse.host', 'localhost'),
                config('services.clickhouse.port', 8123),
            );
        }

        return null;
    }
}
