<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresDataSource;
use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\CategoryScopeViolationException;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\FilterValueNotFoundException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Exceptions\UnsafeQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\Provenance;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SemanticLayer;
use App\Services\Analytics\SqlEscaper;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Общая основа аналитических инструментов.
 *
 * Здесь сосредоточена обработка отказов, и это главное: от того, как
 * инструмент сообщает о неудаче, напрямую зависит, соврёт агент или нет.
 *
 * Три исхода различаются строго:
 *  - ошибка в запросе модели  → текст с перечнем допустимых значений,
 *                               модель исправляется и повторяет вызов;
 *  - источник недоступен      → явная ошибка; ответить по памяти нельзя;
 *  - данных нет               → успешный результат с пустым набором,
 *                               и это достоверный ответ «ничего не найдено».
 *
 * Смешение второго и третьего случая — самый короткий путь к выдуманным
 * цифрам, поэтому пустой результат никогда не возвращается как ошибка,
 * а недоступность — никогда как пустой результат.
 */
abstract class AnalyticsBaseTool extends BaseTool implements RequiresDataSource
{
    protected string $permission = 'module.analytics';

    /**
     * Аналитика целиком стоит на витрине: без ClickHouse ни один из этих
     * инструментов не даст ответа, поэтому предлагать их модели незачем.
     *
     * Результат проверки кэшируется на несколько секунд внутри
     * ClickHouseHealthCheck, так что подъём витрины подхватывается сам,
     * без перезапуска приложения.
     */
    public function dataSourceAvailable(): bool
    {
        return app(ClickHouseHealthCheck::class)->isAvailable();
    }

    public function __construct(
        protected readonly AnalyticsSchema $schema,
        protected readonly QueryCompiler $compiler,
        protected readonly PeriodResolver $periods,
        protected readonly ClickHouseService $clickHouse,
        protected readonly DataFreshnessProbe $freshness,
    ) {}

    /**
     * Выполнить тело инструмента, приведя отказы к предсказуемому виду.
     *
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    protected function guarded(callable $callback): array
    {
        $this->filterNotes = ['resolutions' => [], 'not_found' => [], 'without_rows' => []];

        try {
            return $this->withProvenance($this->withFilterNotes($callback()));
        } catch (FilterValueNotFoundException $e) {
            // Названия нет в данных: расчёт не выполнялся, нулей в ответе нет. Это ответ, а не сбой.
            $fields = (new FilterValueResolver($this->clickHouse, $this->schema))->notFoundFields($e->table, $e->check);

            return $this->success(
                ['data_source' => 'clickhouse (витрина, наполняется выгрузкой из 1С)']
                    + (is_callable($e->extra) ? ($e->extra)() : [])
                    + $fields,
                'Значение отбора не найдено в данных, расчёт не выполнялся.',
            );
        } catch (InvalidAnalyticsQueryException $e) {
            // Названо то, чего в данных нет вовсе («чистая прибыль», «скидки»): это пробел в данных, а не опечатка.
            // Ответ — правило слоя (не подменять близким показателем), причина `not_defined` (C3).
            $absent = $e->identifier === null ? null : (new SemanticLayer($this->schema))->absentMeasures()[$e->identifier] ?? null;

            if ($absent !== null) {
                return $this->error(
                    sprintf('«%s» в данных нет. %s', $absent['label'], $absent['answer_policy']),
                    'not_defined',
                ) + ['reason' => 'not_defined', 'absent' => $absent];
            }

            // Ошибка модели, а не сбой: возвращаем подсказку, чтобы она
            // построила корректный запрос со следующей попытки.
            return $this->error($e->getMessage(), 'invalid_query');
        } catch (DataSourceUnavailableException $e) {
            Log::log($this->unavailabilityLogLevel($e), 'Analytics tool: data source refused the query', [
                'tool' => $this->definition()->name,
                'reason' => $e->reason(),
                'error' => $e->getMessage(),
            ]);

            // «Витрина недоступна» верно только для сети. Нет таблицы — пробел в данных, лимит и память —
            // слишком тяжёлый запрос, таймаут — тяжёлый запрос на живом сервере, синтаксис — дефект кода.
            // Причина идёт в результат отдельным ключом, по нему выбирается статус ответа (C1/C3).
            return $this->unavailableResult($e);
        } catch (CategoryScopeViolationException $e) {
            // Запрос не ограничен закреплёнными категориями или таблица не делится по категориям:
            // данных не отдано, пользователю — честный отказ.
            Log::warning('Analytics tool: category scope refused the query', [
                'tool' => $this->definition()->name,
                'error' => $e->getMessage(),
            ]);

            return $this->error($e->getMessage(), 'category_scope');
        } catch (UnsafeQueryException $e) {
            // Сюда попадать не должны: значит, инструмент сформировал
            // запрос, нарушающий политику read-only. Это дефект кода.
            Log::critical('Analytics tool produced an unsafe query', [
                'tool' => $this->definition()->name,
                'error' => $e->getMessage(),
            ]);

            return $this->error('Внутренняя ошибка формирования запроса.', 'unsafe_query');
        }
    }

    /**
     * Как поняты названия отбора и какие из них не найдены — в рамках одного вызова guarded().
     *
     * @var array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>, without_rows: list<array<string, mixed>>}
     */
    private array $filterNotes = ['resolutions' => [], 'not_found' => [], 'without_rows' => []];

