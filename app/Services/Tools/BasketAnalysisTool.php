<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;

/**
 * Анализ состава чека: с чем товар покупают вместе и что с ним
 * взаимоисключается.
 *
 * Витрина хранит номер документа продажи, то есть состав корзины. Это
 * единственный след поведения покупателя в учётных данных: всё остальное
 * говорит лишь о том, что было куплено, а чек показывает, что было куплено
 * ВМЕСТЕ — то есть в рамках одного решения.
 *
 * Два режима отвечают на разные вопросы:
 *
 *  - together: с чем товар попадает в один чек. Высокий lift означает, что
 *    пара встречается чаще случайного совпадения. Лимонад со снеками —
 *    повод потребления, лимонад с водой и крупой — закупка впрок.
 *
 *  - exclusive: товары той же категории, которые в один чек с целевым
 *    попадают РЕЖЕ случайного (lift < 1). Берут либо одно, либо другое —
 *    это признак того, что позиции конкурируют за один и тот же выбор.
 *
 * Чего инструмент НЕ делает и о чём сообщает в каждом ответе: он не
 * показывает, чем товар заменяют при отсутствии на полке. Для этого нужна
 * история остатков, а витрина хранит только текущий срез. Взаимоисключение
 * в чеке — признак конкуренции позиций, а не доказанное замещение, и выдавать
 * одно за другое нельзя.
 *
 * Все меры (поддержка, достоверность, lift) считает приложение; языковой
 * модели остаётся изложить результат.
 */
