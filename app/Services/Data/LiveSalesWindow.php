<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\DescribesColumnTypes;
use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Support\Currency;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Продажи за последний час прямо из базы-источника, минуя витрину.
 *
 * Витрина обновляется раз в несколько минут, а при отстающем планировщике и сильно
 * реже. Здесь читается сам источник: только чтение, тот же слой, что и у выгрузки
 * (StreamsExchangeRows::select со сторожем запросов и режимом «только чтение»).
 * Имена таблицы и колонок берутся из соответствия обмена (config/one-c-exchange.php),
 * а не зашиты; в запрос они попадают только закавыченными, а значения — только
 * проверенными литералами времени, которые вернул сам сервер базы.
 *
 * Время — по часам СЕРВЕРА БАЗЫ (NOW() источника): часовой пояс приложения с ним
 * может не совпадать, и «последний час» по чужим часам был бы неправдой.
 *
 * Честность про время суток. Если колонка периода продаж имеет тип DATE, времени продажи
 * в источнике нет, и «последний час» посчитать нельзя. Тогда выдумывать его не нужно:
 * состояние `no_time` и данные за сегодня, прямо подписанные «за сегодня».
 *
 * Состояния: ok, empty, no_time, unsupported, unavailable, not_configured.
 */
final class LiveSalesWindow
{
    /** Окно «последнего часа», минут. */
    public const WINDOW_MINUTES = 60;

    private const TOP_LIMIT = 5;

    private const LINES_LIMIT = 10;

    /** Типы колонок, в которых есть время суток. */
    private const TIME_TYPES = ['datetime', 'timestamp', 'datetime2', 'smalldatetime'];

    private const UNAVAILABLE_MESSAGE = 'Источник данных сейчас недоступен. Проверьте подключение на странице «1С» и повторите попытку.';