    /**
     * Дописать к ответу инструмента пометки о названиях отбора: как поняты и что не найдено.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function withFilterNotes(array $response): array
    {
        return (new FilterValueResolver($this->clickHouse, $this->schema))->withNotes($response, $this->filterNotes);
    }

    /**
     * Дописать к успешному результату `provenance` (C4): период с признаком неполного дня, область доступа, проверки, причина пустоты.
     *
     * Ключ только добавляется: существующие ключи результата не меняются, а результат, где `provenance`
     * уже задан самим инструментом, остаётся как есть.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function withProvenance(array $response): array
    {
        if (($response['success'] ?? false) !== true || ! is_array($response['data'] ?? null) || isset($response['provenance'])) {
            return $response;
        }

        $response['provenance'] = Provenance::build($this->definition()->name, $response['data']);

        return $response;
    }

    /**
     * Уровень записи в лог по причине отказа: ошибки запроса — дефект кода, остальное — состояние источника.
     */
    private function unavailabilityLogLevel(DataSourceUnavailableException $e): string
    {
        return in_array($e->reason(), [DataSourceUnavailableException::REASON_SYNTAX, DataSourceUnavailableException::REASON_UNKNOWN], true)
            ? 'error'
            : 'warning';
    }

    /**
     * Результат инструмента при отказе источника: текст, код и машинная причина `reason` (C3).
     *
     * @return array<string, mixed>
     */
    private function unavailableResult(DataSourceUnavailableException $e): array
    {
        $reason = $e->reason();

        [$message, $code] = match ($reason) {
            DataSourceUnavailableException::REASON_SCHEMA_MISSING => [
                'Такого вида данных в витрине нет: таблица или столбец не выгружаются в неё. Это не сбой источника и не значит, что событий не было — их просто нет в данных. Скажи прямо, что этих данных нет, и не называй витрину недоступной.',
                'schema_missing',
            ],
            DataSourceUnavailableException::REASON_LIMIT_EXCEEDED, DataSourceUnavailableException::REASON_MEMORY => [
                'Запрос оказался слишком тяжёлым для витрины (лимит строк или памяти), поэтому проверить не удалось. Это не значит, что данных нет: сузьте период или отбор.',
                'data_source_limit',
            ],
            DataSourceUnavailableException::REASON_TIMEOUT => [
                'Запрос выполнялся дольше отведённого времени, поэтому проверить не удалось. Это не значит, что данных нет.',
                'data_source_timeout',
            ],
            DataSourceUnavailableException::REASON_SYNTAX, DataSourceUnavailableException::REASON_UNKNOWN => [
                'Запрос к витрине выполнить не удалось из-за внутренней ошибки. Это не значит, что данных нет.',
                'tool_failed',
            ],
            default => [
                'Витрина данных временно недоступна. Ответить по этому вопросу нельзя — повторите попытку позже.',
                'data_source_unavailable',
            ],
        };

        return $this->error($message, $code) + ['reason' => $reason];
    }

    /**
     * Запомнить результат проверки значений отбора и остановить расчёт, если искомого нет в данных.
     *
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>, blocked: bool}  $check
     * @param  (callable(): array<string, mixed>)|null  $extra
     */
    private function recordFilterCheck(string $table, array $check, ?callable $extra): void
    {
        foreach (['resolutions', 'not_found', 'without_rows'] as $key) {
            foreach ($check[$key] ?? [] as $item) {
                if (! in_array($item, $this->filterNotes[$key], true)) {
                    $this->filterNotes[$key][] = $item;
                }
            }
        }

        if ($check['blocked']) {
            throw new FilterValueNotFoundException($table, $this->filterNotes, $extra);
        }
    }