final class BasketAnalysisTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /** Сколько товаров-соседей рассматривать до отбора по значимости. */
    private const MAX_PARTNERS = 300;

    /**
     * Минимальное число совместных чеков, ниже которого пара не показывается.
     *
     * Две случайные встречи в чеке не значат ничего, но выглядят как
     * закономерность, если их показать в отчёте.
     */
    private const MIN_BASKETS_TOGETHER = 3;

    /**
     * Доля пустых номеров документов, выше которой анализ чеков невозможен.
     *
     * Если выгрузка не заполняет document_id, все строки сливаются в одну
     * корзину, и любая пара товаров выглядит «купленной вместе». Такой
     * результат хуже отсутствия ответа, поэтому он не выдаётся вовсе.
     */
    private const MAX_EMPTY_DOCUMENT_SHARE = 20.0;

    /**
     * Целевой товар называет пользователь, а не модель.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['query', 'sku', 'category', 'other_category', 'warehouse'];
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'basket_analysis',
            description: 'Анализ состава чеков: с какими товарами выбранный товар или группа '
                .'попадает в одну покупку (режим together) и какие позиции той же категории '
                .'с ним взаимоисключаются, то есть конкурируют за один выбор (режим exclusive). '
                .'Отвечает на вопросы «с чем это берут», «что берут вместо», «какие товары '
                .'конкурируют между собой», «что докладывают в корзину». Считает поддержку, '
                .'достоверность и lift — во сколько раз пара встречается чаще случайного совпадения. '
                .'ВАЖНО: это состав фактических покупок, а не причина выбора и не доказанное '
                .'замещение при отсутствии товара на полке — так и говори в ответе.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'mode' => [
                        'type' => 'string',
                        'description' => 'together — с чем покупают вместе выбранный товар (по умолчанию); '
                            .'exclusive — какие позиции категории конкурируют с ним; '
                            .'top_pairs — самые частые пары по всему ассортименту, товар называть не нужно. '
                            .'Режим top_pairs отвечает на вопрос «какие товары чаще всего покупают вместе» '
                            .'вообще, без названного товара.',
                        'enum' => ['together', 'exclusive', 'top_pairs', 'intersection', 'difference'],
                    ],
                    'query' => [
                        'type' => 'string',
                        'description' => 'Слово в наименовании, задающее целевую группу: «лимонад», «сок». '
                            .'Поиск регистронезависимый по вхождению.',
                    ],
                    'other_category' => ['type' => 'string', 'description' => 'Вторая точная категория. Для intersection обе в чеке, для difference первая без второй.'],
                    'partner_dimension' => ['type' => 'string', 'enum' => ['category', 'product_name'], 'description' => 'Группировка сопутствующих покупок.'],
                    'order_by' => [
                        'type' => 'string',
                        'enum' => ['lift', 'baskets_together'],
                        'description' => 'В режиме together сортировать по силе связи или по числу разных общих чеков.',
                    ],
                    'sku' => [
                        'type' => 'string',
                        'description' => 'Артикул конкретного товара. Точное значение — через resolve_entity.',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Точное название категории. Узнай его через describe_data — не угадывай.',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним магазином. Точное название — через describe_data.',
                    ],
                    'warehouses' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Ограничить несколькими магазинами сразу — магазинами города или формата.',
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период анализа. По умолчанию last_90_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько пар вернуть (по умолчанию 15).',
                        'minimum' => 1,
                        'maximum' => 50,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments, $user): array {
            $mode = (string) ($arguments['mode'] ?? 'together');

            if (! in_array($mode, ['together', 'exclusive', 'top_pairs', 'intersection', 'difference'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'неизвестная операция над чеками',
                );
            }

            // Пары по всему ассортименту целевого товара не имеют — и не
            // должны его требовать. Живой вопрос «какие товары чаще всего
            // покупают вместе» получал отказ «нужно указать целевой товар»,
            // хотя номер чека стоит в каждой строке продаж и пары считаются.
            if ($mode === 'top_pairs') {
                $period = $this->periodFor($arguments);

                return $this->topPairs(
                    $this->scopeCondition($arguments, $period),
                    $period,
                    $arguments,
                    $user,
                );
            }

            $target = $this->targetCondition($arguments);
            $period = $this->periodFor($arguments);
            $scope = $this->scopeCondition($arguments, $period);

            $scope .= AccessScope::andCondition(AnalyticsSchema::TABLE_SALES);
            if (in_array($mode, ['intersection', 'difference'], true)) {
                return $this->categoryCounts($arguments, $scope, $period, $mode);
            }

            $baskets = $this->basketCounts($scope, $target);

            if ($baskets['documents_usable'] === false) {
                return $this->error(
                    'Анализ чеков невозможен: в выгрузке не заполнен номер документа продажи '
                        .'(document_id), поэтому отделить одну покупку от другой нельзя. '
                        .'Требуется доработка выгрузки из 1С.',
                    'baskets_unavailable',
                );
            }

            if ($baskets['target_baskets'] === 0) {
                return $this->success([
                    'found' => false,
                    'mode' => $mode,
                    'selection' => $this->selectionDescription($arguments),
                    'conclusion' => isset($arguments['query']) && ! isset($arguments['sku'])
                        ? 'По переданному фрагменту названия чеков не найдено. Проверь написание товара или категории через resolve_entity и повтори с точным sku или category. Не описывай корзину по памяти.'
                        : 'За период нет ни одного чека с этим товаром. Сообщи об отсутствии продаж и не описывай корзину по памяти.',
                ] + $this->sourceMeta($period), 'Чеков с этим товаром нет');
            }

            $found = $this->pairs($scope, $target, $baskets, $mode, $arguments);
            $pairs = $found['pairs'];
            $considered = $found['considered'];
            $limit = $this->rowLimit($user, $arguments['limit'] ?? null, 15, 50);

            $shown = array_slice($pairs, 0, $limit);
            $ranking = ($arguments['partner_dimension'] ?? '') === 'category' && $mode === 'together' && ($arguments['order_by'] ?? '') === 'baskets_together';
            $rows = array_map(static fn (array $pair): array => ['category' => $pair['partner'], 'receipt_count' => $pair['baskets_together']], $shown);

            return $this->success([
                'found' => $pairs !== [],
                'mode' => $mode,
                'selection' => $this->selectionDescription($arguments),
                'baskets' => [
                    'total_in_period' => $baskets['total_baskets'],
                    'with_target' => $baskets['target_baskets'],
                    'target_share_percent' => Metrics::share(
                        (float) $baskets['target_baskets'],
                        (float) $baskets['total_baskets'],
                    ),
                ],
                'min_baskets_together' => $mode === 'together' && ($arguments['order_by'] ?? '') === 'baskets_together' ? 1 : self::MIN_BASKETS_TOGETHER,
                'pairs_found' => count($pairs),
                'partners_considered' => $considered,
                'partners_limit' => self::MAX_PARTNERS,
                'pairs' => $shown,
                ...($ranking ? ['rows' => $rows, 'row_count' => count($rows), 'dimensions' => ['category']] : []),
                'method_note' => $this->methodNote($mode),
                'conclusion' => $pairs !== [] && $mode === 'together' && ($arguments['order_by'] ?? '') === 'baskets_together'
                    ? implode(' ', array_map(static fn (array $pair): string => sprintf('«%s» — %d общих чеков.', $pair['partner'], $pair['baskets_together']), array_slice($pairs, 0, $limit)))
                    : $this->conclusion($mode, $pairs, $baskets, $considered),
            ] + $this->sourceMeta($period), $this->summary($mode, count($pairs)));
        });
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @param  array<string,mixed>  $period
     * @return array<string,mixed>
     */
    private function categoryCounts(array $arguments, string $scope, array $period, string $mode): array
    {
        $a = $this->stringOrNull($arguments['category'] ?? null);
        $b = $this->stringOrNull($arguments['other_category'] ?? null);
        if ($a === null || $b === null || $a === $b || isset($arguments['sku']) || isset($arguments['query'])) {
            throw InvalidAnalyticsQueryException::invalidFilter('Укажите две разные категории без отбора по товару.');
        }
        $allowed = CategoryScope::active();
        if ($allowed !== null && array_diff([$a, $b], $allowed) !== []) {
            return $this->error('Нет доступа к одной из запрошенных категорий.', 'access_denied');
        }
        $left = SqlEscaper::literal($a);
        $right = SqlEscaper::literal($b);
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
        $sql = 'SELECT countIf(has_a AND has_b) AS both_count, countIf(has_a AND NOT has_b) AS only_count, '
            ."countIf(has_b) AS b_count, countIf(document_id = '') AS missing_id FROM "
            ."(SELECT document_id, countIf(category = $left) > 0 AS has_a, countIf(category = $right) > 0 AS has_b "
            ."FROM $table WHERE $scope AND category IN ($left, $right) GROUP BY document_id)";
        $row = $this->fetch($sql)[0] ?? [];
        if (! isset($row['both_count'], $row['only_count'], $row['b_count'], $row['missing_id']) || (int) $row['missing_id'] > 0) {
            return $this->error('Невозможно проверить состав чеков по номерам документов.', 'baskets_unavailable');
        }
        if ((int) $row['b_count'] === 0 || (int) $row['both_count'] + (int) $row['only_count'] === 0) {
            return $this->error('Уточните категории и период. Для одной из категорий нет подтверждённых чеков в этом отборе.', 'clarification_needed');
        }
        $count = (int) $row[$mode === 'intersection' ? 'both_count' : 'only_count'];
        $label = "«{$a}»".($mode === 'intersection' ? ' и ' : ' без ')."«{$b}»";
        $conclusion = "Уникальных чеков ($label) — $count.";

        return $this->success(['mode' => $mode, 'found' => true, 'selection' => ['category' => $a, 'other_category' => $b],
            'label' => $label, 'receipt_count' => $count, 'conclusion' => $conclusion,
            'row_count' => 1, 'rows' => [['receipt_count' => $count]], 'status' => $count === 0 ? 'ok_zero' : 'ok'] + $this->sourceMeta($period), $conclusion);
    }

    /**
     * Самые частые пары товаров по всему ассортименту.
     *
     * Пара считается один раз: условие `a < b` по наименованию отсекает
     * и зеркальную пару, и товар в паре с самим собой.
     *
     * Меры связи те же, что и в режиме together, — поддержка, достоверность
     * и lift, — и берутся они из тех же чеков. Lift здесь особенно нужен:
     * без него в верх рейтинга попадают просто два самых ходовых товара,
     * которые встречаются вместе часто лишь потому, что встречаются часто
     * вообще.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function topPairs(string $scope, array $period, array $arguments, ?User $user): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
        $baskets = $this->basketCounts($scope, '1 = 1');

        if ($baskets['documents_usable'] === false) {
            return $this->error(
                'Анализ чеков невозможен: в выгрузке не заполнен номер документа продажи '
                    .'(document_id), поэтому отделить одну покупку от другой нельзя. '
                    .'Требуется доработка выгрузки из 1С.',
                'baskets_unavailable',
            );
        }

        $limit = $this->rowLimit($user, $arguments['limit'] ?? null, 15, 50);

        // Псевдонимы не повторяют имён колонок: повтор ClickHouse разбирает
        // как обращение к колонке и отвечает ILLEGAL_AGGREGATION, а клиент
        // превращает эту ошибку в пустой результат.
        $rows = $this->fetch(sprintf(
            'SELECT a.product_name AS item_a, b.product_name AS item_b, '
                .'uniqExact(a.document_id) AS pair_baskets '
                .'FROM %1$s AS a INNER JOIN %1$s AS b ON a.document_id = b.document_id '
                .'WHERE (%2$s) AND a.document_id != %3$s AND a.product_name < b.product_name '
                .'GROUP BY item_a, item_b HAVING pair_baskets >= %4$d '
                .'ORDER BY pair_baskets DESC LIMIT %5$d',
            $table,
            $this->prefixed($scope, 'a').' AND '.$this->prefixed($scope, 'b'),
            SqlEscaper::literal(''),
            self::MIN_BASKETS_TOGETHER,
            $limit,
        ));

        $itemBaskets = $this->basketsPerItem($scope);
        $total = $baskets['total_baskets'];
        $pairs = [];

        foreach ($rows as $row) {
            $itemA = (string) ($row['item_a'] ?? '');
            $itemB = (string) ($row['item_b'] ?? '');
            $together = (int) $this->floatOrZero($row['pair_baskets'] ?? null);
            $countA = $itemBaskets[$itemA] ?? 0;
            $countB = $itemBaskets[$itemB] ?? 0;

            if ($itemA === '' || $itemB === '') {
                continue;
            }

            // Пара остаётся в ответе, даже если счётчик по товару не нашёлся:
            // число общих чеков посчитано и верно само по себе. Молча выкинуть
            // строку значило бы занизить перечень без единого следа — а
            // неизвестный lift честнее показать как неизвестный.
            $known = $countA > 0 && $countB > 0 && $total > 0;
            $expected = $known ? ($countA / $total) * ($countB / $total) * $total : 0.0;

            $pairs[] = [
                'item_a' => $itemA,
                'item_b' => $itemB,
                'baskets_together' => $together,
                'baskets_with_a' => $countA,
                'baskets_with_b' => $countB,
                'support_percent' => $total > 0 ? Metrics::share((float) $together, (float) $total) : null,
                'confidence_a_to_b_percent' => $countA > 0
                    ? Metrics::share((float) $together, (float) $countA)
                    : null,
                'lift' => $known && $expected > 0 ? Metrics::round($together / $expected, 2) : null,
            ];
        }

        return $this->success([
            'found' => $pairs !== [],
            'mode' => 'top_pairs',
            'selection' => 'весь ассортимент за период',
            'baskets' => ['total_in_period' => $total],
            'min_baskets_together' => self::MIN_BASKETS_TOGETHER,
            'pairs_found' => count($pairs),
            'pairs' => $pairs,
            'method_note' => 'Пары упорядочены по числу общих чеков. lift — во сколько раз пара '
                .'встречается чаще случайного совпадения; при lift около единицы товары просто '
                .'популярны по отдельности, а не связаны.',
            'conclusion' => $pairs === []
                ? 'За период нет ни одной пары, встретившейся в достаточном числе чеков. '
                    .'Это достоверный результат: сообщи об этом и не описывай корзину по памяти.'
                : sprintf(
                    'Самая частая пара — «%s» и «%s»: %d общих чеков из %d (lift %s). Всего пар в ответе: %d.',
                    $pairs[0]['item_a'],
                    $pairs[0]['item_b'],
                    $pairs[0]['baskets_together'],
                    $total,
                    $pairs[0]['lift'] ?? '—',
                    count($pairs),
                ),
            'answer_guidance' => 'Совместная покупка — это связь, а не причина. Не обещай прироста '
                .'продаж от перестановки товаров на полке: данных о том, что будет после '
                .'перестановки, в системе нет.',
        ] + $this->sourceMeta($period), 'Частые пары по составу чеков');
    }

    /**
     * Сколько чеков содержит каждое наименование.
     *
     * Нужен для lift: без числа чеков по каждому товару частая пара
     * неотличима от пары двух самых ходовых товаров.
     *
     * @return array<string, int>
     */
    private function basketsPerItem(string $scope): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT product_name AS item, uniqExact(document_id) AS item_baskets FROM %s WHERE %s '
                .'GROUP BY item ORDER BY item_baskets DESC LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $scope,
            self::MAX_PARTNERS,
        ));

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) ($row['item'] ?? '')] = (int) $this->floatOrZero($row['item_baskets'] ?? null);
        }

        return $counts;
    }

    /**
     * Приписать псевдоним таблицы к колонкам условия отбора.
     *
     * Самосоединение требует различать стороны: без псевдонима ClickHouse
     * не знает, к какой из двух копий таблицы относится `date`.
     */
    private function prefixed(string $condition, string $alias): string
    {
        return (string) preg_replace(
            '/(?<![\w.])(date|warehouse|category|sku|product_name|document_id)(?![\w.])/u',
            $alias.'.$1',
            $condition,
        );
    }

    /**
     * Условие, выделяющее целевой товар или группу.
     *
     * Пустой отбор недопустим: без него «целевым» становится весь ассортимент,
     * и любая пара товаров оказывается связанной сама с собой.
     */
    private function targetCondition(array $arguments): string
    {
        $conditions = [];

        $sku = $this->stringOrNull($arguments['sku'] ?? null);
        $query = $this->stringOrNull($arguments['query'] ?? null);
        $category = $this->stringOrNull($arguments['category'] ?? null);

        if ($sku !== null) {
            $conditions[] = 'sku = '.SqlEscaper::literal($sku);
        }

        if ($query !== null) {
            $conditions[] = 'positionCaseInsensitiveUTF8(product_name, '.SqlEscaper::literal($query).') > 0';
        }

        if ($category !== null) {
            $conditions[] = 'category = '.SqlEscaper::literal($category);
        }

        if ($conditions === []) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                'нужно указать целевой товар или группу: sku, query или category',
            );
        }

        return '('.implode(' AND ', $conditions).')';
    }

    /**
     * Общее ограничение выборки: период и, при необходимости, магазин.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function scopeCondition(array $arguments, array $period): string
    {
        $conditions = [
            "date >= '".SqlEscaper::date($period['start'])."'",
            "date <= '".SqlEscaper::date($period['end'])."'",
        ];

        $warehouseCondition = $this->warehouseCondition($arguments);

        if ($warehouseCondition !== null) {
            $conditions[] = $warehouseCondition;
        }

        return implode(' AND ', $conditions);
    }

    /**
     * Сколько всего чеков за период и сколько из них содержат целевой товар.
     *
     * Заодно проверяется пригодность самих чеков: доля пустых номеров
     * документов считается здесь, до любых выводов о парах.
     *
     * @return array{total_baskets: int, target_baskets: int, documents_usable: bool}
     */
    private function basketCounts(string $scope, string $target): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        $rows = $this->fetch(sprintf(
            'SELECT uniqExact(document_id) AS total_baskets, '
                .'uniqExactIf(document_id, %s) AS target_baskets, '
                .'countIf(document_id = %s) AS empty_rows, count() AS total_rows '
                .'FROM %s WHERE %s',
            $target,
            SqlEscaper::literal(''),
            $table,
            $scope,
        ));

        $row = $rows[0] ?? [];
        $totalRows = (int) $this->floatOrZero($row['total_rows'] ?? null);
        $emptyRows = (int) $this->floatOrZero($row['empty_rows'] ?? null);

        $emptyShare = $totalRows > 0 ? 100 * $emptyRows / $totalRows : 100.0;

        return [
            'total_baskets' => (int) $this->floatOrZero($row['total_baskets'] ?? null),
            'target_baskets' => (int) $this->floatOrZero($row['target_baskets'] ?? null),
            'documents_usable' => $totalRows > 0 && $emptyShare <= self::MAX_EMPTY_DOCUMENT_SHARE,
        ];
    }

    /**
     * Пары «целевой товар — сосед по чеку» с мерами связи.
     *
     * @param  array{total_baskets: int, target_baskets: int, documents_usable: bool}  $baskets
     * @return array{pairs: list<array<string, mixed>>, considered: int}
     */
    private function pairs(string $scope, string $target, array $baskets, string $mode, array $arguments): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);

        // В режиме exclusive рассматриваются только позиции той же категории:
        // конкурировать за один выбор могут лишь сопоставимые товары.
        $partnerScope = $scope;

        if ($mode === 'exclusive') {
            $partnerScope .= ' AND category IN (SELECT DISTINCT category FROM '
                .$table.' WHERE '.$scope.' AND '.$target.')';
        }

        // Соседи считаются одним проходом: сколько чеков с товаром всего и
        // сколько из них пересекается с целевыми. Два отдельных запроса дали бы
        // разные множества при параллельной выгрузке.
        //
        // Категория соседа называется partner_category, а не category: при
        // отборе целевой группы по категории условие WHERE ... NOT (category =
        // '...') разрешалось ClickHouse в псевдоним any(category) и запрос
        // падал с ILLEGAL_AGGREGATION. Разбор чеков по категории не работал
        // вовсе — «с чем берут напитки» отвечалось «витрина недоступна».
        $byFrequency = $mode === 'together' && ($arguments['order_by'] ?? '') === 'baskets_together';
        $sql = sprintf(
            'WITH target_docs AS (SELECT DISTINCT document_id FROM %1$s WHERE %2$s AND %3$s) '
            .(($arguments['partner_dimension'] ?? '') === 'category'
                ? "SELECT category AS partner, '' AS partner_sku, any(category) AS partner_category, "
                : 'SELECT product_name AS partner, any(sku) AS partner_sku, any(category) AS partner_category, ')
                .'uniqExact(document_id) AS partner_baskets, '
                .'uniqExactIf(document_id, document_id IN (SELECT document_id FROM target_docs)) AS together '
                .'FROM %1$s WHERE %4$s AND NOT %3$s '
                .'GROUP BY partner HAVING partner_baskets > 0 '
                .'ORDER BY '.($byFrequency ? 'together DESC, partner ASC' : 'partner_baskets DESC').' LIMIT %5$d',
            $table,
            $scope,
            $target,
            $partnerScope,
            self::MAX_PARTNERS,
        );

        $pairs = [];
        $considered = 0;

        foreach ($this->fetch($sql) as $row) {
            $considered++;
            $pair = $this->measurePair($row, $baskets);

            if ($pair !== null) {
                $pairs[] = $pair;
            }
        }

        if ($byFrequency) {
            return ['pairs' => array_values(array_filter($pairs, static fn (array $pair): bool => $pair['baskets_together'] > 0)), 'considered' => $considered];
        }

        return ['pairs' => $this->orderForMode($pairs, $mode), 'considered' => $considered];
    }

    /**
     * Меры связи для одной пары.
     *
     * lift = во сколько раз пара встречается чаще, чем встречалась бы при
     * независимом выборе. Единица означает независимость, больше — тяготение
     * друг к другу, меньше — взаимоисключение.
     *
     * @param  array<string, mixed>  $row
     * @param  array{total_baskets: int, target_baskets: int, documents_usable: bool}  $baskets
     * @return array<string, mixed>|null
     */
    private function measurePair(array $row, array $baskets): ?array
    {
        $partner = (string) ($row['partner'] ?? '');
        $together = (int) $this->floatOrZero($row['together'] ?? null);
        $partnerBaskets = (int) $this->floatOrZero($row['partner_baskets'] ?? null);

        if ($partner === '' || $partnerBaskets === 0) {
            return null;
        }

        $total = $baskets['total_baskets'];
        $targetBaskets = $baskets['target_baskets'];

        // Ожидаемое число совместных чеков при независимом выборе.
        $expected = $total > 0
            ? ($targetBaskets * $partnerBaskets) / $total
            : 0.0;

        return [
            'partner' => $partner,
            'sku' => (string) ($row['partner_sku'] ?? ''),
            'category' => (string) ($row['partner_category'] ?? ''),
            'baskets_together' => $together,
            'baskets_with_partner' => $partnerBaskets,
            'baskets_expected' => Metrics::round($expected, 2),
            // Доля всех чеков, где встретилась пара.
            'support_percent' => Metrics::share((float) $together, (float) $total),
            // Доля чеков с целевым товаром, куда попал и сосед.
            'confidence_percent' => Metrics::share((float) $together, (float) $targetBaskets),
            'lift' => $expected > 0 ? Metrics::round($together / $expected, 2) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $pairs
     * @return list<array<string, mixed>>
     */
    private function orderForMode(array $pairs, string $mode): array
    {
        if ($mode === 'exclusive') {
            // Взаимоисключение: пара встречается реже случайного. Требуется
            // при этом достаточная известность обоих товаров, иначе редкость
            // совпадения объясняется редкостью самого товара.
            $pairs = array_values(array_filter(
                $pairs,
                static fn (array $p): bool => $p['lift'] !== null
                    && $p['lift'] < 1.0
                    && $p['baskets_with_partner'] >= self::MIN_BASKETS_TOGETHER,
            ));

            usort($pairs, static fn (array $a, array $b): int => $a['lift'] <=> $b['lift']);

            return $pairs;
        }

        $pairs = array_values(array_filter(
            $pairs,
            static fn (array $p): bool => $p['baskets_together'] >= self::MIN_BASKETS_TOGETHER,
        ));

        // Сортировка по lift, а не по числу совместных чеков: хлеб попадает
        // в каждый второй чек и возглавил бы любой такой список, ничего
        // при этом не объясняя.
        usort($pairs, static function (array $a, array $b): int {
            return ($b['lift'] ?? 0) <=> ($a['lift'] ?? 0);
        });

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, string|null>
     */
    private function selectionDescription(array $arguments): array
    {
        return [
            'sku' => $this->stringOrNull($arguments['sku'] ?? null),
            'query' => $this->stringOrNull($arguments['query'] ?? null),
            'category' => $this->stringOrNull($arguments['category'] ?? null),
            'warehouse' => $this->stringOrNull($arguments['warehouse'] ?? null),
            'warehouses' => $this->warehouseList($arguments) === [] ? null : implode(', ', $this->warehouseList($arguments)),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodFor(array $arguments): array
    {
        $arguments['period'] = $this->stringOrNull($arguments['period'] ?? null)
            ?? ($this->stringOrNull($arguments['period_start'] ?? null) === null ? 'last_90_days' : null);

        return $this->resolvePeriod($arguments);
    }

    private function methodNote(string $mode): string
    {
        $common = 'Показан состав фактических чеков. Lift — во сколько раз пара встречается чаще '
            .'случайного совпадения: 1 означает независимость. ';

        return $common.($mode === 'exclusive'
            ? 'Взаимоисключение в чеке говорит о том, что позиции конкурируют за один выбор. '
                .'Это НЕ доказательство замещения при отсутствии товара на полке: истории остатков '
                .'в витрине нет, и проверить, что покупатель не нашёл нужное, нечем. '
                .'Обязательно оговори это в ответе.'
            : 'Совместная покупка не объясняет причину выбора — она показывает только то, '
                .'что товары попали в одно решение о покупке. Мотивы в системе не фиксируются.');
    }

    /**
     * @param  list<array<string, mixed>>  $pairs
     * @param  array{total_baskets: int, target_baskets: int, documents_usable: bool}  $baskets
     */
    private function conclusion(string $mode, array $pairs, array $baskets, int $considered): string
    {
        if ($pairs === []) {
            return sprintf(
                'Чеков с целевым товаром: %d, но устойчивых пар не найдено (порог — %d совместных чеков). '
                    .'Это достоверный результат: сообщи, что закономерностей в составе корзины не видно.',
                $baskets['target_baskets'],
                self::MIN_BASKETS_TOGETHER,
            );
        }

        $top = $pairs[0];

        if ($mode === 'exclusive') {
            return sprintf(
                'Сильнее всего с целевой позицией конкурирует «%s»: в одном чеке они встречаются '
                    .'в %s раза реже случайного (lift %s). Конкурирующих позиций среди %d самых ходовых соседей по чекам: %d.%s',
                $top['partner'],
                $top['lift'] > 0 ? Metrics::round(1 / $top['lift'], 2) : '—',
                $top['lift'],
                $considered,
                count($pairs),
                $this->consideredNote($considered),
            );
        }

        return sprintf(
            'Чаще всего вместе с целевым товаром берут «%s»: в %s%% чеков с ним (lift %s — '
                .'во столько раз чаще случайного совпадения). Устойчивых пар среди %d самых ходовых соседей по чекам: %d.%s',
            $top['partner'],
            $top['confidence_percent'] ?? '—',
            $top['lift'] ?? '—',
            $considered,
            count($pairs),
            $this->consideredNote($considered),
        );
    }

    private function summary(string $mode, int $count): string
    {
        return $mode === 'exclusive'
            ? sprintf('Конкурирующих позиций найдено: %d', $count)
            : sprintf('Устойчивых пар в чеке найдено: %d', $count);
    }

    /**
     * «Всего пар: 300» было пределом выборки, а не числом пар в данных: соседи берутся среди самых
     * ходовых товаров, и о тех, что вне предела, ответ ничего не знает — это надо сказать.
     */
    private function consideredNote(int $considered): string
    {
        return $considered >= self::MAX_PARTNERS
            ? sprintf(
                ' Это не число всех пар в данных: рассматриваются только %d самых частых в чеках соседей, '
                    .'более редкие в расчёт не входят — называй число как «среди самых ходовых соседей».',
                self::MAX_PARTNERS,
            )
            : '';
    }
}
