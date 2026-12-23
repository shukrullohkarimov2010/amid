<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Support\Currency;
use App\Support\Measures;
use App\Support\SeriesLabels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Сборка панели виджетов по результатам инструментов.
 *
 * Считается здесь, на сервере, детерминированным кодом — как и в самих
 * инструментах. Модель к числам виджетов не допущена: все проверки
 * достоверности работают по тексту ответа и внутрь панели не заглядывают,
 * так что данные, написанные моделью, прошли бы туда без единой проверки.
 * И выглядели бы убедительнее любой фразы.
 *
 * Панель намеренно короткая. Библиотека умеет три десятка виджетов, но
 * вываливать их все на один ответ — не профессиональность, а шум: набор
 * подбирается под форму данных, а не под желание показать всё сразу.
 */
final class WidgetBuilder
{
    /** Сколько KPI-карточек помещается в строку, не мельча. */
    private const MAX_KPI = 4;

    /** Предел виджетов на ответ — для вопросов, которые просят разобрать причины или рассказать подробно. */
    private const MAX_WIDGETS = 20;

    /** Панель простого вопроса: главное, без десятка разборов, о которых не просили. */
    private const SHORT_PANEL = 10;

    /** Вопрос, которому нужны разные срезы данных, а не один ответ. */
    private const WIDE_QUESTION = '/почему|причин|из-за чего|за счёт чего|за счет чего|что повлияло|что тянет|виноват|объясни|расскажи|подробн|разбор|разбер|проанализируй|анализ|все виджеты|всё о|все о/u';

    /** Длина топа: дальше список читается хуже таблицы. */
    private const TOP_LIMIT = 7;

    /** Больше восьми долей в одной полосе неразличимы. */
    private const MAX_SHARES = 8;

    /**
     * Сколько строк рисуется в одном графике-рейтинге: дальше хвост сворачивается в «Остальные».
     * Клиент читает предел из `max_rows` виджета.
     */
    private const CHART_MAX_ROWS = 300;

    /** Карточки размером с число: ставятся в ряд вместе с показателями. */
    private const COMPACT_CARDS = ['kpi', 'kpi-sparkline', 'kpi-delta', 'trend-badge', 'gauge'];

    /**
     * Показатели, которые между замерами не меняются: цена держится, пока её
     * не переоценили, остаток — пока не было движения. Их ряд — ступени,
     * а не плавная линия.
     */
    private const STEPPED_MEASURES = ['price', 'avg_price', 'min_price', 'max_price', 'network_price', 'total_stock', 'available_stock', 'stock_quantity'];

    /**
     * Производные показатели: разница между фактом и ожиданием, изменение цены.
     * На одном полотне с самими величинами они только мешают — свой масштаб
     * и знак; их место в таблице, в водопаде и в диаграмме отклонений.
     */
    private const DERIVED_MEASURES = ['deviation_absolute', 'deviation_percent', 'z_score', 'shortfall', 'price_change', 'price_change_percent', 'change', 'change_percent'];

    /** Ряды «ожидания»: рисуются линией поверх столбцов факта. */
    private const BASELINE_MEASURES = ['expected', 'plan', 'target'];

    /**
     * Инструменты-справочники: «найди товар», «где лежит», «что за магазин».
     *
     * Их ответ — список найденных записей, а не показатель, который можно складывать, сравнивать и
     * разбирать по Парето. На список цен прежде строились «Итого за период», Парето и гистограмма:
     * картинки были, смысла в них не было.
     *
     * @var list<string>
     */
    private const LOOKUP_TOOLS = ['search_products_live', 'search_nomenclature', 'store_directory', 'resolve_entity'];

    /** Сколько найденных записей показывается в таблице. */
    private const LOOKUP_ROWS = 20;

    /** Подписи колонок справочника, которых нет в общем словаре или которые там звучат иначе. */
    private const LOOKUP_TITLES = ['code' => 'Артикул', 'description' => 'Название', 'name' => 'Название', 'unit' => 'Ед. изм.', 'category' => 'Категория', 'price' => 'Цена', 'city' => 'Город', 'format' => 'Формат'];

    /**
     * Какие поля готового итога выносятся на карточки и что под ними
     * написано. Подпись говорит, что число относится ко всей совокупности,
     * а не к показанным строкам, — иначе карточка неотличима от суммы
     * по выборке, которая её и заменила.
     *
     * @var array<string, string>
     */
    private const TOTAL_CARDS = [
        'total_stock' => 'Итого по всем позициям',
        'total_available' => 'Доступно, всего',
        'stock_value' => 'По цене, всего',
        'positions' => 'Всего позиций',
    ];

    /**
     * Как условие отбора читается словами: «сумма чека больше 1 000».
     *
     * @var array<string, string>
     */
    private const FILTER_OPERATORS = [
        'eq' => 'равно',
        'ne' => 'не равно',
        'gt' => 'больше',
        'gte' => 'не меньше',
        'lt' => 'меньше',
        'lte' => 'не больше',
        'in' => 'одно из',
        'not_in' => 'кроме',
        'contains' => 'содержит',
        'word_starts' => 'слово начинается с',
        'words_start' => 'слова начинаются с',
        'starts_with' => 'начинается с',
        'ends_with' => 'оканчивается на',
        'between' => 'в пределах',
    ];

    public function __construct(
        private readonly ChartSpecBuilder $charts = new ChartSpecBuilder,
        private readonly InsightWidgets $insights = new InsightWidgets,
        private readonly ProfessionalWidgets $professional = new ProfessionalWidgets,
        private readonly TopicWidgets $topics = new TopicWidgets,
    ) {}

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    public function build(array $toolCalls, ?string $question = null): array
    {
        // Подписи полей, которые инструмент объявил сам (поля загруженного
        // файла), действуют на всю сборку: и на заголовки виджетов, и на
        // названия рядов, и на заголовки колонок.
        $widgets = $this->withReadableDates(
            Measures::withDeclared($toolCalls, fn (): array => $this->assemble($toolCalls, $this->limitFor($question), RequestedChartType::fromQuestion($question), $question)),
        );

        if (count($toolCalls) === 1 && isset($toolCalls[0]) && $toolCalls[0]->name === 'run_pivot_query' && ($toolCalls[0]->result['success'] ?? false)) {
            $call = $toolCalls[0];
            $data = $call->result['data'] ?? [];
            $row = count($data['rows'] ?? []) === 1 ? $data['rows'][0] : [];
            $metric = array_key_first($data['measures'] ?? []);
            $label = $data['measures'][$metric]['label'] ?? '';
            $dimension = $data['dimensions'][0] ?? '';
            $share = $row['share_of_whole_percent'] ?? (($call->arguments['limit'] ?? null) === 1 ? ($row['share_percent'] ?? null) : null);
            $cards = [];
            foreach ($data['summary_totals'] ?? [] as $key => $value) {
                if (($widgets[0]['type'] ?? null) === 'table' || array_filter($widgets, static fn (array $widget): bool => ($widget['type'] ?? null) === 'kpi' && ($widget['title'] ?? null) === ($data['measures'][$key]['label'] ?? null)
                    && ($widget['value'] ?? null) === $value)) {
                    continue;
                }
                $cards[] = ['type' => 'kpi', 'title' => $data['measures'][$key]['label'], 'caption' => 'Итог за период',
                    'value' => $value, 'unit' => $data['measures'][$key]['unit'] ?? ''];
            }
            $card = null;
            if (isset($data['ratio'], $data['ratio_labels'])) {
                $card = ['title' => 'Отношение показателей', 'caption' => implode(' / ', $data['ratio_labels']), 'value' => $data['ratio']];
            } elseif (isset($row[$metric.'_per_day'])) {
                $card = ['title' => $label.' в среднем за день с продажами', 'value' => $row[$metric.'_per_day'], 'unit' => $data['measures'][$metric]['unit'] ?? ''];
            } elseif (is_numeric($share)) {
                $card = ['title' => 'Доля в итоге', 'caption' => $row[$dimension] ?? $label, 'unit' => '%', 'value' => $share];
            }
            if ($card !== null) {
                $cards[] = ['type' => 'kpi'] + $card;
            }
            if ($cards !== []) {
                $widgets = array_slice([...$cards, ...array_filter($widgets, static fn (array $widget): bool => $widget['type'] !== 'empty')], 0, $this->limitFor($question));
            }
        }

        if (count($toolCalls) === 1 && isset($toolCalls[0])) {
            $call = $toolCalls[0];
            $data = $call->result['data'] ?? [];
            $table = $data['table'] ?? $call->arguments['table'] ?? 'sales';
            if (($call->result['success'] ?? false) && in_array($table, ['sales', 'stock', 'nomenclature'], true)
                && (($call->name === 'describe_data' && ($data['dimension'] ?? null) === 'category')
                    || ($call->name === 'run_pivot_query' && ($data['dimensions'] ?? []) === ['category']))) {
                $detail = ['kind' => 'category-products', 'field' => 'category', 'source' => $table];
                if (! empty($call->arguments['filters'])) {
                    $detail['selection'] = Crypt::encryptString(json_encode(
                        ['category_source' => $table, 'filters' => $call->arguments['filters']], JSON_THROW_ON_ERROR));
                }
                foreach ($widgets as &$widget) {
                    if (in_array('category', $widget['columns'] ?? [], true) || isset($widget['labels'], $widget['datasets'])
                        || ($widget['type'] ?? null) === 'top-list') {
                        $widget['drill'] = $detail;
                    }
                }
                unset($widget);
            }
        }

        if (count($toolCalls) === 1 && ($toolCalls[0]->name ?? '') === 'run_pivot_query') {
            $pivot = $toolCalls[0];
            foreach ($widgets as &$widget) {
                if (! isset($widget['labels'], $widget['datasets'], $widget['label_field']) || isset($widget['rest'])
                    || ! in_array($widget['type'], ['bar', 'hbar', 'grouped-bar', 'stacked-bar', 'line', 'area'], true)) {
                    continue;
                }
                $columns = [$widget['label_field'], ...array_column($widget['datasets'], 'label')];
                $paging = TablePager::describe([$pivot], $widget + ['call_id' => $pivot->id], $columns, count($widget['labels']), 30);
                if ($paging !== null) {
                    $widget['chart_pages'] = $paging;
                }
            }
            unset($widget);
        }
        // Итог, который текст называет главным, обязан быть и на панели: при разрезе рисуются только строки.
        $headline = HeadlineCards::missing($toolCalls, $widgets);

        if ($headline !== []) {
            $widgets = array_slice([...$headline, ...array_filter($widgets, static fn (array $widget): bool => ($widget['type'] ?? null) !== 'empty')], 0, max($this->limitFor($question), count($headline) + 1));
        }

        // У каждого ответа по данным есть хотя бы один виджет: панель не бывает пустой, даже когда строк нет или
        // название не найдено. Прежде «данных нет» и «такого магазина нет» отвечались одним текстом без панели.
        if ($widgets === []) {
            $widgets = $this->fallbackWidgets($toolCalls);
        }

        $this->reportUntranslated($widgets);

        // Знак валюты едет вместе с каждым виджетом: клиент его не знает и
        // не предполагает. Раньше «₽» стоял в самом клиенте, и числа из базы
        // в сомони выходили с рублями.
        $currency = $this->currencyOf($toolCalls);
        $period = $this->hasDistinctWindows($toolCalls) ? null : $this->periodOf($toolCalls);

        // Период едет с каждым виджетом, как и валюта: полоса над панелью берёт его из любого, а у виджета,
        // вынутого из панели (сохранённый ответ, общая ссылка), он остаётся при нём.
        // Пределы для графиков едут с виджетом: меню форм и подпись «показаны первые N» читают их у сервера,
        // своих чисел у клиента нет.
        return array_map(
            static fn (array $widget): array => [...$widget, 'currency' => $currency]
                + ($period !== null ? ['period' => $period] : [])
                + (isset($widget['labels'], $widget['datasets']) ? ['max_slices' => RequestedChartType::MAX_SLICES, 'max_rows' => self::CHART_MAX_ROWS] : []),
            $widgets,
        );
    }