    /**
     * Сверить именованные аргументы (category, warehouse, список warehouses) с данными и вернуть их в написании данных.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $map  имя аргумента => колонка таблицы
     * @param  (callable(): array<string, mixed>)|null  $extra  поля, которые добавятся в ответ «значение не найдено»
     * @return array<string, mixed>
     *
     * @throws FilterValueNotFoundException
     */
    protected function verifyNamedValues(string $table, array $arguments, array $map, ?callable $extra = null): array
    {
        $check = (new FilterValueResolver($this->clickHouse, $this->schema))->checkNamed($table, $arguments, $map);
        $this->recordFilterCheck($table, $check, $extra);

        return $check['arguments'];
    }

    /**
     * Выполнить читающий запрос к витрине.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetch(string $sql): array
    {
        return $this->clickHouse->readQuery($sql);
    }

    /**
     * Сведения об источнике, которые агент обязан донести до пользователя.
     *
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @return array<string, mixed>
     */
    protected function sourceMeta(?array $period = null, string $dataset = 'sales', ?string $table = null): array
    {
        $freshness = $this->freshness->probe();

        $meta = [
            'data_source' => 'clickhouse (витрина, наполняется выгрузкой из 1С)',
            'data_last_available_date' => $freshness['sales_last_date'],
            'data_lag_days' => $freshness['lag_days'],
        ];

        // Таблица бухгалтерской базы ходит по своим датам: оплаты кончаются там, докуда заполнен учёт, а не там, докуда выгружены чеки.
        $own = $this->ownCalendar($table);

        if ($own !== null) {
            $freshness['sales_last_date'] = $own['last'];
            $freshness['sales_first_date'] = $own['first'];
            $meta['data_last_available_date'] = $own['last'];
            $meta['data_lag_days'] = (int) abs(Carbon::parse($own['last'])->startOfDay()->diffInDays(now()->startOfDay()));
        }

        if ($dataset === 'orders') {
            // У заказов свой ход. Подключённая база обмена их не передаёт, и таблица осталась от
            // прежней выгрузки: её последний день отстаёт от продаж на полтора месяца. Ответ по ней
            // с подписью «Источник данных: 1С» читался как текущий — а это устаревший срез.
            $range = $this->freshness->ordersRange();
            $freshness['sales_last_date'] = $range['last'];
            $freshness['sales_first_date'] = $range['first'];
            $meta['data_last_available_date'] = $range['last'];

            $salesLast = $this->freshness->probe()['sales_last_date'] ?? null;

            if ($range['last'] !== null && is_string($salesLast) && $salesLast !== ''
                && (strtotime(substr($salesLast, 0, 10)) - strtotime($range['last'])) > 7 * 86400) {
                $meta['orders_staleness'] = sprintf(
                    'Заказы в витрине загружены только по %s, а продажи — по %s: подключённая база заказов не '
                        .'передаёт, и это устаревший срез. Обязательно скажи об этом в ответе.',
                    $range['last'],
                    substr($salesLast, 0, 10),
                );
            }
        }

        // Полнота последних дней продаж: по ней выбираются границы окна и называется неполный день в ответе.
        if ($dataset === 'sales' && ($table === null || $table === AnalyticsSchema::TABLE_SALES)) {
            $completeness = $this->freshness->completeness();

            if ($completeness['available']) {
                $meta['data_complete_through'] = $completeness['complete_through'];
                $meta['data_partial_days'] = $completeness['partial_days'];
            }
        }

        if ($period !== null) {
            $meta['period'] = [
                'start' => $period['start'],
                'end' => $period['end'],
                'label' => $period['label'],
                'days' => $period['days'],
                // Признак подменённого окна едет дальше отдельным полем:
                // по нему приложение дописывает оговорку само, не полагаясь
                // на то, что модель перескажет подпись целиком. На живом
                // прогоне она пересказала «вчера по загруженным данным
                // (по 2026-08-13)» просто как «вчера».
                'shifted' => (bool) ($period['shifted'] ?? false),
                'requested_label' => $period['requested_label'] ?? null,
                'requested_start' => $period['requested_start'] ?? null,
                'requested_end' => $period['requested_end'] ?? null,
                'shift_days' => (int) ($period['shift_days'] ?? 0),
                'partial_days_excluded' => array_values((array) ($period['partial_days_excluded'] ?? [])),
            ];

            // Проверка границ не прошла — это не то же самое, что пустая витрина: «нет данных о продажах» здесь ложь.
            $meta['period_warning'] = $dataset === 'sales' && ($freshness['available'] ?? true) === false
                ? 'Проверить, по какую дату загружены данные, не удалось: витрина не ответила на проверку. Это не означает, что продаж не было.'
                : $this->periodWarning(
                    $period,
                    $freshness['sales_last_date'],
                    $freshness['sales_first_date'] ?? null,
                    $dataset,
                );
        }

        // Устаревший срез заказов доносится приложением, а не просьбой к модели: оговорка
        // идёт в period_warning, который дописывается к ответу кодом.
        if (isset($meta['orders_staleness'])) {
            $meta['period_warning'] = trim(((string) ($meta['period_warning'] ?? '')).' '.$meta['orders_staleness']);
        }

        return $meta;
    }