    public function __construct(
        private readonly StreamsExchangeRows $source,
        private readonly DescribesColumnTypes $types,
        private readonly ExchangeMapping $mapping,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $settings = $this->settings();

        if ($settings === null) {
            return $this->state('not_configured', 'Подключение не настроено: заполните страницу «1С» и сохраните её.');
        }

        if (! $settings->hasMysqlConnection()) {
            return $this->state('unsupported', 'Доступно для SQL-подключения: сейчас источник подключён через HTTP-сервис 1С.');
        }

        if ($settings->sqlDriver() !== 'mysql') {
            return $this->state('unsupported', 'Данные за последний час читаются только из MySQL / MariaDB; для этой СУБД недоступно.');
        }

        try {
            return $this->readFrom($settings);
        } catch (Throwable $exception) {
            // Текст сбоя СУБД наружу не выходит: в журнал — только класс исключения.
            Log::warning('Чтение продаж за последний час не удалось', ['exception' => $exception::class]);

            return $this->state('unavailable', self::UNAVAILABLE_MESSAGE);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readFrom(OneCSetting $settings): array
    {
        $table = $this->mapping->tableOf('sales');
        $columns = $this->mapping->columnsOf('sales');

        foreach (['date', 'sku', 'product_name', 'warehouse', 'document_id', 'quantity', 'revenue'] as $needed) {
            if (! isset($columns[$needed]) || ! $this->safeName($columns[$needed])) {
                return $this->state('unavailable', self::UNAVAILABLE_MESSAGE);
            }
        }

        if (! $this->safeName($table)) {
            return $this->state('unavailable', self::UNAVAILABLE_MESSAGE);
        }

        $dateType = $this->typeOf($this->types->columnTypes($settings, $table), $columns['date']);

        if ($dateType === null) {
            return $this->state('unavailable', 'В источнике не найдена таблица продаж или её колонка даты. Проверьте соответствие таблиц на странице «1С».');
        }

        $clock = $this->select($settings, 'SELECT NOW() AS server_now, CURDATE() AS server_today LIMIT 1')[0] ?? [];
        $now = $this->literal($clock['server_now'] ?? null, 'datetime');
        $today = $this->literal($clock['server_today'] ?? null, 'date');

        if ($now === null || $today === null) {
            return $this->state('unavailable', self::UNAVAILABLE_MESSAGE);
        }

        $base = [
            'as_of' => $now,
            'currency' => Currency::connectedSymbol(),
            'window_minutes' => self::WINDOW_MINUTES,
        ];

        if (in_array($dateType, self::TIME_TYPES, true)) {
            $from = $this->shift($now, '-'.self::WINDOW_MINUTES.' minutes', 'Y-m-d H:i:s');
            $condition = sprintf('%1$s >= \'%2$s\' AND %1$s <= \'%3$s\'', $this->quote($columns['date']), $from, $now);

            $slice = $this->slice($settings, $table, $columns, $condition, true);

            return [
                ...$base,
                'state' => $slice['kpi']['lines'] > 0 ? 'ok' : 'empty',
                'message' => $slice['kpi']['lines'] > 0
                    ? 'Данные за последний час прочитаны напрямую из источника.'
                    : 'За последний час продаж не было.',
                'window' => ['from' => $from, 'to' => $now],
                ...$slice,
            ];
        }

        // Только дата: времени продажи в источнике нет — час не выдумывается.
        $tomorrow = $this->shift($today, '+1 day', 'Y-m-d');
        $condition = sprintf('%1$s >= \'%2$s\' AND %1$s < \'%3$s\'', $this->quote($columns['date']), $today, $tomorrow);
        $slice = $this->slice($settings, $table, $columns, $condition, false);

        return [
            ...$base,
            'state' => 'no_time',
            'message' => sprintf(
                'В источнике у продаж нет времени (только дата), поэтому точный «последний час» посчитать нельзя. Ниже — данные за сегодня (%s).',
                $this->shift($today, '+0 days', 'd.m.Y'),
            ),
            'today' => ['date' => $today, 'has_sales' => $slice['kpi']['lines'] > 0, ...$slice],
        ];
    }

    /**
     * Показатели, топы и последние строки за одно условие отбора.
     *
     * @param  array<string, string>  $columns
     * @return array{kpi: array{documents: int, lines: int, units: float, revenue: float}, top_products: list<array<string, mixed>>, top_warehouses: list<array<string, mixed>>, lines: list<array<string, mixed>>}
     */
    private function slice(OneCSetting $settings, string $table, array $columns, string $condition, bool $withTime): array
    {
        $t = $this->quote($table);
        $date = $this->quote($columns['date']);
        $sku = $this->quote($columns['sku']);
        $name = $this->quote($columns['product_name']);
        $warehouse = $this->quote($columns['warehouse']);
        $document = $this->quote($columns['document_id']);
        $quantity = $this->quote($columns['quantity']);
        $revenue = $this->quote($columns['revenue']);

        $kpi = $this->select($settings, sprintf(
            'SELECT COUNT(*) AS n_lines, COUNT(DISTINCT %s) AS n_docs, COALESCE(SUM(%s), 0) AS n_units, COALESCE(SUM(%s), 0) AS n_revenue FROM %s WHERE %s LIMIT 1',
            $document,
            $quantity,
            $revenue,
            $t,
            $condition,
        ))[0] ?? [];

        $lines = (int) ($kpi['n_lines'] ?? 0);

        $result = [
            'kpi' => [
                'documents' => (int) ($kpi['n_docs'] ?? 0),
                'lines' => $lines,
                'units' => round((float) ($kpi['n_units'] ?? 0), 3),
                'revenue' => round((float) ($kpi['n_revenue'] ?? 0), 2),
            ],
            'top_products' => [],
            'top_warehouses' => [],
            'lines' => [],
        ];

        if ($lines === 0) {
            return $result;
        }

        foreach ($this->select($settings, sprintf(
            'SELECT %1$s AS g_sku, MAX(%2$s) AS g_name, SUM(%3$s) AS g_units, SUM(%4$s) AS g_revenue FROM %5$s WHERE %6$s GROUP BY %1$s ORDER BY g_revenue DESC LIMIT %7$d',
            $sku,
            $name,
            $quantity,
            $revenue,
            $t,
            $condition,
            self::TOP_LIMIT,
        )) as $row) {
            $result['top_products'][] = [
                'sku' => (string) ($row['g_sku'] ?? ''),
                'name' => (string) ($row['g_name'] ?? ''),
                'units' => round((float) ($row['g_units'] ?? 0), 3),
                'revenue' => round((float) ($row['g_revenue'] ?? 0), 2),
            ];
        }

        foreach ($this->select($settings, sprintf(
            'SELECT %1$s AS g_name, SUM(%2$s) AS g_units, SUM(%3$s) AS g_revenue FROM %4$s WHERE %5$s GROUP BY %1$s ORDER BY g_revenue DESC LIMIT %6$d',
            $warehouse,
            $quantity,
            $revenue,
            $t,
            $condition,
            self::TOP_LIMIT,
        )) as $row) {
            $result['top_warehouses'][] = [
                'name' => (string) ($row['g_name'] ?? ''),
                'units' => round((float) ($row['g_units'] ?? 0), 3),
                'revenue' => round((float) ($row['g_revenue'] ?? 0), 2),
            ];
        }

        foreach ($this->select($settings, sprintf(
            'SELECT %1$s AS l_at, %2$s AS l_doc, %3$s AS l_name, %4$s AS l_warehouse, %5$s AS l_qty, %6$s AS l_amount FROM %7$s WHERE %8$s ORDER BY %1$s DESC LIMIT %9$d',
            $date,
            $document,
            $name,
            $warehouse,
            $quantity,
            $revenue,
            $t,
            $condition,
            self::LINES_LIMIT,
        )) as $row) {
            $result['lines'][] = [
                'at' => $withTime ? $this->literal($row['l_at'] ?? null, 'datetime') : $this->literal($row['l_at'] ?? null, 'date'),
                'document' => (string) ($row['l_doc'] ?? ''),
                'product' => (string) ($row['l_name'] ?? ''),
                'warehouse' => (string) ($row['l_warehouse'] ?? ''),
                'quantity' => round((float) ($row['l_qty'] ?? 0), 3),
                'amount' => round((float) ($row['l_amount'] ?? 0), 2),
            ];
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function select(OneCSetting $settings, string $sql): array
    {
        return $this->source->select($settings, $sql);
    }

    /**
     * Тип колонки без учёта регистра имени; null — колонки нет.
     *
     * @param  array<string, string>  $types
     */
    private function typeOf(array $types, string $column): ?string
    {
        foreach ($types as $name => $type) {
            if (mb_strtolower((string) $name) === mb_strtolower($column)) {
                return mb_strtolower($type);
            }
        }

        return null;
    }

    /**
     * Значение времени от сервера базы — только в строго проверенном виде.
     *
     * Это единственное значение «снаружи», попадающее в текст запроса, и оно проверяется
     * по шаблону: что не похоже на дату или время, в запрос не идёт.
     */
    private function literal(mixed $value, string $kind): ?string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $pattern = $kind === 'date' ? '/^\d{4}-\d{2}-\d{2}/' : '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/';

        if (preg_match($pattern, $text) !== 1) {
            return null;
        }

        return $kind === 'date' ? substr($text, 0, 10) : str_replace('T', ' ', substr($text, 0, 19));
    }

    /**
     * Сдвиг метки времени сервера базы. Считается в UTC как арифметика над «настенным» временем:
     * часовой пояс приложения и его переходы на летнее время сюда не вмешиваются.
     */
    private function shift(string $stamp, string $modifier, string $format): string
    {
        return (new DateTimeImmutable($stamp, new DateTimeZone('UTC')))->modify($modifier)->format($format);
    }

    /** Имя из соответствия обмена: не пустое, без управляющих знаков и обратной кавычки. */
    private function safeName(string $name): bool
    {
        return $name !== '' && strlen($name) <= 128 && preg_match('/[\x00-\x1F\x7F`]/', $name) !== 1;
    }

    private function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private function settings(): ?OneCSetting
    {
        try {
            return OneCSetting::getActive();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{state: string, message: string}
     */
    private function state(string $state, string $message): array
    {
        return ['state' => $state, 'message' => $message];
    }
}