    /**
     * Виджет для ответа, по которому ни один разбор панели ничего не построил.
     *
     * Строки есть — таблица этих строк; строк нет — карточка «данных нет» словами, без нулей. Отказы, уточнения и сбои
     * источника сюда не попадают: вызов без успешного результата панели не получает.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<array<string, mixed>>
     */
    private function fallbackWidgets(array $toolCalls): array
    {
        $call = null;

        foreach (array_reverse($toolCalls) as $candidate) {
            if (($candidate->result['success'] ?? false) === true && is_array($candidate->result['data'] ?? null)
                && in_array($candidate->name, ['run_pivot_query', 'show_receipt', 'analyze_average_check', 'basket_analysis', 'analyze_trend', 'explain_change'], true)) {
                $call = $candidate;

                break;
            }
        }

        if ($call === null) {
            return [];
        }

        $data = $call->result['data'];
        $rows = array_values(array_filter((array) ($data['rows'] ?? []), 'is_array'));
        $hasNumber = array_filter($rows, static fn (array $row): bool => array_filter($row, 'is_numeric') !== []) !== [];

        // Строки без единого числа таблицей не показываются: число не выдумывается, а пустые ячейки читались бы как нули.
        if ($rows !== [] && $hasNumber) {
            $columns = array_slice(array_keys($rows[0]), 0, 6);

            return [[
                'type' => 'table',
                'title' => 'Результат запроса',
                'columns' => $columns,
                'column_titles' => array_combine($columns, array_map(static fn (string $name): string => Measures::title($name), $columns)),
                'units' => [],
                'rows' => array_map(static fn (array $row): array => array_map(static fn (mixed $value): mixed => is_numeric($value) ? round((float) $value, 2) : (is_scalar($value) ? (string) $value : ''), array_intersect_key($row, array_flip($columns))), array_slice($rows, 0, 20)),
                'footer' => null,
            ]];
        }

        $period = is_array($data['period'] ?? null) && is_string($data['period']['label'] ?? null) ? ' за '.$data['period']['label'] : '';

        if (! empty($data['filter_value_not_found'])) {
            return [['type' => 'empty', 'title' => 'Название не найдено в данных', 'caption' => 'Расчёт не выполнялся: такого значения в витрине нет. Проверьте написание названия.', 'hint' => null]];
        }

        return [['type' => 'empty', 'title' => 'Данных нет', 'caption' => 'Запрос выполнен'.$period.': подходящих строк в витрине нет. Это ответ витрины, а не ноль продаж.', 'hint' => null]];
    }