    /**
     * @return array{first: string|null, last: string}|null
     */
    protected function ownCalendar(?string $table): ?array
    {
        if ($table === null || ! $this->schema->hasTable($table)
            || in_array($table, [AnalyticsSchema::TABLE_SALES, AnalyticsSchema::TABLE_ORDERS], true)
            || $this->schema->dateColumn($table) === null) {
            return null;
        }

        $range = $this->freshness->tableRange($table);

        return $range['last'] === null ? null : ['first' => $range['first'], 'last' => $range['last']];
    }

    /**
     * Чего именно «не было», когда за период нет данных: ноль продаж и ноль оплат — разные утверждения.
     */
    protected function eventsNoun(?string $table): string
    {
        return match ($table) {
            AnalyticsSchema::TABLE_LEDGER => 'проводок',
            AnalyticsSchema::TABLE_SUPPLIER_PAYMENTS => 'оплат',
            AnalyticsSchema::TABLE_CASH_SHIFTS => 'смен',
            default => 'продаж',
        };
    }

    /**
     * Ответ на вопрос о периоде целиком РАНЬШЕ первой загруженной даты: «выручка за февраль 2023» при данных с 2024-09-29.
     *
     * Ноль с оговоркой в period_warning читался как «продаж не было», а оговорку модель пересказывала не всегда.
     * Здесь нуля нет вовсе: ни строк, ни итогов — только прямое «данных за этот период нет» и дата начала выгрузки.
     *
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  array<string, mixed>  $extra  описание запроса, которое идёт в ответ как есть
     * @return array<string, mixed>|null null — период не раньше начала данных
     */
    protected function noDataBeforeStart(?array $period, string $dataset, array $extra = []): ?array
    {
        if ($period === null) {
            return null;
        }

        $table = is_string($extra['table'] ?? null) ? $extra['table'] : null;

        $first = substr((string) ($dataset === 'orders'
            ? ($this->freshness->ordersRange()['first'] ?? '')
            : ($this->ownCalendar($table)['first'] ?? $this->freshness->probe()['sales_first_date'] ?? '')), 0, 10);

        if ($first === '' || $period['end'] >= $first) {
            return null;
        }

        return $this->success(
            $extra + [
                'no_data_for_period' => true,
                'requested_period' => $period['label'],
                'earliest_loaded_date' => $first,
                'answer_guidance' => sprintf(
                    'Данных за период (%s) в витрине нет: она начинается с %s. Не называй ноль — ноль означал бы, что %s не было, '
                        .'а за этот период их просто нет в выгрузке. Скажи прямо, что данных за этот период нет, и назови дату, с которой они есть.',
                    $period['label'],
                    $first,
                    $this->eventsNoun($table),
                ),
            ] + $this->sourceMeta($period, $dataset, $table),
            sprintf('За период (%s) данных нет — витрина начинается с %s.', $period['label'], $first),
        );
    }

