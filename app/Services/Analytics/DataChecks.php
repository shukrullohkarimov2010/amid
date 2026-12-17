<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Support\Currency;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Реестр проверок качества данных (контракты C4 и C7): что в данных результата искажает число, и что с этим сделано.
 *
 * Список проверок, их пороги, названия внутренних поставщиков и готовые фразы оговорок лежат в слое
 * (`config/semantic-layer.php → checks`), а не здесь. Проверка читает те же строки, что и сам запрос: условие
 * отбора берётся у компилятора (`compileWhere`), поэтому область доступа пользователя действует и на неё.
 *
 * Каждая проверка отвечает записью `{id, status, handled, detail, affects, severity, blocks_conclusion, facts}`:
 *  - `status`: `pass` — число можно подавать; `warn` — подавать можно, но с оговоркой; `fail` — число искажено настолько,
 *    что вывод по нему не подаётся как факт, когда проверка относится к `blocks_conclusion` (C7);
 *  - `handled`: `excluded` — проблемные строки убраны из расчёта и названы, `flagged` — оставлены и названы, `none` — нечего обрабатывать.
 *
 * Не выполненная из-за недоступного источника проверка не прячется: она сообщается `warn` с пометкой, что проверка не проведена.
 */
final class DataChecks
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    private const FIRST_SALES_TTL_SECONDS = 300;

    private SemanticLayer $layer;

    private VirtualStockRule $virtualStock;

    /** @var array<string, array<string, mixed>> */
    private array $stockFacts = [];

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly QueryCompiler $compiler,
    ) {
        $this->layer = new SemanticLayer($schema);
        $this->virtualStock = new VirtualStockRule($schema);
    }

    /**
     * Проверки, относящиеся к результату запроса.
     *
     * @param  list<string>  $measures  показатели результата
     * @param  list<string>  $dimensions  разрезы результата
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters  отбор запроса без производного отбора условного слоя остатка
     * @param  bool  $virtualIncluded  условные слои остатка оставлены в расчёте (по просьбе), а не исключены
     * @return list<array{id: string, status: string, handled: string, detail: string, affects: list<string>, severity: string, blocks_conclusion: bool, facts: array<string, mixed>}>
     */
    public function run(string $table, array $measures, array $dimensions, ?array $period, array $filters, bool $virtualIncluded = false): array
    {
        $this->stockFacts = [];
        $checks = [];

        foreach ($this->layer->checksFor($table) as $id) {
            try {
                $check = match ($id) {
                    'zero_cost' => $this->zeroCost($measures, $period, $filters),
                    'virtual_stock' => $this->virtualStockCheck($measures, $period, $filters, $virtualIncluded),
                    'negative_stock' => $this->negativeStock($measures, $period, $filters),
                    'internal_suppliers' => $this->internalSuppliers($measures, $period, $filters),
                    'new_store' => $this->newStore($dimensions, $period, $filters),
                    default => null,
                };
            } catch (DataSourceUnavailableException $e) {
                $check = $this->unverified($id, $measures, $e);
            }

            if ($check !== null) {
                $checks[] = $check;
            }
        }

        return $checks;
    }

    /**
     * Идентификаторы проверок, не пройденных так, что вывод нельзя подавать как факт (C7).
     *
     * @param  list<array<string, mixed>>  $checks
     * @return list<string>
     */
    public static function blocking(array $checks): array
    {
        $ids = [];

        foreach ($checks as $check) {
            if (($check['status'] ?? null) === self::FAIL && ($check['blocks_conclusion'] ?? false) === true) {
                $ids[] = (string) $check['id'];
            }
        }

        return $ids;
    }

    /**
     * Указание ответу: что назвать рядом с числом. Пусто, если всё в порядке и ничего не исключено.
     *
     * @param  list<array<string, mixed>>  $checks
     */
    public function guidance(array $checks): string
    {
        $parts = [];

        foreach ($checks as $check) {
            if (($check['status'] ?? self::PASS) === self::PASS && ($check['handled'] ?? 'none') !== 'excluded') {
                continue;
            }

            $parts[] = sprintf('Проверка данных «%s»: %s', (string) $check['id'], trim((string) $check['detail']));
        }

        if ($parts === []) {
            return '';
        }

        $text = implode(' ', $parts).' Назови это в ответе рядом с числом.';
        $blocking = self::blocking($checks);

        if ($blocking !== []) {
            $text .= ' ВАЖНО: проверка данных не пройдена ('.implode(', ', $blocking).'): вывод по этим числам нельзя подавать как установленный факт. '
                .'Называй число только с названной оговоркой, как «по строкам с известными данными» или оценку, и не строй на нём рекомендаций.';
        }

        return $text;
    }

    /**
     * Фраза в начало вывода, когда проверка снимает с него статус факта.
     *
     * @param  list<array<string, mixed>>  $checks
     */
    public function conclusionNotice(array $checks): string
    {
        $reasons = [];

        foreach ($checks as $check) {
            if (in_array((string) $check['id'], self::blocking($checks), true)) {
                $reasons[] = trim((string) $check['detail']);
            }
        }

        return $reasons === [] ? '' : 'Вывод не подтверждён данными: '.implode(' ', $reasons);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Себестоимость
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $measures
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>|null
     */
    private function zeroCost(array $measures, ?array $period, array $filters): ?array
    {
        $affects = array_values(array_filter(
            $measures,
            fn (string $measure): bool => in_array('zero_cost', $this->layer->measureCaveats(AnalyticsSchema::TABLE_SALES, $measure), true),
        ));

        if ($affects === []) {
            return null;
        }

        $ratio = SqlEscaper::number((float) $this->layer->checkSetting('zero_cost', 'cost_ratio', 0.01));
        $row = $this->clickHouse->readQuery(sprintf(
            'SELECT sum(revenue) AS revenue_sum, sumIf(revenue, abs(cost) <= abs(revenue) * %1$s) AS uncosted_revenue, '
                .'sumIf(revenue, abs(cost) > abs(revenue) * %1$s) AS costed_revenue, sumIf(margin, abs(cost) > abs(revenue) * %1$s) AS costed_margin, '
                .'count() AS line_count, countIf(abs(cost) <= abs(revenue) * %1$s) AS uncosted_lines FROM %2$s WHERE %3$s',
            $ratio,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, $filters),
        ))[0] ?? [];

        $lines = (int) round((float) ($row['line_count'] ?? 0));
        $uncostedLines = (int) round((float) ($row['uncosted_lines'] ?? 0));
        $revenue = (float) ($row['revenue_sum'] ?? 0);
        $uncostedRevenue = (float) ($row['uncosted_revenue'] ?? 0);
        $costedRevenue = (float) ($row['costed_revenue'] ?? 0);
        $costedMargin = (float) ($row['costed_margin'] ?? 0);

        if ($lines === 0) {
            return $this->entry('zero_cost', self::PASS, 'none', 'Строк продаж в выборке нет: проверять нечего.', $affects, []);
        }

        $share = $revenue > 0 ? $uncostedRevenue / $revenue : $uncostedLines / $lines;
        $facts = [
            'lines' => $lines,
            'uncosted_lines' => $uncostedLines,
            'revenue' => round($revenue, 2),
            'uncosted_revenue' => round($uncostedRevenue, 2),
            'uncosted_revenue_share' => round($share, 4),
            'costed_revenue' => round($costedRevenue, 2),
            'costed_margin' => round($costedMargin, 2),
            'costed_margin_percent' => $costedRevenue > 0 ? round($costedMargin / $costedRevenue * 100, 2) : null,
        ];

        if ($uncostedLines === 0) {
            return $this->entry('zero_cost', self::PASS, 'none', 'Себестоимость заведена во всех строках выборки.', $affects, $facts);
        }

        $status = $this->byShare('zero_cost', $share);

        if ($status === self::PASS) {
            return $this->entry('zero_cost', self::PASS, 'none', sprintf(
                'Строк без себестоимости %d из %d (%s выручки): ниже порога оговорки.',
                $uncostedLines,
                $lines,
                $this->percent($share),
            ), $affects, $facts);
        }

        return $this->entry('zero_cost', $status, 'flagged', sprintf(
            'Себестоимость не заведена в %d из %d строк продаж — это %s выручки (%s). В этих строках маржа равна выручке, поэтому итоговая маржа и её процент завышены. '
                .'По строкам с известной себестоимостью: выручка %s, маржа %s (%s).',
            $uncostedLines,
            $lines,
            $this->percent($share),
            $this->money($uncostedRevenue),
            $this->money($costedRevenue),
            $this->money($costedMargin),
            $facts['costed_margin_percent'] === null ? 'процент не определён' : $this->percent($facts['costed_margin_percent'] / 100).' выручки этих строк',
        ), $affects, $facts);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Остатки
    // -------------------------------------------------------------------------------------------------------------

    /**
     * Одно чтение остатков выборки на обе проверки: условный слой и отрицательные строки.
     *
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>
     */
    private function stockFacts(?array $period, array $filters): array
    {
        if ($this->stockFacts !== []) {
            return $this->stockFacts;
        }

        $virtual = $this->compiler->virtualStockCondition(true);
        $row = $this->clickHouse->readQuery(sprintf(
            'SELECT count() AS row_count, sum(quantity) AS units_sum, sum(quantity * price) AS value_sum, '
                .'countIf(%1$s) AS virtual_rows, sumIf(quantity, %1$s) AS virtual_units, sumIf(quantity * price, %1$s) AS virtual_value, '
                .'countIf(quantity < 0) AS negative_rows, sumIf(quantity, quantity < 0) AS negative_units, sumIf(quantity * price, quantity < 0) AS negative_value '
                .'FROM %2$s WHERE %3$s',
            $virtual,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_STOCK, $period, $filters),
        ))[0] ?? [];

        return $this->stockFacts = array_map(static fn (mixed $value): float => (float) $value, $row) + ['row_count' => 0.0];
    }

    /**
     * @param  list<string>  $measures
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>|null
     */
    private function virtualStockCheck(array $measures, ?array $period, array $filters, bool $included): ?array
    {
        if ($measures === []) {
            return null;
        }

        if (! $this->virtualStock->enabled()) {
            return $this->entry('virtual_stock', self::PASS, 'none', 'Правило условного остатка отключено: строки остатка не делятся на условные и настоящие.', $measures, []);
        }

        $facts = $this->stockFacts($period, $filters);
        $rows = (int) round($facts['virtual_rows'] ?? 0);

        if ($rows === 0) {
            return $this->entry('virtual_stock', self::PASS, 'none', 'Условных слоёв остатка 1С в выборке нет.', $measures, ['virtual_rows' => 0]);
        }

        $units = round($facts['virtual_units'] ?? 0, 2);
        $value = round($facts['virtual_value'] ?? 0, 2);
        $valueSum = (float) ($facts['value_sum'] ?? 0);
        $unitsSum = (float) ($facts['units_sum'] ?? 0);
        $share = $valueSum > 0 ? $value / $valueSum : ($unitsSum > 0 ? $units / $unitsSum : 0.0);
        $summary = [
            'virtual_rows' => $rows,
            'virtual_units' => $units,
            'virtual_value' => $value,
            'virtual_share' => round($share, 4),
            'rule' => $this->virtualStock->ruleText(),
        ];

        if (! $included) {
            return $this->entry('virtual_stock', self::PASS, 'excluded', sprintf(
                'Из итога исключён условный остаток 1С по собственному производству: %d строк, %s ед., на %s (%s остатка вместе с ним). Это не товар на полке. Правило: %s.',
                $rows,
                number_format($units, 0, ',', ' '),
                $this->money($value),
                $this->percent($share),
                $this->virtualStock->ruleText(),
            ), $measures, $summary);
        }

        return $this->entry('virtual_stock', $this->byShare('virtual_stock', $share), 'flagged', sprintf(
            'Итог посчитан вместе с условным остатком 1С по собственному производству: %d строк, %s ед., на %s — это %s итога. Это не товар на полке: '
                .'настоящий остаток меньше. Правило: %s.',
            $rows,
            number_format($units, 0, ',', ' '),
            $this->money($value),
            $this->percent($share),
            $this->virtualStock->ruleText(),
        ), $measures, $summary);
    }

    /**
     * @param  list<string>  $measures
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>|null
     */
    private function negativeStock(array $measures, ?array $period, array $filters): ?array
    {
        if ($measures === []) {
            return null;
        }

        $facts = $this->stockFacts($period, $filters);
        $rows = (int) round($facts['negative_rows'] ?? 0);
        $summary = [
            'negative_rows' => $rows,
            'negative_units' => round($facts['negative_units'] ?? 0, 2),
            'negative_value' => round($facts['negative_value'] ?? 0, 2),
        ];

        if ($rows < max(1, (int) $this->layer->checkSetting('negative_stock', 'warn_rows', 1))) {
            return $this->entry('negative_stock', self::PASS, 'none', 'Строк с отрицательным остатком в выборке нет.', $measures, $summary);
        }

        return $this->entry('negative_stock', self::WARN, 'flagged', sprintf(
            'В остатках %d строк с отрицательным количеством (%s ед., на %s): они входят в итог и уменьшают его.',
            $rows,
            number_format($summary['negative_units'], 0, ',', ' '),
            $this->money($summary['negative_value']),
        ), $measures, $summary);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Закупки
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $measures
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>|null
     */
    private function internalSuppliers(array $measures, ?array $period, array $filters): ?array
    {
        $affects = array_values(array_intersect($measures, ['purchase_amount']));
        $names = array_values(array_filter(array_map('strval', (array) $this->layer->checkSetting('internal_suppliers', 'names', [])), static fn (string $name): bool => $name !== ''));

        if ($affects === [] || $names === []) {
            return null;
        }

        $row = $this->clickHouse->readQuery(sprintf(
            'SELECT sum(amount) AS amount_sum, sumIf(amount, supplier IN (%1$s)) AS internal_sum FROM %2$s WHERE %3$s',
            implode(', ', array_map(SqlEscaper::literal(...), $names)),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_PURCHASES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_PURCHASES, $period, $filters),
        ))[0] ?? [];

        $total = (float) ($row['amount_sum'] ?? 0);
        $internal = (float) ($row['internal_sum'] ?? 0);
        $share = $total > 0 ? $internal / $total : 0.0;
        $facts = ['internal_names' => $names, 'internal_amount' => round($internal, 2), 'total_amount' => round($total, 2), 'internal_share' => round($share, 4)];

        if ($internal <= 0 || $share < (float) $this->layer->checkSetting('internal_suppliers', 'warn_share', 0.01)) {
            return $this->entry('internal_suppliers', self::PASS, 'none', 'Закупок у внутренних поставщиков в выборке нет или их доля ниже порога оговорки.', $affects, $facts);
        }

        return $this->entry('internal_suppliers', self::WARN, 'flagged', sprintf(
            'В закупки входят поставки внутреннего распределительного центра (%s): %s, это %s суммы закупок. Это перемещение внутри компании, а не внешняя закупка; '
                .'внешние закупки — %s.',
            implode(', ', $names),
            $this->money($internal),
            $this->percent($share),
            $this->money($total - $internal),
        ), $affects, $facts);
    }

    // -------------------------------------------------------------------------------------------------------------
    // Магазины
    // -------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $dimensions
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array<string, mixed>|null
     */
    private function newStore(array $dimensions, ?array $period, array $filters): ?array
    {
        if ($period === null || ! in_array('warehouse', $dimensions, true)) {
            return null;
        }

        $first = $this->firstSales();

        if ($first === []) {
            return null;
        }

        $minDays = max(1, (int) $this->layer->checkSetting('new_store', 'min_days', 90));
        $gapDays = max(0, (int) $this->layer->checkSetting('new_store', 'gap_days', 7));
        $end = substr($period['end'], 0, 10);
        $martStart = min($first);
        $knownBefore = (new DateTimeImmutable($martStart))->modify('+'.$gapDays.' days')->format('Y-m-d');
        $asked = $this->askedStores($filters);
        $new = [];

        foreach ($first as $store => $date) {
            if ($date <= $knownBefore || $date > $end || ($asked !== null && ! in_array($store, $asked, true))) {
                continue;
            }

            $age = (int) (new DateTimeImmutable($date))->diff(new DateTimeImmutable($end))->days + 1;

            if ($age < $minDays) {
                $new[] = ['store' => $store, 'first_sale' => $date, 'days' => $age];
            }
        }

        if ($new === []) {
            return $this->entry('new_store', self::PASS, 'none', 'Недавно открытых магазинов среди магазинов выборки нет.', ['revenue'], ['new_stores' => []]);
        }

        usort($new, static fn (array $a, array $b): int => $b['first_sale'] <=> $a['first_sale']);
        $named = array_map(static fn (array $store): string => sprintf('%s (первая продажа %s)', $store['store'], $store['first_sale']), array_slice($new, 0, 5));

        return $this->entry('new_store', self::WARN, 'flagged', sprintf(
            'Среди магазинов есть открытые меньше %d дней назад к концу периода: %s%s. У них нет полного периода истории, и сравнивать их с остальными по выручке нельзя.',
            $minDays,
            implode('; ', $named),
            count($new) > 5 ? sprintf(' и ещё %d', count($new) - 5) : '',
        ), ['revenue'], ['new_stores' => $new]);
    }

    /**
     * Первая дата продаж каждого магазина в области доступа пользователя: магазин => дата.
     *
     * @return array<string, string>
     */
    private function firstSales(): array
    {
        return Cache::remember(
            'analytics:checks:first-sales:'.AccessScope::active()->hash,
            self::FIRST_SALES_TTL_SECONDS,
            function (): array {
                $rows = $this->clickHouse->readQuery(sprintf(
                    'SELECT warehouse, min(date) AS first_date FROM %s WHERE %s AND warehouse != %s GROUP BY warehouse',
                    $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
                    $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, null, []),
                    SqlEscaper::literal(''),
                ));

                $first = [];

                foreach ($rows as $row) {
                    $store = (string) ($row['warehouse'] ?? '');
                    $date = substr((string) ($row['first_date'] ?? ''), 0, 10);

                    if ($store !== '' && $date !== '') {
                        $first[$store] = $date;
                    }
                }

                return $first;
            },
        );
    }

    /**
     * Магазины, названные в отборе запроса; null — отбор по магазинам не задан.
     *
     * @param  list<AnalyticsFilter>  $filters
     * @return list<string>|null
     */
    private function askedStores(array $filters): ?array
    {
        foreach ($filters as $filter) {
            if ($filter->column === 'warehouse' && in_array($filter->operator, ['eq', 'in'], true)) {
                return array_values(array_map('strval', $filter->values));
            }
        }

        return null;
    }

    // -------------------------------------------------------------------------------------------------------------
    // Общее
    // -------------------------------------------------------------------------------------------------------------

    /**
     * Статус по доле искажённого: ниже порога оговорки — pass, от порога отказа — fail, между ними — warn.
     */
    private function byShare(string $id, float $share): string
    {
        $fail = (float) $this->layer->checkSetting($id, 'fail_share', 1.0);
        $warn = (float) $this->layer->checkSetting($id, 'warn_share', 0.0);

        if ($share >= $fail) {
            return self::FAIL;
        }

        return $share >= $warn ? self::WARN : self::PASS;
    }

    /**
     * @param  list<string>  $affects
     * @param  array<string, mixed>  $facts
     * @return array{id: string, status: string, handled: string, detail: string, affects: list<string>, severity: string, blocks_conclusion: bool, facts: array<string, mixed>}
     */
    private function entry(string $id, string $status, string $handled, string $detail, array $affects, array $facts): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'handled' => $handled,
            'detail' => $detail,
            'affects' => array_values($affects),
            'severity' => (string) $this->layer->checkSetting($id, 'severity', 'warns'),
            'blocks_conclusion' => $this->layer->checkBlocksConclusion($id),
            'facts' => $facts,
        ];
    }

    /**
     * Проверку провести не удалось: об этом говорится прямо, а не молчанием «всё в порядке».
     *
     * @param  list<string>  $measures
     * @return array{id: string, status: string, handled: string, detail: string, affects: list<string>, severity: string, blocks_conclusion: bool, facts: array<string, mixed>}
     */
    private function unverified(string $id, array $measures, DataSourceUnavailableException $e): array
    {
        return $this->entry($id, self::WARN, 'none', sprintf(
            'Проверка «%s» не проведена: источник данных не ответил (%s). Не говори, что данные проверены.',
            $id,
            $e->reason(),
        ), $measures, ['unverified' => true]);
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ').Currency::suffix();
    }

    private function percent(float $share): string
    {
        return number_format($share * 100, 1, ',', ' ').' %';
    }
}