    /**
     * Период данных ответа и границы того, что есть в витрине.
     *
     * Берётся период последнего вызова, который его назвал: дни «с» и «по» из самого результата, а не из вопроса,
     * потому что окно могло сдвинуться к загруженным данным. Границы витрины нужны панели, чтобы ограничить выбор
     * дат и сказать, что запрошенное начало данными не покрыто. Нет периода у результата — нет и полосы:
     * придумывать его по умолчанию нельзя.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{start: string, end: string, label: string|null, data_first: string|null, data_last: string|null}|null
     */
    private function periodOf(array $toolCalls): ?array
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $data = is_array($toolCall->result) && is_array($toolCall->result['data'] ?? null) ? $toolCall->result['data'] : null;
            $period = is_array($data['period'] ?? null) ? $data['period'] : null;
            $start = is_string($period['start'] ?? null) ? substr($period['start'], 0, 10) : '';
            $end = is_string($period['end'] ?? null) ? substr($period['end'], 0, 10) : '';

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) !== 1) {
                continue;
            }

            $first = null;
            $last = is_string($data['data_last_available_date'] ?? null) ? substr($data['data_last_available_date'], 0, 10) : null;

            try {
                $probe = app(DataFreshnessProbe::class);
                $table = $data['table'] ?? 'sales';
                if ($table === 'sales') {
                    $freshness = $probe->probe();
                    $first = is_string($freshness['sales_first_date'] ?? null) ? substr($freshness['sales_first_date'], 0, 10) : null;
                    $last ??= is_string($freshness['sales_last_date'] ?? null) ? substr($freshness['sales_last_date'], 0, 10) : null;
                } elseif (is_string($table)) {
                    $range = $probe->tableRange($table);
                    $first = $range['first'];
                    $last ??= $range['last'];
                }
            } catch (\Throwable) {
                // Границ витрины нет — полоса покажет период без ограничения выбора.
            }

            return [
                'start' => $start,
                'end' => $end,
                'label' => is_string($period['label'] ?? null) && $period['label'] !== '' ? $period['label'] : null,
                'data_first' => $first,
                'data_last' => $last,
            ];
        }

        return null;
    }

    /**
     * Знак валюты данных ответа.
     *
     * Если инструмент назвал валюту сам — берётся она, в том числе «не нашёл»
     * (null): у файла без валюты в шапке знака нет, и рубль по умолчанию
     * приписал бы числам единицу, которой они не имели. Иначе — валюта
     * подключённой базы из её настроек.
     *
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function currencyOf(array $toolCalls): ?string
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $data = is_array($toolCall->result) && is_array($toolCall->result['data'] ?? null) ? $toolCall->result['data'] : null;

            if ($data === null || ! array_key_exists('currency', $data)) {
                continue;
            }

            return is_string($data['currency']) && $data['currency'] !== '' ? Currency::symbol($data['currency']) : null;
        }

        return Currency::connectedSymbol();
    }

    /**
     * Сторож: служебное имя поля на экране — признак того, что подписи нет.
     *
     * Ничего не чинит и панель не ломает: читатель всё равно получит виджет.
     * Но без записи такой случай обнаруживается только глазами, и так оно
     * и вышло — «Лидеры: avg_roznichnaya_cena_rub_0» увидел пользователь.
     *
     * @param  array<int, array<string, mixed>>  $widgets
     */
    private function reportUntranslated(array $widgets): void
    {
        $found = [];

        array_walk_recursive($widgets, static function (mixed $value, mixed $key) use (&$found): void {
            if (in_array($key, ['title', 'caption', 'measure', 'x_label', 'y_label', 'size_label'], true)
                && is_string($value) && Measures::looksLikeIdentifier($value)) {
                $found[$value] = true;
            }
        });

        if ($found !== []) {
            Log::warning('На панели виджетов остались подписи без перевода', ['fields' => array_keys($found)]);
        }
    }

    /**
     * Виджеты ответа «покажи чек»: итог, число подходящих чеков, позиции чека и крупнейшие из них.
     *
     * @param  array<string, mixed>  $data  `data` результата инструмента show_receipt
     * @return list<array<string, mixed>>
     */
    private function receiptWidgets(array $data): array
    {
        $unit = Currency::connected() ?? '';
        $matched = (int) ($data['matched_receipts'] ?? 0);

        if (($data['found'] ?? false) !== true || ($data['receipts'] ?? []) === []) {
            return [['type' => 'kpi', 'title' => 'Подходящих чеков', 'caption' => 'за выбранный период', 'value' => 0]];
        }

        $receipt = $data['receipts'][0];
        $lines = array_values((array) ($receipt['lines'] ?? []));
        $several = count($data['receipts']) > 1;

        // Одна карточка — один чек. Когда чеков несколько (рейтинг «топ 5»), «Сумма чека» была бы суммой только первого,
        // поэтому показывается сколько чеков выведено и сумма всех показанных, а чеки сравниваются списком.
        $widgets = $several
            ? [
                ['type' => 'kpi', 'title' => 'Чеков показано', 'caption' => 'из подходящих за период', 'value' => count($data['receipts'])],
                ['type' => 'kpi', 'title' => 'Подходящих чеков', 'caption' => 'за выбранный период', 'value' => $matched],
                ['type' => 'kpi', 'title' => 'Сумма показанных чеков', 'caption' => 'сумма итогов этих чеков', 'value' => round(array_sum(array_map(static fn (array $row): float => (float) $row['total'], $data['receipts'])), 2), 'unit' => $unit],
            ]
            : [
                ['type' => 'kpi', 'title' => 'Сумма чека', 'caption' => 'Чек '.$receipt['document_id'].' · '.$receipt['store'], 'value' => $receipt['total'], 'unit' => $unit],
                ['type' => 'kpi', 'title' => 'Подходящих чеков', 'caption' => 'за выбранный период', 'value' => $matched],
            ];

        if ($several) {
            $widgets[] = [
                'type' => 'top-list',
                'title' => 'Чеки по сумме',
                'items' => array_map(static fn (array $row): array => ['label' => (string) $row['date'].' · '.$row['store'].' · '.$row['document_id'], 'value' => (float) $row['total']], array_values($data['receipts'])),
            ];
        }

        if ($lines !== []) {
            $widgets[] = [
                'type' => 'table',
                'title' => ($several ? 'Состав первого чека ('.$receipt['document_id'].'): позиций ' : 'Состав чека: позиций ').(int) $receipt['products_total'].($receipt['products_total'] > $receipt['products_shown'] ? ' (показаны первые '.(int) $receipt['products_shown'].')' : ''),
                'columns' => ['position', 'product', 'quantity', 'unit_price', 'revenue'],
                'column_titles' => ['position' => '№', 'product' => 'Товар', 'quantity' => 'Количество, ед.', 'unit_price' => 'Цена за ед. (расчётная)', 'revenue' => 'Сумма'],
                'units' => ['unit_price' => 'money', 'revenue' => 'money'],
                'rows' => array_map(static fn (array $line, int $index): array => [
                    'position' => $index + 1,
                    'product' => (string) $line['product'],
                    'quantity' => (float) $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'revenue' => (float) $line['revenue'],
                ], $lines, array_keys($lines)),
                'footer' => null,
            ];

            $widgets[] = [
                'type' => 'top-list',
                'title' => $several ? 'Крупнейшие позиции первого чека' : 'Крупнейшие позиции чека',
                'items' => array_map(static fn (array $line): array => ['label' => (string) $line['product'], 'value' => (float) $line['revenue']], array_slice($lines, 0, self::TOP_LIMIT)),
            ];
        }

        if (count($data['receipts']) > 1) {
            $widgets[] = [
                'type' => 'table',
                'title' => 'Подходящие чеки',
                'columns' => ['document_id', 'date', 'store', 'positions', 'total'],
                'column_titles' => ['document_id' => 'Чек', 'date' => 'Дата', 'store' => 'Магазин', 'positions' => 'Позиций', 'total' => 'Сумма'],
                'units' => ['total' => 'money'],
                'rows' => array_map(static fn (array $row): array => [
                    'document_id' => (string) $row['document_id'],
                    'date' => (string) $row['date'],
                    'store' => (string) $row['store'],
                    'positions' => (int) $row['products_total'],
                    'total' => (float) $row['total'],
                ], array_values($data['receipts'])),
                'footer' => null,
            ];
        }

        return $widgets;
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<int, array<string, mixed>>
     */
    private function assemble(array $toolCalls, int $limit, ?string $requestedType = null, ?string $question = null): array
    {
        // Показ чека: сумма и число подходящих чеков карточками, позиции чека таблицей и лидеры по сумме. Прежде у ответа
        // «покажи чек» виджетов не было вовсе.
        if (count($toolCalls) === 1 && ($toolCalls[0]->name ?? null) === 'show_receipt' && ($toolCalls[0]->result['success'] ?? false)) {
            return $this->receiptWidgets($toolCalls[0]->result['data'] ?? []);
        }

        if (count($toolCalls) === 1 && ($toolCalls[0]->name ?? null) === 'describe_data' && ($toolCalls[0]->result['success'] ?? false)) {
            $data = $toolCalls[0]->result['data'] ?? [];
            $dimension = $data['dimension'] ?? null;
            if (in_array($dimension, ['category', 'warehouse'], true) && isset($data['count'], $data['values'])) {
                $widgets = [['type' => 'kpi', 'title' => $data['label'], 'value' => $data['count'], 'caption' => $data['scope_label'] ?? 'Справочник']];
                if ($data['values'] !== []) {
                    $counts = $data['product_counts'] ?? [];
                    $widgets[] = [
                        'type' => 'table', 'directory' => true,
                        'title' => $data['label'].($data['truncated'] ? ' (частичный список)' : ''),
                        'columns' => $counts === [] ? [$dimension] : [$dimension, 'product_count'],
                        'column_titles' => [$dimension => $dimension === 'category' ? 'Категория' : 'Склад или магазин', 'product_count' => 'Товаров'],
                        'rows' => array_map(static fn (string $name): array => [$dimension => $name] + (isset($counts[$name]) ? ['product_count' => (int) $counts[$name]] : []), $data['values']),
                    ];
                }

                return $widgets;
            }
        }

        if (count($toolCalls) === 1 && isset($toolCalls[0]) && $toolCalls[0]->name === 'run_pivot_query' && ($toolCalls[0]->result['success'] ?? false)) {
            $data = $toolCalls[0]->result['data'] ?? [];
            $rows = $data['rows'] ?? [];
            if (isset($data['stores_checked'], $data['category'])) {
                if ($rows === []) {
                    return [['type' => 'kpi', 'title' => 'Магазины без продаж категории', 'caption' => $data['category'], 'value' => 0]];
                }

                return [['type' => 'top-list', 'title' => 'Чеки в магазинах без продаж категории «'.$data['category'].'»',
                    'items' => array_map(static fn (array $row): array => ['label' => $row['warehouse'], 'value' => $row['orders_count']], $rows)]];
            }
        }

        if (count($toolCalls) === 1 && isset($toolCalls[0]) && $toolCalls[0]->name === 'basket_analysis' && ($toolCalls[0]->result['success'] ?? false)) {
            $data = $toolCalls[0]->result['data'] ?? [];
            $rows = $data['rows'] ?? [];
            if (isset($rows[0]['receipt_count'])) {
                if (($data['dimensions'] ?? []) === ['category']) {
                    return [['type' => 'top-list', 'title' => 'Совместные чеки по категориям',
                        'items' => array_map(static fn (array $row): array => ['label' => $row['category'], 'value' => $row['receipt_count']], $rows)]];
                }

                return [['type' => 'kpi', 'title' => 'Уникальные чеки', 'caption' => $data['label'], 'value' => $rows[0]['receipt_count']]];
            }
        }

        if (count($toolCalls) === 1 && ($toolCalls[0]->result['data']['status'] ?? null) === 'ok_zero') {
            $zeroCards = $this->singleNumberCards($toolCalls);
            if ($zeroCards !== []) {
                return array_slice($zeroCards, 0, $limit);
            }
        }

        // Сравнение периодов приходит отдельной формой результата — без
        // строк среза. Прежде панель обрывалась здесь, и ответ на вопрос
        // «стало лучше или хуже» оставался без единой карточки.
        $tableRequested = preg_match('/\b(?:таблицей|таблицу|в\s+(?:виде\s+таблицы|таблице)|as\s+a\s+table)\b/iu', (string) $question)
            && ! preg_match('/\b(?:без|не|кроме)\s+(?:в\s+)?таблиц/iu', (string) $question);
        if ($tableRequested && count($toolCalls) === 1) {
            $call = $toolCalls[array_key_first($toolCalls)];
            $data = $call->result['data'] ?? [];
            if ($call->name === 'run_pivot_query' && ($call->result['success'] ?? false)
                && ! empty($data['rows']) && is_array($data['measures'] ?? null) && ! array_is_list($data['measures'])) {
                return $this->windowTable([$data]);
            }
        }
        $pair = $this->pairedWindows($toolCalls, (bool) $tableRequested);
        if ($pair !== []) {
            return array_slice($pair, 0, $limit);
        }
        $lookup = $this->lookupTable($toolCalls);

        if ($lookup !== null) {
            return [$lookup];
        }

        $comparison = $this->comparisonWidgets($toolCalls);
        // Виджеты, привязанные к теме инструмента: матрица ABC × XYZ, шкала
        // доли вернувшихся клиентов, таблица причин недобора.
        $topical = $this->topics->fromToolCalls($toolCalls);
        $chart = $this->charts->build($toolCalls);

        if ($chart === null) {
            // Ответ одним числом («сколько чеков больше 1000») — это карточка, а не пустая панель: пустая оставила бы
            // на экране показатели прошлого ответа за другой период.
            $widgets = array_slice(array_values(array_filter([...$this->singleNumberCards($toolCalls), ...$comparison, ...$topical])), 0, $limit);

            // Инструмент отработал, а показывать нечего: пустое состояние
            // говорит об этом прямо, вместо ответа без единой карточки.
            return $widgets !== [] ? $widgets : $this->topics->emptyState($toolCalls);
        }

        // Все значения равны нулю: кольцо из нулевых долей, «лидеры» с пустыми полосками и
        // сводка «среднее 0» — картинка без содержания, которая выглядит как результат анализа.
        // Честнее сказать об этом словами.
        if ($this->allValuesAreZero($chart)) {
            return [[
                'type' => 'empty',
                'title' => 'Все значения равны нулю',
                'caption' => sprintf('Найдено строк: %d, но по всем показателям значение равно нулю — строить график не из чего.', count($chart['labels'])),
                'hint' => null,
            ]];
        }

        $rows = $this->rowsFrom($chart);
        $measures = array_column($chart['datasets'], 'label');
        // Рейтинг по штукам (order_by=quantity) ведёт количество: график и «лидеры» отражают ту же меру, что и сортировка.
        $rankedBy = $this->rankedBy($toolCalls, $chart);
        $leading = $rankedBy ?? $this->leadingMeasure($chart);

        // Показанные строки — часть совокупности, а не вся она.
        //
        // Перечень товаров отдела приходит урезанным и упорядоченным по
        // артикулу, а не по показателю. Всё, что описывает целое — доли,
        // концентрация, распределение, выбросы, «лидеры», — на такой выборке
        // не просто неточно: оно отвечает не на тот вопрос, и отличить одно
        // от другого читатель карточки не может. Поэтому такие виджеты
        // не строятся вовсе, а оставшиеся честно подписаны выборкой.
        $sampleOf = $chart['sample_of'] ?? null;

        $core = [
            ...$this->kpis($chart),
            ...$this->chartWidgets($chart, $requestedType, $rankedBy),
        ];
        $widgets = $core;

        // Разброс, лидеры, выбросы и распределение считаются по полным шагам ряда: неполный первый
        // месяц окна («33 млн» при 600 в соседних) становился «минимумом» и «выбросом». Сам график,
        // накопленный итог и итоги остаются по всем точкам.
        $analysis = $this->withoutPartialSteps($chart);

        if (($chart['label_is_time'] ?? false) && $leading !== null && $sampleOf === null) {
            $widgets[] = $this->rangeWidget($analysis, $leading);
        }

        if ($leading !== null && count($rows) >= 3 && $sampleOf === null) {
            $widgets[] = $this->topList($analysis, $leading);
        }

        if ($leading !== null && count($rows) <= self::MAX_SHARES && $chart['type'] !== 'doughnut'
            && ($chart['label_is_time'] ?? false) === false && $sampleOf === null) {
            $widgets[] = $this->shareBar($chart, $leading);
        }

        if (count($measures) >= 2) {
            $widgets[] = $this->heatTable($chart, $toolCalls);
        }

        $core = [...$widgets];
        $widgets = [];

        // Разборы, которые не сводятся к «нарисуй ряд как есть»: концентрация,
        // распределение, выбросы, структура. Каждый строится, только если
        // данные его выдерживают, — решение принимает InsightWidgets.
        $widgets = [...$widgets, ...($sampleOf === null ? $this->insights->build($analysis, $leading) : [])];
        // Профессиональные разборы — по тем же правилам, что и соседние:
        // на урезанной выборке они отвечали бы не на тот вопрос.
        $widgets = [...$widgets, ...($sampleOf === null ? $this->professional->build($chart, $leading) : [])];
        $widgets = [...$widgets, ...($sampleOf === null ? $this->topics->fromChart($analysis, $leading) : [])];
        $extras = $widgets;

        // Ряд с пропусками («дни, когда выручка была больше 20 млн») — не непрерывный: «прирост к предыдущему», тренд и сглаживание
        // между далёкими точками сравнивали бы 6-е число с 11-м как соседей.
        if ($this->seriesHasGaps($chart)) {
            $core = $this->withoutStepWidgets($core);
            $extras = $this->withoutStepWidgets($extras);
        }

        $panel = $this->compactCardsFirst($this->withinLimit(
            array_values(array_filter($core)),
            array_values(array_filter([...$topical, ...$comparison])),
            array_values(array_filter($extras)),
            $limit,
        ));

        return $this->withoutStockOverviewForRiskQuestion($toolCalls, $panel, $question);
    }

    /**
     * Вопрос о том, что закончилось или заканчивается, — не обзор запасов всей сети.
     *
     * Ответ «полностью закончившихся нет: 0» сопровождался карточками «Стоимость запаса», «Позиций»
     * и шкалой «Неликвид по сети» — общим обзором склада, не относящимся к вопросу. Остаётся перечень
     * позиций под риском: он и есть ответ на «что заканчивается».
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<int, array<string, mixed>>  $panel
     * @return array<int, array<string, mixed>>
     */
    private function withoutStockOverviewForRiskQuestion(array $toolCalls, array $panel, ?string $question = null): array
    {
        $last = $toolCalls === [] ? null : $toolCalls[array_key_last($toolCalls)];

        if ($last === null || $last->name !== 'inventory_analytics' || ($last->arguments['action'] ?? null) !== 'stockout_risk') {
            return $panel;
        }

        // «Что полностью закончилось» при нуле таких позиций — ответ «нет», и панель говорит то же самое,
        // а не рисует склад по магазинам.
        $outOfStock = $last->result['data']['totals']['out_of_stock_positions'] ?? null;

        if ($outOfStock !== null && (int) $outOfStock === 0 && $question !== null
            && preg_match('/закончил|нулев|нет\s+в\s+наличии|отсутству/u', mb_strtolower($question)) === 1) {
            return [[
                'type' => 'empty',
                'title' => 'Полностью закончившихся позиций нет',
                'caption' => 'Нулевых остатков в данных нет. Позиции, которые скоро закончатся, смотрите отдельным вопросом: «что скоро закончится».',
                'hint' => null,
            ]];
        }

        return array_values(array_filter(
            $panel,
            static fn (array $widget): bool => ! in_array($widget['type'] ?? '', ['kpi', 'gauge'], true),
        ));
    }

    /**
     * Таблица найденных записей для справочного запроса.
     *
     * Строится, только если последний инструмент с записями — справочник. Показываются значения как
     * они пришли: ни итогов, ни долей, ни графиков.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, mixed>|null
     */
    private function lookupTable(array $toolCalls): ?array
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $rows = is_array($toolCall->result) && ($toolCall->result['success'] ?? false) === true
                ? ($toolCall->result['data']['rows'] ?? null)
                : null;

            if (! is_array($rows) || $rows === [] || ! is_array($rows[array_key_first($rows)])) {
                continue;
            }

            if (! in_array($toolCall->name, self::LOOKUP_TOOLS, true)) {
                return null;
            }

            $rows = array_values(array_filter($rows, 'is_array'));
            $snake = static fn (string $key): string => strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key));
            $columns = [];

            foreach ($rows[0] as $key => $value) {
                $name = $snake((string) $key);

                // Служебное (GUID записи, флаги, ключи) читателю ни о чём не говорит.
                if (! is_scalar($value) || preg_match('/^(?:is|has)_|_(?:key|id|ref|guid|uuid)$|^(?:id|guid|uuid|ref)$/', $name) === 1) {
                    continue;
                }

                if (! isset(self::LOOKUP_TITLES[$name]) && Measures::looksLikeIdentifier($name) && Measures::title($name) === $name) {
                    continue;
                }

                $columns[(string) $key] = $name;
            }

            if ($columns === []) {
                return null;
            }

            $columns = array_slice($columns, 0, 6, true);
            $shown = array_slice($rows, 0, self::LOOKUP_ROWS);

            // Инструмент может сказать, сколько записей нашлось всего, а не только вернулось.
            $total = count($rows);

            foreach (['total_found', 'total_rows', 'total_items', 'items_total'] as $key) {
                if (is_numeric($toolCall->result['data'][$key] ?? null) && (int) $toolCall->result['data'][$key] > $total) {
                    $total = (int) $toolCall->result['data'][$key];
                }
            }

            return [
                'type' => 'table',
                'title' => $total > count($shown)
                    ? sprintf('Найдено записей: %d (показано %d)', $total, count($shown))
                    : sprintf('Найдено записей: %d', count($rows)),
                'columns' => array_values($columns),
                'column_titles' => array_map(static fn (string $name): string => self::LOOKUP_TITLES[$name] ?? Measures::title($name), array_combine(array_values($columns), array_values($columns))),
                'units' => Measures::isMoney('price') && in_array('price', $columns, true) ? ['price' => 'money'] : [],
                'rows' => array_map(static function (array $row) use ($columns): array {
                    $out = [];

                    foreach ($columns as $key => $name) {
                        $value = $row[$key] ?? null;
                        $out[$name] = is_numeric($value) && ! in_array($name, ['code', 'article', 'sku'], true) ? round((float) $value, 2) : (string) ($value ?? '');
                    }

                    return $out;
                }, $shown),
                'footer' => null,
            ];
        }

        return null;
    }

    /**
     * Описание графика, в котором ни один показатель не отличается от нуля.
     *
     * @param  array<string, mixed>  $chart
     */
    private function allValuesAreZero(array $chart): bool
    {
        if (($chart['datasets'] ?? []) === []) {
            return false;
        }

        foreach ($chart['datasets'] as $dataset) {
            foreach ($dataset['data'] as $value) {
                if ((float) $value !== 0.0) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Виджеты, которые считают шаг от точки к соседней: без непрерывного ряда они вводят в заблуждение.
     *
     * @var list<string>
     */
    private const STEP_WIDGETS = ['growth-bars', 'momentum', 'trend-line', 'moving-average', 'trend-badge'];

    /**
     * У ряда по времени есть пропущенные шаги: даты идут не подряд (день, неделя, месяц).
     *
     * @param  array<string, mixed>  $chart
     */
    private function seriesHasGaps(array $chart): bool
    {
        if (($chart['label_is_time'] ?? false) !== true) {
            return false;
        }

        // Подписи шага ряда — ISO («2026-09-26») или уже по-русски («26 сентября 2026»): в обоих случаях берётся дата.
        $labels = array_map(fn (mixed $l): string => preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $l) === 1 ? (string) $l : (string) ($this->charts->timeKey((string) $l) ?? ''), $chart['labels'] ?? []);

        if (count($labels) < 3 || array_filter($labels, static fn (string $l): bool => preg_match('/^\d{4}-\d{2}-\d{2}/', $l) !== 1) !== []) {
            return false;
        }

        $days = array_map(static fn (string $l): int => intdiv((int) (new \DateTimeImmutable(substr($l, 0, 10)))->format('U'), 86400), $labels);
        $steps = [];

        for ($i = 1; $i < count($days); $i++) {
            $steps[] = $days[$i] - $days[$i - 1];
        }

        $uniform = count(array_unique($steps)) === 1 && in_array($steps[0], [1, 7], true);
        $monthly = array_filter($labels, static fn (string $l): bool => ! str_ends_with(substr($l, 0, 10), '-01')) === []
            && array_filter($steps, static fn (int $d): bool => $d < 28 || $d > 31) === [];
        $yearly = array_filter($steps, static fn (int $d): bool => $d < 365 || $d > 366) === [];

        return ! ($uniform || $monthly || $yearly);
    }

    /**
     * @param  array<int, array<string, mixed>>  $widgets
     * @return array<int, array<string, mixed>>
     */
    private function withoutStepWidgets(array $widgets): array
    {
        return array_values(array_filter(
            $widgets,
            static fn (array $widget): bool => ! in_array($widget['type'] ?? null, self::STEP_WIDGETS, true),
        ));
    }

    /**
     * Ряд без неполных шагов и без шагов, которые сравнивались с неполным: изменение к неполной неделе — не изменение.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private function withoutChangesOverPartialSteps(array $chart): array
    {
        $partial = array_map('strval', (array) ($chart['partial_labels'] ?? []));

        if ($partial === []) {
            return $chart;
        }

        $labels = array_map('strval', $chart['labels']);
        $order = $this->chronologicalOrder($labels);

        $drop = [];

        foreach ($order as $rank => $index) {
            if (in_array($labels[$index], $partial, true)) {
                $drop[$index] = true;

                if (isset($order[$rank + 1])) {
                    $drop[$order[$rank + 1]] = true;
                }
            }
        }

        $keep = array_values(array_diff(array_keys($labels), array_keys($drop)));

        if ($keep === [] || count($keep) === count($labels)) {
            return $chart;
        }

        $pick = static fn (array $items): array => array_values(array_intersect_key($items, array_flip($keep)));

        return [
            ...$chart,
            'labels' => $pick($chart['labels']),
            'datasets' => array_map(static fn (array $dataset): array => [...$dataset, 'data' => $pick($dataset['data'])], $chart['datasets']),
        ];
    }

    /**
     * Номера шагов ряда в порядке времени: даты «2026-09-07» и «07.09.2026» читаются как даты, прочие подписи остаются в том порядке, в каком пришли.
     *
     * @param  list<string>  $labels
     * @return list<int>
     */
    private function chronologicalOrder(array $labels): array
    {
        $key = static function (string $label, int $index): string {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $label, $m) === 1) {
                return $m[1].$m[2].$m[3];
            }

            if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $label, $m) === 1) {
                return $m[3].$m[2].$m[1];
            }

            return sprintf('%08d', $index);
        };

        $order = array_keys($labels);
        $dated = count(array_filter($labels, static fn (string $label): bool => preg_match('/^(\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4})/', $label) === 1)) === count($labels);

        if ($dated) {
            usort($order, static fn (int $a, int $b): int => $key($labels[$a], $a) <=> $key($labels[$b], $b));
        }

        return $order;
    }

    /**
     * Ряд без неполных шагов — для расчётов, которые сравнивают точки между собой.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private function withoutPartialSteps(array $chart): array
    {
        $partial = array_map('strval', (array) ($chart['partial_labels'] ?? []));

        if ($partial === []) {
            return $chart;
        }

        $keep = array_keys(array_filter(
            array_map('strval', $chart['labels']),
            static fn (string $label): bool => ! in_array($label, $partial, true),
        ));

        if ($keep === [] || count($keep) === count($chart['labels'])) {
            return $chart;
        }

        $pick = static fn (array $items): array => array_values(array_intersect_key($items, array_flip($keep)));

        return [
            ...$chart,
            'labels' => $pick($chart['labels']),
            'datasets' => array_map(static fn (array $dataset): array => [...$dataset, 'data' => $pick($dataset['data'])], $chart['datasets']),
        ];
    }

    /**
     * Даты в подписях — по-русски, а не как в базе.
     *
     * Ось времени приходила как «2025-12-01», лучший месяц — «2025-12-01», подпись под числом —
     * «с 2025-09-01 по 2026-09-01»: машинная запись в интерфейсе, который читает человек. Подпись,
     * которая сама и есть дата, пишется по шагу ряда (месяц — «декабрь 2025», год — «2025», день —
     * «26.09.2026»); дата внутри фразы — «26.09.2026».
     *
     * @param  array<int, array<string, mixed>>  $widgets
     * @return array<int, array<string, mixed>>
     */
    private function withReadableDates(array $widgets): array
    {
        $whole = '/^(\d{4})-(\d{2})-(\d{2})(?: \d{2}:\d{2}:\d{2})?$/';
        $found = [];

        $collect = static function (mixed $value) use (&$collect, &$found, $whole): void {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $collect($item);
                }
            } elseif (is_string($value) && preg_match($whole, $value, $m) === 1) {
                $found[] = $m;
            }
        };
        $collect($widgets);

        $grain = match (true) {
            $found === [] => 'day',
            array_filter($found, static fn (array $m): bool => $m[2] !== '01' || $m[3] !== '01') === [] => 'year',
            array_filter($found, static fn (array $m): bool => $m[3] !== '01') === [] => 'month',
            default => 'day',
        };

        $months = [
            1 => 'январь', 2 => 'февраль', 3 => 'март', 4 => 'апрель', 5 => 'май', 6 => 'июнь',
            7 => 'июль', 8 => 'август', 9 => 'сентябрь', 10 => 'октябрь', 11 => 'ноябрь', 12 => 'декабрь',
        ];

        $convert = static function (mixed $value) use (&$convert, $whole, $grain, $months): mixed {
            if (is_array($value)) {
                return array_map($convert, $value);
            }

            if (! is_string($value)) {
                return $value;
            }

            if (preg_match($whole, $value, $m) === 1) {
                return match ($grain) {
                    'year' => $m[1],
                    'month' => $months[(int) $m[2]].' '.$m[1],
                    default => $m[3].'.'.$m[2].'.'.$m[1],
                };
            }

            return (string) preg_replace('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', '$3.$2.$1', $value);
        };

        return array_values($convert($widgets));
    }

    /**
     * Сколько виджетов уместно в ответе на этот вопрос.
     *
     * Простой вопрос («выручка по категориям», «топ 5») получает короткую панель:
     * на живом прогоне на него приходило до 17 карточек, и нужная терялась среди
     * десятка разборов, о которых не просили. Вопрос-объяснение («почему упала
     * выручка», «расскажи про товар») действительно требует разных срезов, и
     * панель для него шире. Выше предела не бывает ничего.
     */
    private function limitFor(?string $question): int
    {
        if ($question !== null && preg_match(self::WIDE_QUESTION, mb_strtolower($question)) === 1) {
            return self::MAX_WIDGETS;
        }

        return $question === null ? self::MAX_WIDGETS : self::SHORT_PANEL;
    }

    /**
     * Уложить виджеты в предел: сначала то, что строится из самих данных, потом разборы
     * инструмента по теме вопроса (матрица ABC, причины недобора), потом общие.
     *
     * Порядок внутри панели остаётся прежним: отбрасываются хвосты групп, а не
     * перемешиваются карточки.
     *
     * @param  list<array<string, mixed>>  $core
     * @param  list<array<string, mixed>>  $specific
     * @param  list<array<string, mixed>>  $extras
     * @return list<array<string, mixed>>
     */
    private function withinLimit(array $core, array $specific, array $extras, int $limit): array
    {
        $room = max(0, $limit - count($core));
        $specific = array_slice($specific, 0, $room);
        $extras = array_slice($extras, 0, max(0, $room - count($specific)));

        return array_slice([...$core, ...$extras, ...$specific], 0, $limit);
    }

    /**
     * Компактные карточки — в начало панели, в порядке появления.
     *
     * Значок динамики и шкала доли строятся уже после графиков, но читаются
     * вместе с числами: рядом с ними, а не под пятым графиком.
     *
     * @param  list<array<string, mixed>>  $widgets
     * @return list<array<string, mixed>>
     */
    private function compactCardsFirst(array $widgets): array
    {
        $compact = array_values(array_filter($widgets, static fn (array $widget): bool => in_array($widget['type'], self::COMPACT_CARDS, true)));
        $rest = array_values(array_filter($widgets, static fn (array $widget): bool => ! in_array($widget['type'], self::COMPACT_CARDS, true)));

        return [...$compact, ...$rest];
    }

    /**
     * Виджеты сравнения периодов.
     *
     * Строятся не по срезу, а по результату инструмента сравнения: в срезе
     * прошлого периода нет вовсе, а вычислять его на клиенте означало бы
     * завести в системе второй источник чисел.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<array<string, mixed>>
     */
    private function comparisonWidgets(array $toolCalls): array
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $data = is_array($toolCall->result) ? ($toolCall->result['data'] ?? null) : null;

            if (! is_array($data)) {
                continue;
            }

            $widgets = $this->insights->fromComparison($data);

            if ($widgets !== []) {
                return $widgets;
            }
        }

        return [];
    }

    /**
     * Строки, восстановленные из описания графика.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsFrom(array $chart): array
    {
        $rows = [];

        foreach ($chart['labels'] as $i => $label) {
            $row = [$chart['label_field'] => $label];

            foreach ($chart['datasets'] as $dataset) {
                $row[$dataset['label']] = $dataset['data'][$i] ?? 0;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Мера, по которой инструмент отсортировал рейтинг (order_by), если она есть среди показателей графика.
     *
     * Только для штук: у выручки и так первое место, а прочие меры порядка панели не меняют.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<string, mixed>  $chart
     */
    private function rankedBy(array $toolCalls, array $chart): ?string
    {
        $last = $toolCalls === [] ? null : $toolCalls[array_key_last($toolCalls)];
        $orderBy = $last?->arguments['order_by'] ?? null;

        if ($orderBy !== 'quantity' || ! in_array('quantity', array_column($chart['datasets'], 'label'), true)) {
            return null;
        }

        return 'quantity';
    }

    /**
     * Показатель, вокруг которого строится панель.
     *
     * Выручка важнее прибыли, прибыль важнее количества — но список не
     * обязателен: если ни одного знакомого имени нет, берётся первый
     * попавшийся, и панель всё равно собирается.
     */
    private function leadingMeasure(array $chart): ?string
    {
        $measures = array_column($chart['datasets'], 'label');

        foreach (['revenue', 'profit', 'quantity', 'available_stock', 'total_stock'] as $preferred) {
            if (in_array($preferred, $measures, true)) {
                return $preferred;
            }
        }

        return $measures[0] ?? null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function kpis(array $chart): array
    {
        // Готовый итог инструмента всегда сильнее суммы по строкам: строки
        // урезаны, итог посчитан по всей совокупности. Пока этой ветки не
        // было, карточка «Остаток 7 799 · Итого за период» стояла рядом
        // с ответом «остаток 171 507» — сумма двадцати показанных позиций,
        // подписанная как итог отдела из тысячи шестисот.
        if (is_array($chart['totals'] ?? null) && $chart['totals'] !== []) {
            return $this->kpisFromTotals($chart['totals']);
        }

        $sampleOf = $chart['sample_of'] ?? null;

        $cards = [];
        $complete = $this->withoutChangesOverPartialSteps($chart);

        foreach ($chart['datasets'] as $position => $dataset) {
            if (count($cards) >= self::MAX_KPI) {
                break;
            }

            // Изменение шага к предыдущему считается между полными шагами: неполная неделя в начале ряда давала «рост 540 %»
            // и «изменение за период −599 837», которых за полные недели не было. Итоги показателей, а не их изменений, берутся по всему ряду.
            $scope = in_array($dataset['label'], ['change_absolute', 'change_percent'], true) ? $complete : $chart;
            $dataset = $scope['datasets'][$position] ?? $dataset;

            // Ранг — номер строки, а не величина: карточка «Место 50 — максимум по показанным» в ABC-анализе ничего не измеряла.
            if (in_array($dataset['label'], ['rank', 'position'], true)) {
                continue;
            }

            // Ожидание, план и цель — не итоги: сумма «ожидаемых» значений трёх аномалий читалась
            // как «Ожидание, итого за период» и ничего не значила.
            if (in_array($dataset['label'], self::BASELINE_MEASURES, true)) {
                continue;
            }

            // Выдача урезана, а итога инструмент не дал — складывать нечего.
            // Частичная сумма читается как полная, и подпись «по показанным»
            // этого не лечит: число уже прочитано.
            if ($sampleOf !== null && Measures::isAdditive($dataset['label'])) {
                continue;
            }

            // Неаддитивный показатель показывается диапазоном, а не итогом:
            // «максимальная цена» осмысленна, «сумма цен» — нет.
            if (! Measures::isAdditive($dataset['label'])) {
                $values = $dataset['data'];

                if ($values === []) {
                    continue;
                }

                $cards[] = [
                    'type' => 'kpi',
                    'title' => $this->titleOf($dataset['label']),
                    'value' => round(max($values), 2),
                    // «Средний заказ» с подписью «Максимум» читался как средний заказ: уточняется, что это
                    // наибольшее из средних по строкам.
                    'caption' => $sampleOf === null
                        ? (preg_match('/average|avg|mean|median/u', $dataset['label']) === 1 ? 'Наибольшее среди строк' : 'Максимум')
                        : sprintf('Максимум по %d показанным из %d', count($values), $sampleOf),
                ];

                continue;
            }

            $card = [
                'type' => 'kpi',
                'title' => $this->titleOf($dataset['label']),
                'value' => round(array_sum($dataset['data']), 2),
                'caption' => 'Итого за период',
            ];

            // Ряд во времени показывается прямо под числом: итог и его ход
            // читаются одним взглядом. Меньше трёх точек — не ход, а отрезок.
            if (($scope['label_is_time'] ?? false) === true && count($dataset['data']) >= 3) {
                // Ряд идёт от раннего к позднему: у списка аномалий порядок обратный, и подписи
                // «с 26.09 по 19.09» стояли задом наперёд.
                $labels = array_map(static fn (mixed $label): string => (string) $label, $scope['labels']);
                $series = array_map(static fn (mixed $value): float => round((float) $value, 2), $dataset['data']);
                $order = array_keys($labels);
                usort($order, static fn (int $a, int $b): int => $labels[$a] <=> $labels[$b]);

                $card['type'] = 'kpi-sparkline';
                $card['series'] = array_map(static fn (int $i): float => $series[$i], $order);
                $card['from_label'] = substr($labels[$order[0]], 0, 10);
                $card['to_label'] = substr($labels[$order[count($order) - 1]], 0, 10);

                // Ряд из одинаковых значений — не ход, а линейка: рисовать нечего.
                if (count(array_unique($card['series'])) === 1) {
                    $card['type'] = 'kpi';
                    unset($card['series'], $card['from_label'], $card['to_label']);
                }
            }

            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * Карточки для ответа из одной строки сводной таблицы: итог без разрезов или единственное значение разреза.
     *
     * Строки одной точки на график не хватает, и такой ответ оставался без виджетов. Значение берётся только из строки
     * результата (или из готового итога инструмента) — ничего не считается и не подставляется. Подпись называет условия
     * отбора, с которыми число получено: «сумма чека больше 1 000» — иначе карточка выдавала бы его за число по всем чекам.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<array<string, mixed>>
     */
    private function singleNumberCards(array $toolCalls): array
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $data = is_array($toolCall->result) && ($toolCall->result['success'] ?? false) === true
                ? ($toolCall->result['data'] ?? null)
                : null;
            $rows = is_array($data) ? ($data['rows'] ?? null) : null;

            if (! is_array($rows) || $rows === []) {
                continue;
            }

            $row = array_values($rows)[0];

            if (count($rows) !== 1 || ! is_array($row) || ! is_array($data['measures'] ?? null)) {
                return [];
            }

            $parts = [];

            foreach ((array) ($data['dimensions'] ?? []) as $dimension) {
                if (is_string($dimension) && is_string($row[$dimension] ?? null) && $row[$dimension] !== '') {
                    $parts[] = Measures::title($dimension).': '.$row[$dimension];
                }
            }

            $condition = $this->conditionsText($toolCall->arguments, (string) ($data['table'] ?? $toolCall->arguments['table'] ?? 'sales'));

            if ($condition !== null) {
                $parts[] = $condition;
            }

            $cards = [];

            foreach ($data['measures'] as $measure => $description) {
                $value = array_key_exists($measure, $row) ? $row[$measure] : ($data['totals'][$measure] ?? null);

                if (count($cards) >= self::MAX_KPI || ! is_numeric($value)) {
                    continue;
                }

                $label = is_array($description) && is_string($description['label'] ?? null) && $description['label'] !== ''
                    ? $description['label']
                    : $this->titleOf((string) $measure);

                $cards[] = [
                    'type' => 'kpi',
                    'title' => $label,
                    'value' => $value + 0,
                    'caption' => $parts === [] ? 'Итого за период' : implode(' · ', $parts),
                ];
            }

            return $cards;
        }

        return [];
    }

    /**
     * Условия отбора вызова словами: «сумма чека больше 1 000».
     *
     * Читается из аргументов вызова, потому что результат их не пересказывает. Колонку без русской подписи
     * называет схема витрины; нет и её — условие всё равно упомянуто, но без сырого имени поля.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function conditionsText(array $arguments, string $table): ?string
    {
        $texts = [];

        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            if (! is_array($filter) || ! is_string($filter['column'] ?? null)) {
                continue;
            }

            $operator = self::FILTER_OPERATORS[(string) ($filter['operator'] ?? 'eq')] ?? null;
            $values = array_map(
                fn (mixed $value): string => is_numeric($value) ? $this->readableNumber((float) $value) : '«'.(is_scalar($value) ? (string) $value : '…').'»',
                array_values((array) ($filter['value'] ?? [])),
            );

            if ($operator === null || $values === []) {
                continue;
            }

            $texts[] = mb_strtolower($this->columnTitle($filter['column'], $table)).' '.$operator.' '.implode(' – ', $values);
        }

        return $texts === [] ? null : 'Условие: '.implode('; ', $texts);
    }

    /** Подпись колонки для условия: общий словарь, затем схема витрины без пояснения в скобках. */
    private function columnTitle(string $column, string $table): string
    {
        $title = Measures::title($column);

        if ($title !== $column) {
            return $title;
        }

        try {
            $label = app(AnalyticsSchema::class)->columns($table)[$column]['label'] ?? null;
        } catch (\Throwable) {
            $label = null;
        }

        return is_string($label) && $label !== '' ? trim((string) preg_replace('/\s*\(.*\)\s*/u', ' ', $label)) : 'показатель';
    }

    /** 1000 → «1 000», 12.5 → «12,5»: разряды неразрывным пробелом. */
    private function readableNumber(float $value): string
    {
        if (floor($value) === $value) {
            return number_format($value, 0, ',', "\u{00A0}");
        }

        return rtrim(rtrim(number_format($value, 2, ',', "\u{00A0}"), '0'), ',');
    }

    /**
     * Карточки из готового итога инструмента.
     *
     * Порядок задан списком, а не порядком ключей в результате: показатели
     * должны стоять одинаково от ответа к ответу, иначе читатель каждый раз
     * ищет нужную карточку заново.
     *
     * @param  array<string, float>  $totals
     * @return list<array<string, mixed>>
     */
    private function kpisFromTotals(array $totals): array
    {
        $cards = [];

        foreach (self::TOTAL_CARDS as $key => $caption) {
            if (count($cards) >= self::MAX_KPI) {
                break;
            }

            if (! isset($totals[$key])) {
                continue;
            }

            $cards[] = [
                'type' => 'kpi',
                'title' => $this->titleOf($key),
                'value' => round($totals[$key], 2),
                'caption' => $caption,
            ];
        }

        return $cards;
    }

    /**
     * Графики среза: по одному на каждую единицу измерения.
     *
     * Деньги и штуки на одном полотне не изображаются. Прежде для них
     * рисовалась вторая ось — и цена 2375 рядом с остатком 19037 давала
     * картинку, где столбцы одной высоты означают величины, отличающиеся
     * в восемь раз. Соотношение двух шкал выбирает библиотека, то есть
     * «связь», которую видит читатель, взялась из масштаба, а не из данных.
     *
     * Поэтому наборы разводятся по отдельным графикам с общей осью категорий:
     * сравнение по вертикали остаётся, ложная сопоставимость исчезает.
     *
     * @return list<array<string, mixed>>
     */
    private function chartWidgets(array $chart, ?string $requestedType = null, ?string $rankedBy = null): array
    {
        $groups = [];

        foreach ($chart['datasets'] as $dataset) {
            $groups[$dataset['unit'] ?? 'count'][] = $dataset;
        }

        // Порядок стабильный: деньги первыми, если они есть. Иначе панель
        // перестраивалась бы от вопроса к вопросу без причины.
        uksort($groups, static fn (string $a, string $b): int => ($a === 'money' ? 0 : 1) <=> ($b === 'money' ? 0 : 1));

        // Мера, по которой отсортирован рейтинг, идёт первой: «какой товар больше продаётся» — график единиц,
        // выручка вторым графиком, а не наоборот.
        if ($rankedBy !== null) {
            $leadGroup = null;

            foreach ($groups as $unit => $datasets) {
                if (in_array($rankedBy, array_column($datasets, 'label'), true)) {
                    $leadGroup = $unit;
                }
            }

            if ($leadGroup !== null) {
                $groups = [$leadGroup => $groups[$leadGroup]] + $groups;
            }
        }

        $widgets = [];

        foreach ($groups as $datasets) {
            $datasets = $this->comparableDatasets($datasets);
            $type = $this->chartTypeFor($chart, $datasets);

            // Тип, названный в вопросе («круговой», «линейный», «столбчатой»), применяется, если данные
            // его выдерживают. Круг рисует один показатель — первый; остальные остаются в таблице.
            [$type, $datasets, $circleFold] = $this->withRequestedType($chart, $datasets, $type, $requestedType);

            // Хвост рейтинга сворачивается в «Остальные», а не обрывается: круг по двадцати позициям —
            // пять крупных и остаток, столбцы длиннее предела — первые строки и остаток.
            $labels = $chart['labels'];
            $rest = null;
            $restNote = null;

            if ($circleFold !== null) {
                $labels = $circleFold['labels'];
                $rest = $circleFold['rest'];
            } elseif (in_array($type, ['bar', 'hbar', 'grouped-bar'], true) && count($labels) > self::CHART_MAX_ROWS) {
                $folded = RankedRest::fold($chart, $datasets, self::CHART_MAX_ROWS - 1);
                $labels = $folded['labels'];
                $datasets = $folded['datasets'];
                $rest = $folded['rest'];
                $restNote = $folded['note'];
            }

            // Факт и ожидание на одном полотне: факт столбцами, ожидание линией.
            if ($type === 'mixed-bar-line') {
                $datasets = array_map(
                    static fn (array $dataset): array => in_array($dataset['label'], self::BASELINE_MEASURES, true)
                        ? [...$dataset, 'as' => 'line']
                        : [...$dataset, 'as' => 'bar'],
                    $datasets,
                );
            }

            $widgets[] = [
                'type' => $type,
                'label_is_time' => ($chart['label_is_time'] ?? false) === true,
                'title' => $this->chartTitle($chart).(count($groups) > 1 ? ' · '.$this->measuresTitle($datasets) : ''),
                // Поле подписи уезжает на клиент не для отрисовки, а для меню
                // форм: доля дня в периоде не показатель, и круговую для ряда
                // дат предлагать нельзя.
                'label_field' => $chart['label_field'],
                'labels' => $labels,
                // Названия уезжают на клиент для подсказки при наведении:
                // на оси остаётся артикул, а в подсказке — что это за товар.
                'label_titles' => $chart['label_titles'] ?? [],
                'datasets' => $datasets,
            ] + ($rest !== null ? ['rest' => $rest] : []) + ($restNote !== null ? ['rest_note' => $restNote] : []) + $this->partialMarks($chart);
        }

        return $widgets;
    }

    /**
     * Применить тип графика из вопроса там, где данные позволяют.
     *
     * @param  array<string, mixed>  $chart
     * @param  list<array<string, mixed>>  $datasets
     *                                                Круг по числу долей больше предела не отвергается, если хвост можно честно свернуть в «Остальные»
     *                                                (показатель складывается по разрезу); третий элемент результата — такая свёртка или null.
     * @return array{0: string, 1: list<array<string, mixed>>, 2: array{labels: list<string>, datasets: list<array<string, mixed>>, rest: array{index: int, count: int, source: string}|null, note: string|null}|null}
     */
    private function withRequestedType(array $chart, array $datasets, string $type, ?string $requested): array
    {
        if ($requested === null || RequestedChartType::satisfies($requested, $type) || $type === 'mixed-bar-line') {
            return [$type, $datasets, null];
        }

        $isCircle = in_array($requested, ['pie', 'doughnut', 'polar-area'], true);
        $candidates = $isCircle ? array_slice($datasets, 0, 1) : $datasets;
        $time = ($chart['label_is_time'] ?? false) === true;
        $labels = $chart['labels'];
        $folded = null;

        // Хвост круга известен либо по итогу инструмента, либо потому, что инструмент назвал размер выборки и он показан целиком.
        if ($isCircle && ! $time && count($labels) > RequestedChartType::MAX_SLICES
            && (is_numeric($chart['totals'][$candidates[0]['label'] ?? ''] ?? null) || ($chart['selection_complete'] ?? false) === true)) {
            $attempt = RankedRest::fold($chart, $candidates, RequestedChartType::MAX_SLICES - 1);

            if ($attempt['rest'] !== null) {
                $folded = $attempt;
                $labels = $attempt['labels'];
                $candidates = $attempt['datasets'];
            }
        }

        // Круг по выборке из большего перечня честен, только когда остаток известен по итогу инструмента.
        if (RequestedChartType::unfitReason($requested, $labels, $candidates, $time) !== null
            || (($chart['sample_of'] ?? null) !== null && $folded === null)) {
            return [$type, $datasets, null];
        }

        return [$requested, $candidates, $folded];
    }

    /**
     * Наборы, которые можно честно нарисовать на одной оси.
     *
     * Единица «штуки» вмещает всё нечисленное в деньгах: количество чеков,
     * ранг, число периодов, процент вариации, lift. На одной оси выручка
     * в десятки миллионов делала остальные столбцы невидимыми, а ранг вообще
     * не величина — столбец «третье место» ничего не измеряет. Остаётся
     * первый показатель и те, что от него не дальше чем в двадцать раз;
     * остальные по-прежнему видны в таблице и в отдельных мини-графиках.
     *
     * @param  list<array<string, mixed>>  $datasets
     * @return list<array<string, mixed>>
     */
    private function comparableDatasets(array $datasets): array
    {
        $measures = array_values(array_filter(
            $datasets,
            static fn (array $dataset): bool => ! in_array($dataset['label'], ['rank', 'position'], true),
        ));

        // Производные ряды уходят с полотна, если есть что оставить.
        $primary = array_values(array_filter(
            $measures,
            static fn (array $dataset): bool => ! in_array($dataset['label'], self::DERIVED_MEASURES, true),
        ));

        if (count($primary) >= 2) {
            $measures = $primary;
        }

        if (count($measures) < 2) {
            return $measures === [] ? $datasets : $measures;
        }

        $peak = static fn (array $dataset): float => (float) max(array_map('abs', $dataset['data'] ?: [0]));
        $lead = $peak($measures[0]);

        return array_values(array_filter(
            $measures,
            static fn (array $dataset): bool => $lead === 0.0
                || ($peak($dataset) <= $lead * 20 && $peak($dataset) >= $lead / 20),
        ));
    }

    /**
     * Форма графика по данным среза.
     *
     * @param  list<array<string, mixed>>  $datasets
     */
    private function chartTypeFor(array $chart, array $datasets): string
    {
        // Тип из ChartSpecBuilder — то же правило по форме данных, что и было.
        // Столбцы разворачиваются вбок, когда подписей много: вертикальные
        // ярлыки на десяти категориях налезают друг на друга.
        $type = $chart['type'];

        // Даты идут не подряд («дни с выручкой больше 20 млн»): плавная линия через пропуски рисует непрерывность, которой нет.
        // Отдельные дни — отдельные столбцы.
        if ($type === 'line' && $this->seriesHasGaps($chart)) {
            $type = 'bar';
        }

        // Доли показанных пяти строк из девятисот — не «структура»: пончик на выборке читается как целое.
        if ($type === 'doughnut' && ($chart['sample_of'] ?? null) !== null) {
            $type = 'hbar';
        }

        if ($type === 'bar' && count($chart['labels']) > 8 && ! ($chart['label_is_time'] ?? false)) {
            $type = 'hbar';
        }

        $labels = array_column($datasets, 'label');

        // Факт против ожидания: столбцы и линия, а не две одинаковые ломаные.
        if (count($datasets) >= 2 && array_intersect($labels, self::BASELINE_MEASURES) !== []
            && array_diff($labels, self::BASELINE_MEASURES) !== []) {
            return 'mixed-bar-line';
        }

        if ($type === 'line' && count($datasets) === 1) {
            // Цена и остаток между замерами не меняются — ступени честнее склона.
            return in_array($labels[0], self::STEPPED_MEASURES, true) ? 'stepped' : 'area';
        }

        // Несколько показателей на категориях — группы столбцов рядом.
        if ($type === 'bar' && count($datasets) >= 2) {
            return 'grouped-bar';
        }

        return $type;
    }

    /**
     * Перечень показателей для подписи графика.
     *
     * @param  list<array<string, mixed>>  $datasets
     */
    private function measuresTitle(array $datasets): string
    {
        return implode(', ', array_map(
            fn (array $dataset): string => $this->titleOf((string) $dataset['label']),
            $datasets,
        ));
    }

    /**
     * Неполные шаги ряда на графике: клиент рисует их пунктиром, а под графиком стоит пояснение.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private function partialMarks(array $chart): array
    {
        $partial = array_values(array_filter((array) ($chart['partial_labels'] ?? []), 'is_string'));
        $present = array_values(array_intersect($partial, array_map('strval', $chart['labels'])));

        if ($present === []) {
            return [];
        }

        return [
            'partial_labels' => $present,
            'partial_note' => 'Пунктир и светлые отметки — неполные периоды ('.implode(', ', array_map(fn (string $label): string => SeriesLabels::text($label, $chart['labels']), $present)).'): в них не весь месяц или неделя, поэтому они ниже соседних.',
        ];
    }

    private function chartTitle(array $chart): string
    {
        // Ось времени узнаётся по признаку: шаг приходит колонкой с именем
        // day, week или month, а не только date.
        $title = ($chart['label_is_time'] ?? false) === true ? 'Динамика по датам' : match ($chart['label_field']) {
            'date' => 'Динамика по датам',
            'department' => 'По отделам',
            'warehouse' => 'По магазинам',
            'category' => 'По категориям',
            'format' => 'По форматам магазинов',
            'city' => 'По городам',
            'sku', 'product_name', 'partner', 'item_a', 'item_b' => 'По товарам',
            // Безликое «name» — это и товары, и отделы, и клиенты: называется по показателю, а не по догадке.
            'name' => Measures::title((string) ($chart['datasets'][0]['label'] ?? '')),
            // Разрез, названный инструментом (столбец загруженного файла), —
            // по его подписи: «По: Наименование товара» вместо безликих «Данных».
            // Безымянное «label» ничего о разрезе не говорит: «По: Название» было бы пустой подписью.
            default => Measures::isDeclared((string) $chart['label_field']) || ($chart['label_field'] !== 'label' && Measures::title((string) $chart['label_field']) !== (string) $chart['label_field'])
                ? 'По: '.Measures::title((string) $chart['label_field'])
                : 'Данные',
        };

        return $title.$this->sampleSuffix($chart);
    }

    /**
     * Приписка к заголовку, когда на картинке часть совокупности.
     *
     * Заголовок «По товарам» над двадцатью строками из тысячи шестисот
     * читается как «все товары отдела» — и именно так читаются потом
     * высоты столбцов.
     *
     * @param  array<string, mixed>  $chart
     */
    private function sampleSuffix(array $chart): string
    {
        $sampleOf = $chart['sample_of'] ?? null;

        return $sampleOf === null
            ? ''
            : sprintf(' · показано %d из %d', count($chart['labels'] ?? []), (int) $sampleOf);
    }

    private function rangeWidget(array $chart, string $measure): ?array
    {
        $values = $this->valuesOf($chart, $measure);

        if ($values === []) {
            return null;
        }

        return [
            'type' => 'range',
            'title' => 'Разброс: '.$this->titleOf($measure),
            'min' => round(min($values), 2),
            'avg' => round(array_sum($values) / count($values), 2),
            'max' => round(max($values), 2),
        ];
    }

    private function topList(array $chart, string $measure): array
    {
        $items = [];

        foreach ($this->valuesOf($chart, $measure) as $i => $value) {
            $items[] = ['label' => $chart['labels'][$i], 'value' => $value];
        }

        usort($items, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return [
            'type' => 'top-list',
            'title' => 'Лидеры: '.$this->titleOf($measure),
            'items' => array_slice($items, 0, self::TOP_LIMIT),
        ];
    }

    private function shareBar(array $chart, string $measure): array
    {
        $items = [];

        foreach ($this->valuesOf($chart, $measure) as $i => $value) {
            $items[] = ['label' => $chart['labels'][$i], 'value' => $value];
        }

        return [
            'type' => 'share-bar',
            'title' => 'Доли: '.$this->titleOf($measure),
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $chart
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, mixed>
     */
    private function heatTable(array $chart, array $toolCalls = []): array
    {
        $columns = array_column($chart['datasets'], 'label');
        $titles = $chart['label_titles'] ?? [];
        $rows = $this->rowsFrom($chart);

        // Слово «Итого» под колонкой урезанной выдачи означает не то, что
        // читатель в нём прочтёт. Строка остаётся — сумма показанного
        // полезна, — но называется тем, чем является.
        $footer = [$chart['label_field'] => ($chart['sample_of'] ?? null) === null
            ? 'Итого'
            : sprintf('Показано %d из %d', count($rows), (int) $chart['sample_of']),
        ];

        // Изменение к неполной неделе (или от неё) не считается: «+551 %» к неделе из одного дня и «−37 %» для недели из пяти
        // дней читались как ход выручки. Ячейка пустая, итог изменений складывается из оставшихся.
        $partialNote = null;

        if (($chart['label_is_time'] ?? false) === true) {
            [$rows, $partialNote] = $this->withoutChangesOverPartialRows($rows, $chart);
        }

        // Наименование рядом с артикулом: таблица из одних кодов не отвечает
        // на вопрос «а что это за товар», а название на оси графика
        // не помещается — поэтому оно живёт в таблице, а не в подписи.
        if ($titles !== []) {
            $rows = array_map(static function (array $row) use ($chart, $titles): array {
                $label = (string) ($row[$chart['label_field']] ?? '');

                return ['name' => $titles[$label] ?? '—', ...$row];
            }, $rows);
        }

        foreach ($columns as $column) {
            // Итог по неаддитивному показателю — не итог. Прочерк честнее
            // суммы цен, которая выглядит как деньги и ею не является.
            $footer[$column] = ! Measures::isAdditive($column)
                ? '—'
                : round(array_sum(array_column($rows, $column)), 2);
        }

        $tableColumns = $titles === []
            ? [$chart['label_field'], ...$columns]
            : [$chart['label_field'], 'name', ...$columns];

        // Строка с товаром открывает окно «по магазинам»: клиент берёт точное наименование из этого поля строки.
        // Другие разрезы (магазин, категория) окна не имеют — по ним нечего раскрывать.
        $drillField = match (true) {
            $chart['label_field'] === 'product_name' => 'product_name',
            $chart['label_field'] === 'sku' && $titles !== [] => 'name',
            default => null,
        };

        // Таблица по магазинам из аналитики запасов: строка магазина открывает окно с его товарами — теми, которых
        // не хватает, или теми, что залежались.
        $drill = $drillField === null ? null : ['kind' => 'product-stores', 'field' => $drillField];
        $storeKind = $chart['label_field'] === 'warehouse' ? $this->storeDrillKind($toolCalls) : null;

        if ($storeKind !== null) {
            $drill = ['kind' => $storeKind, 'field' => 'warehouse'];
        }

        // Остальные страницы рейтинга клиент берёт у сервера: у таблицы, оборванной на пределе строк, есть что листать.
        $pagination = TablePager::describe($toolCalls, $chart, $tableColumns, count($rows));

        return [
            'type' => 'heat-table',
            'title' => 'Все показатели',
            ...($drill === null ? [] : ['drill' => $drill]),
            ...($pagination === null ? [] : ['pagination' => $pagination]),
            'columns' => $tableColumns,
            // Заголовки колонок подписывает сервер, а имена полей остаются
            // ключами: по ним клиент достаёт значения из строк. Без этой
            // пары первая колонка таблицы называлась «item», а соседние —
            // «rank» и «periods_total».
            'column_titles' => array_combine(
                $tableColumns,
                array_map(Measures::title(...), $tableColumns),
            ),
            'rows' => $rows,
            'footer' => $footer,
            ...($partialNote === null ? [] : ['partial_note' => $partialNote]),
        ];
    }

    /**
     * Строки таблицы по времени: изменение у неполных шагов и у шагов сразу после них убирается.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $chart
     * @return array{0: array<int, array<string, mixed>>, 1: string|null}
     */
    private function withoutChangesOverPartialRows(array $rows, array $chart): array
    {
        $partial = array_map('strval', (array) ($chart['partial_labels'] ?? []));
        $field = (string) $chart['label_field'];
        $changeColumns = array_values(array_intersect(array_column($chart['datasets'], 'label'), ['change_absolute', 'change_percent']));

        if ($partial === [] || $changeColumns === []) {
            return [$rows, null];
        }

        $labels = array_map(static fn (array $row): string => (string) ($row[$field] ?? ''), $rows);
        $order = $this->chronologicalOrder($labels);

        $blank = [];

        foreach ($order as $rank => $index) {
            if (in_array($labels[$index], $partial, true)) {
                $blank[$index] = true;

                if (isset($order[$rank + 1])) {
                    $blank[$order[$rank + 1]] = true;
                }
            }
        }

        if ($blank === []) {
            return [$rows, null];
        }

        foreach (array_keys($blank) as $index) {
            foreach ($changeColumns as $column) {
                $rows[$index][$column] = null;
            }
        }

        $named = array_values(array_intersect($labels, $partial));

        return [$rows, 'Неполные периоды ('.implode(', ', $named).'): в них не весь шаг, поэтому изменение к ним и от них не считается.'];
    }

    /**
     * Какое окно открывает строка магазина, если последний вызов аналитики запасов построил таблицу по магазинам.
     *
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function storeDrillKind(array $toolCalls): ?string
    {
        $last = $toolCalls === [] ? null : $toolCalls[array_key_last($toolCalls)];

        if ($last === null || $last->name !== 'inventory_analytics' || ! is_array($last->result)) {
            return null;
        }

        $data = $last->result['data'] ?? null;

        if (! is_array($data)) {
            return null;
        }

        return match ($data['chart_rows'] ?? null) {
            'shortage_by_store' => is_array($data['shortage_by_store'] ?? null) ? 'store-shortages' : null,
            'dead_by_store' => is_array($data['dead_by_store'] ?? null) ? 'store-dead-stock' : null,
            default => null,
        };
    }

    /** Незнакомое имя остаётся как есть — виджет собирается в любом случае. */
    private function titleOf(string $measure): string
    {
        return Measures::title($measure);
    }

    /**
     * @return array<int, float>
     */
    private function valuesOf(array $chart, string $measure): array
    {
        foreach ($chart['datasets'] as $dataset) {
            if ($dataset['label'] === $measure) {
                return $dataset['data'];
            }
        }

        return [];
    }

    /** @param array<int, ToolCall> $calls */
    private function hasDistinctWindows(array $calls): bool
    {
        $windows = [];
        foreach ($calls as $call) {
            $period = $call->result['data']['period'] ?? null;
            if (isset($period['start'], $period['end']) && ($call->result['success'] ?? false)) {
                $windows[$period['start'].'/'.$period['end']] = true;
            }
        }

        return count($windows) > 1;
    }

    /**
     * @param  array<int, ToolCall>  $calls
     * @return list<array<string,mixed>>
     */
    private function pairedWindows(array $calls, bool $tableRequested): array
    {
        if (count($calls) !== 2 || ! $this->hasDistinctWindows($calls)) {
            return [];
        }

        $windows = [];
        $signature = null;
        foreach ($calls as $call) {
            $data = $call->result['data'];
            if ($call->name !== 'run_pivot_query' || empty($data['rows']) || empty($data['measures'])
                || ! isset($data['table']) || ! empty($data['period_warning']) || ! empty($data['filter_value_not_found'])
                || ! in_array($data['status'] ?? 'ok', ['ok', 'ok_zero'], true)) {
                return [];
            }
            $args = $call->arguments;
            unset($args['period'], $args['period_start'], $args['period_end'], $args['assumed_period']);
            $shape = [$args, $data['table'], $data['measures'], $data['dimensions'] ?? [], $data['currency'] ?? null];
            if ($signature !== null && $signature !== $shape) {
                return [];
            }
            $signature = $shape;
            $windows[] = $data;
        }
        usort($windows, static fn (array $a, array $b): int => $a['period']['start'] <=> $b['period']['start']);
        [$before, $after] = $windows;
        if ($before['period']['end'] >= $after['period']['start']) {
            return [];
        }
        $dimensions = $before['dimensions'] ?? [];
        $measures = array_keys($before['measures']);
        if (array_is_list($before['measures'])) {
            return [];
        }
        if (! $tableRequested && $dimensions === [] && count($before['rows']) === 1 && count($after['rows']) === 1
            && ! array_diff($measures, ['revenue', 'margin', 'orders_count', 'average_check', 'cost'])) {
            $keys = array_flip($measures);
            $previous = array_intersect_key($before['rows'][0], $keys);
            $current = array_intersect_key($after['rows'][0], $keys);
            if ($before['table'] === 'sales' && count(array_filter($previous, 'is_numeric')) === count($keys)
                && count(array_filter($current, 'is_numeric')) === count($keys)) {
                return $this->insights->fromComparison(['current' => $current, 'comparison' => $previous,
                    'current_period' => $after['period'], 'comparison_period' => $before['period']]);
            }
        }

        return $this->windowTable($windows);
    }

    /**
     * @param  non-empty-list<array<string,mixed>>  $windows
     * @return list<array<string,mixed>>
     */
    private function windowTable(array $windows): array
    {
        $before = $windows[0];
        $dimensions = $before['dimensions'] ?? [];
        $measures = array_keys($before['measures']);
        $paired = count($windows) > 1;
        $titles = $paired ? ['period' => 'Период'] : [];
        $units = [];
        foreach ($dimensions as $dimension) {
            $titles[$dimension] = Measures::title($dimension);
        }
        foreach ($before['measures'] as $key => $description) {
            $titles[$key] = $description['label'] ?? Measures::title($key);
            if (Measures::isMoney($key)) {
                $units[$key] = 'money';
            }
        }
        $rows = [];
        $perWindow = $paired ? intdiv(self::LOOKUP_ROWS, 2) : self::CHART_MAX_ROWS;
        $limited = false;
        foreach ($windows as $data) {
            $period = $data['period'] ?? [];
            $limited = $limited || ! empty($data['truncated']) || count($data['rows']) > $perWindow;
            foreach (array_slice($data['rows'], 0, $perWindow) as $row) {
                $values = $paired ? ['period' => $period['start'].' — '.$period['end']] : [];
                foreach ([...$dimensions, ...$measures] as $field) {
                    $values[$field] = $row[$field] ?? '—';
                }
                $rows[] = $values;
            }
        }

        $title = $paired ? ($limited ? 'Первые строки за каждый период' : 'Сравнение периодов')
            : ($limited ? 'Показана часть строк выборки' : 'Результаты запроса');

        return [['type' => 'table', 'title' => $title,
            'columns' => array_keys($titles), 'column_titles' => $titles, 'units' => $units, 'rows' => $rows, 'footer' => null]];
    }
}