    /**
     * Предупреждение о том, что запрошенный период выходит за пределы
     * загруженных данных.
     *
     * Без него ответ «за август продано на 0 рублей» выглядит как факт,
     * хотя означает лишь, что август ещё не выгружен из 1С.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  string  $dataset  sales — продажи (по умолчанию), orders — заказы: от набора зависит, о чём сказано «данных нет»
     */
    protected function periodWarning(array $period, ?string $lastAvailableDate, ?string $firstAvailableDate = null, string $dataset = 'sales'): ?string
    {
        if ($lastAvailableDate === null) {
            // Пустая таблица заказов — не «нет данных о продажах»: это другой набор,
            // и «0 заказов» здесь означает отсутствие данных, а не отсутствие заказов.
            return $dataset === 'orders'
                ? 'Нет данных о заказах: таблица заказов пуста или не загружена, поэтому «0 заказов» — это отсутствие данных, а не отсутствие заказов.'
                : 'В витрине нет данных о продажах — результат не может считаться полным.';
        }

        $last = substr($lastAvailableDate, 0, 10);

        // Данные начинаются не с начала запрошенного периода. Нулевая выручка
        // за 2019 год читается как «ничего не продавали», а не как «выгрузка
        // начинается позже» — и то же самое у 2023 года, загруженного с августа.
        if ($firstAvailableDate !== null && $firstAvailableDate !== '') {
            $first = substr($firstAvailableDate, 0, 10);

            if ($period['end'] < $first) {
                return sprintf(
                    'Запрошенный период закончился раньше первой загруженной даты (%s). Данных за него нет — это не нулевые продажи.',
                    $first,
                );
            }

            if ($period['start'] < $first && $period['end'] <= $last) {
                return sprintf(
                    'Данные загружены только с %s, поэтому начало запрошенного периода не покрыто — итоги неполные.',
                    $first,
                );
            }
        }

        if ($period['start'] > $last) {
            return sprintf(
                'Запрошенный период начинается позже последней загруженной даты (%s). Данных за него нет.',
                $last,
            );
        }

        if ($period['end'] > $last) {
            return sprintf(
                'Данные загружены только по %s, поэтому период покрыт не полностью — итоги неокончательные.',
                $last,
            );
        }

        return null;
    }

    /**
     * Приведение значения из ClickHouse к float.
     *
     * ClickHouse возвращает NULL для показателей, где знаменатель равен нулю
     * (см. nullIf в AnalyticsSchema). Такое значение остаётся null и
     * не подменяется нулём: «рентабельность неизвестна» и «рентабельность
     * равна нулю» — разные утверждения.
     *
     * Два знака после запятой, а не четыре. Значение уходит модели и
     * пересказывается дословно: живые ответы сообщали «средняя величина
     * 102 769 917,0246 рублей» и «остаток 81 005,917 ед». Четвёртый знак
     * у рубля не значит ничего, у штуки — тем более, а читается как
     * ложная точность. Доли процента при этом сохраняются: 21,25 %
     * укладывается в те же два знака.
     */
    protected function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    protected function floatOrZero(mixed $value): float
    {
        return $this->nullableFloat($value) ?? 0.0;
    }

    /**
     * Разобрать список фильтров из аргументов инструмента.
     *
     * @return list<AnalyticsFilter>
     */
    protected function buildFilters(mixed $raw, string $table): array
    {
        if (! is_array($raw)) {
            return [];
        }

        // Значения отбора по категории, складу и т. п. сверяются с данными: несуществующее название
        // не должно превращаться в «выручка 0». Запросов нет, пока таких отборов в списке нет.
        $check = (new FilterValueResolver($this->clickHouse, $this->schema))->check($table, ['filters' => $raw]);
        $this->recordFilterCheck($table, $check, null);
        $raw = $check['arguments']['filters'];

        $filters = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'каждый фильтр описывается объектом {column, operator, value}',
                );
            }

            $filters[] = AnalyticsFilter::fromArray($item, $this->schema, $table);
        }

        return $filters;
    }

    /**
     * Определить период из стандартных аргументов инструмента.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    protected function resolvePeriod(array $arguments, string $dataset = 'sales'): array
    {
        // Окно подгоняется под границы той таблицы, о которой вопрос: заказы и продажи
        // загружены по разные даты, и окно по границам продаж попадало в пустоту заказов.
        $periods = $dataset === 'sales' ? $this->periods : $this->periods->forDataset($dataset);

        return $periods->resolve(
            $this->stringOrNull($arguments['period'] ?? null),
            $this->stringOrNull($arguments['period_start'] ?? null),
            $this->stringOrNull($arguments['period_end'] ?? null),
        );
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Какие шаги ряда неполны.
     *
     * Неполнота бывает с обеих сторон окна: слева — потому что «последний
     * год» начинается не первого числа, справа — потому что витрина
     * отстаёт от календаря. Середина ряда всегда полна, проверять её незачем.
     *
     * @param  list<string>  $buckets
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<int>
     */
    protected function partialEdges(array $buckets, string $grain, array $period): array
    {
        // День неполон, только если он — недогруженный хвост выгрузки (его объём ниже нормы того же дня недели):
        // календарного «неполного дня» не бывает, а недогруженный день выглядит провалом и становится «аномалией».
        // Остальные шаги — по длине: неделя, месяц, квартал, год.
        // Прежде проверялся только месяц, и недельный ряд «за август» (первая неделя начинается
        // 27 июля, последняя — 31 августа) считал эти обрезки провалами.
        $endOf = match ($grain) {
            'week' => '+6 days',
            'month' => 'last day of this month',
            'quarter' => 'last day of +2 months',
            'year' => 'last day of december',
            default => null,
        };

        if ($buckets === []) {
            return [];
        }

        if ($endOf === null) {
            $tail = $this->freshness->partialTailDates();
            $dayPartial = [];

            foreach ($buckets as $index => $bucket) {
                if (in_array(substr($bucket, 0, 10), $tail, true)) {
                    $dayPartial[] = $index;
                }
            }

            return $dayPartial;
        }

        $partial = [];
        $lastIndex = count($buckets) - 1;

        $firstStart = substr($buckets[0], 0, 10);

        // Начало шага могло быть не покрыто по двум причинам: окно началось позже либо выгрузка начинается позже.
        // Без второй «за 12 месяцев» по неделям брал первую неделю из одного дня за полную и объявлял «рост 581%».
        $firstAvailable = $this->freshness->probe()['sales_first_date'] ?? null;
        $started = max(
            substr($period['start'], 0, 10),
            $firstAvailable === null ? '' : substr($firstAvailable, 0, 10),
        );

        if ($started > $firstStart) {
            $partial[] = 0;
        }

        $lastAvailable = $this->freshness->completeThrough() ?? $this->freshness->probe()['sales_last_date'];
        $lastEnd = (new \DateTimeImmutable(substr($buckets[$lastIndex], 0, 10)))
            ->modify($endOf)
            ->format('Y-m-d');

        // Конец шага мог не наступить по любой из двух причин: окно кончилось
        // раньше либо выгрузка не дошла. Обе означают неполный месяц.
        $reached = min(
            substr($period['end'], 0, 10),
            $lastAvailable === null ? '9999-12-31' : substr($lastAvailable, 0, 10),
        );

        if ($reached < $lastEnd && ! in_array($lastIndex, $partial, true)) {
            $partial[] = $lastIndex;
        }

        return $partial;
    }

    /**
     * Магазины из аргумента warehouses — «магазины города», «все гипермаркеты».
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    protected function warehouseList(array $arguments): array
    {
        $raw = $arguments['warehouses'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        $names = [];

        foreach ($raw as $name) {
            $name = $this->stringOrNull($name);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return array_slice(array_values(array_unique($names)), 0, 200);
    }

    /**
     * Условие по складу для SQL: одно имя или список, либо null, если склад не назван.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function warehouseCondition(array $arguments, string $column = 'warehouse'): ?string
    {
        $single = $this->stringOrNull($arguments['warehouse'] ?? null);

        if ($single !== null) {
            return $column.' = '.SqlEscaper::literal($single);
        }

        $list = $this->warehouseList($arguments);

        return $list === [] ? null : $column.' IN ('.implode(', ', array_map(SqlEscaper::literal(...), $list)).')';
    }

    /**
     * @param  array<string, mixed>|null  $window
     * @param  list<AnalyticsFilter>  $filters
     * @return array{string, string}
     */
    protected function emptySelectionReason(string $tableName, ?array $window, array $filters): array
    {
        $scope = $this->compiler->compileWhere($tableName, null, []);
        $period = $this->compiler->compileWhere($tableName, $window, []);
        $table = $this->schema->qualifiedName($tableName);
        $diagnostic = $this->fetch("SELECT count() AS available_rows, countIf($period) AS period_rows FROM $table WHERE $scope LIMIT 1")[0] ?? [];
        if (! isset($diagnostic['available_rows'], $diagnostic['period_rows'])) {
            return ['inconsistent', 'Не удалось проверить полноту данных по источнику.'];
        }

        return match (true) {
            (int) $diagnostic['available_rows'] === 0 => ['empty_source', 'В доступной части источника нет строк за всю историю.'],
            (int) $diagnostic['period_rows'] === 0 => ['no_rows_in_period', 'За выбранный период данных нет. В источнике есть строки за другие даты.'],
            $filters !== [] => ['empty_filter', 'За этот период есть данные, но ни одна строка не соответствует всем условиям отбора.'],
            default => ['inconsistent', 'Результаты основной и контрольной выборки расходятся. Нужна повторная проверка.'],
        };
    }
}
