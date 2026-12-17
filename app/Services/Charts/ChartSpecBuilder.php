<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\DTO\ToolCall;
use App\Support\Measures;

/**
 * Построение описания графика по результатам инструментов.
 *
 * Числа берутся только отсюда — из того же результата инструмента, который
 * уже прошёл проверку происхождения. Модель к данным графика не допущена
 * вовсе, и это не перестраховка: все проверки достоверности работают по
 * тексту ответа, внутрь графика они не заглядывают. Позволь модели писать
 * данные для картинки — и картинка станет единственным местом в системе,
 * где выдуманное число проходит беспрепятственно. Причём выглядит оно там
 * убедительнее любой фразы.
 *
 * Тип графика выбирается правилом по форме данных, а не моделью: правило
 * предсказуемо и проверяется тестом, выбор модели — нет.
 */
final class ChartSpecBuilder
{
    /**
     * Поля, по которым подписываются точки. Порядок важен: дата сильнее
     * прочего, потому что задаёт линию времени.
     */
    private const LABEL_FIELDS = ['date', 'department', 'sku', 'warehouse', 'name', 'code'];

    /** Имена колонок, которыми витрина отдаёт разрез по времени. */
    private const TIME_FIELDS = ['date', 'day', 'week', 'month', 'quarter', 'year', 'bucket', 'period'];

    /** Поля-идентификаторы: складывать и рисовать их бессмысленно. */
    private const IDENTIFIER_FIELDS = ['id', 'sku', 'code', 'article', 'name', 'date', 'department', 'warehouse', 'year'];

    /**
     * Денежные показатели.
     *
     * Их порядок величины не сопоставим со штуками: цена в 11 260 рядом с
     * остатком в 34 растягивала ось так, что столбцы остатков вырождались в
     * линию и график читался как пустой. Поэтому деньги рисуются на своей
     * оси, а не выбрасываются: выбросить — значит скрыть данные, по которым
     * и задан вопрос «самый дорогой товар».
     */
    private const MONEY_FIELDS = Measures::MONEY;

    /**
     * Поля с человеческим названием строки. Идут рядом с подписью,
     * а не вместо неё: артикул точен, название понятно.
     */
    private const DESCRIPTION_FIELDS = ['name', 'product_name', 'title', 'item_name', 'description'];

    /** Меньше двух точек — не график, а число. */
    private const MIN_POINTS = 2;

    /**
     * Счётчики полной совокупности, которыми инструменты сопровождают
     * урезанный перечень. rows_in_selection — у сводной таблицы: «топ 20 товаров из 9 000»
     * без него описывался Парето, концентрацией и ABC как целое (первый товар — «26 % выручки»
     * при настоящих 1,3 %), хотя это доли внутри двадцати показанных строк.
     */
    private const POPULATION_FIELDS = ['total_skus', 'total_rows', 'total_items', 'total_found', 'total_products', 'rows_in_selection', 'items_total'];

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, mixed>|null
     */
    public function build(array $toolCalls): ?array
    {
        // Подписи, объявленные инструментом, нужны и одиночному графику:
        // он строится отдельно от панели.
        return Measures::withDeclared($toolCalls, fn (): ?array => $this->assemble($toolCalls));
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, mixed>|null
     */
    private function assemble(array $toolCalls): ?array
    {
        foreach (array_reverse($toolCalls) as $toolCall) {
            $rows = $this->declaredRows($toolCall->result) ?? $this->extractRows($toolCall->result);

            if ($rows === null) {
                continue;
            }

            $rows = $this->withSnakeCaseKeys($rows);

            // Как называется показатель, знает сам инструмент.
            //
            // Динамика и ABC отдают числовую колонку под именем «value»,
            // и на панели показателей карточки подписывались словом «value»
            // посреди русского ответа: «Разброс: value», «Лидеры: value».
            // Настоящее имя лежит рядом, в measure_label того же результата.
            $spec = $this->fromRows(
                $rows,
                $this->declaredMeasureLabel($toolCall->result),
                $this->declaredLabelColumn($toolCall->result) !== null ? $this->snakeKey($this->declaredLabelColumn($toolCall->result)) : null,
                $this->declaredMeasureTitles($toolCall->result),
            );

            if ($spec !== null) {
                // Готовый итог инструмента и признак усечённости выдачи едут
                // вместе со спецификацией: панель обязана знать, описывает ли
                // она целое или показанную часть. Без этого карточка «Остаток
                // 7 799 — итого» стояла рядом с ответом «остаток 171 507»:
                // сумма двадцати показанных строк, выданная за итог отдела
                // из тысячи шестисот позиций.
                $spec['totals'] = $this->declaredTotals($toolCall->result);
                $spec['sample_of'] = $this->sampleSize($toolCall->result, count($rows));
                $spec['selection_complete'] = $this->selectionIsShownInFull($toolCall->result, count($rows));
                $spec['partial_labels'] = $this->declaredPartialLabels($toolCall->result);
                // Откуда строки: по вызову таблица находит запрос, которым листаются её страницы.
                $spec['call_id'] = $toolCall->id;

                return $spec;
            }
        }

        return null;
    }

    /**
     * Набор строк, который инструмент назвал сам.
     *
     * Обычный поиск берёт первый попавшийся список записей, и для разбора
     * свойств это оказалась служебная таблица признаков: на графике стояли
     * «values_count», «recognized_skus», «coverage_percent» — семь рядов
     * разной природы под английскими именами, а товаров, о которых спросили,
     * на картинке не было вовсе. Какой набор здесь главный, знает только
     * инструмент, поэтому он его и называет.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function declaredRows(mixed $result): ?array
    {
        if (! is_array($result) || ($result['success'] ?? false) !== true) {
            return null;
        }

        $key = $result['data']['chart_rows'] ?? null;

        if (! is_string($key)) {
            return null;
        }

        $rows = $result['data'][$key] ?? null;

        if (! is_array($rows) || count($rows) < self::MIN_POINTS) {
            return null;
        }

        $records = array_values(array_filter($rows, 'is_array'));

        return count($records) === count($rows) && $records !== [] ? $records : null;
    }

    /**
     * Найти в результате инструмента набор однородных записей.
     *
     * Ключ не угадывается по имени: инструменты называют его по-разному
     * (rows, products, items), и список имён разошёлся бы с ними при первом
     * же новом инструменте. Берётся первый массив записей одинаковой формы.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function extractRows(mixed $result): ?array
    {
        if (! is_array($result) || ($result['success'] ?? false) !== true) {
            return null;
        }

        foreach ($result['data'] ?? [] as $value) {
            if (! is_array($value) || count($value) < self::MIN_POINTS) {
                continue;
            }

            if (array_keys($value) !== range(0, count($value) - 1)) {
                continue;
            }

            $records = array_values(array_filter($value, 'is_array'));

            if (count($records) === count($value) && $records !== []) {
                return $records;
            }
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function fromRows(array $rows, ?string $declaredLabel = null, ?string $labelColumn = null, array $declaredTitles = []): ?array
    {
        // Колонку подписи инструмент тоже может назвать сам: у разбора
        // свойств товары подписываются наименованием, а не артикулом —
        // вопрос был о товарах, и читатель ждёт их названий.
        $labelField = $labelColumn !== null && array_key_exists($labelColumn, $rows[0])
            ? $labelColumn
            : $this->pickLabelField($rows);
        $measures = $this->pickMeasures($this->probeRow($rows));

        if ($labelField === null || $measures === []) {
            return null;
        }

        // Строка без единого значения показателя — это «данных нет», а не «ноль».
        //
        // День, по которому витрина ничего не вернула (NULL), превращался в нулевой столбец:
        // на графике «выручка в этот день — 0», среднее занижалось, а «худшим днём» становился
        // день, о котором ничего не известно. Такие строки на график не попадают.
        $rows = array_values(array_filter($rows, static function (array $row) use ($measures): bool {
            foreach ($measures as $measure) {
                if (is_numeric($row[$measure] ?? null)) {
                    return true;
                }
            }

            return false;
        }));

        if (count($rows) < self::MIN_POINTS) {
            return null;
        }

        // Годы приходят в порядке выручки («2025, 2026, 2024»), а ось времени идёт слева направо:
        // линия через такие точки показывала «снижение с 2025 по 2024».
        if (in_array($labelField, self::TIME_FIELDS, true)
            && array_filter($rows, static fn (array $row): bool => preg_match('/^\d{4}$/', (string) ($row[$labelField] ?? '')) !== 1) === []) {
            usort($rows, static fn (array $a, array $b): int => (string) $a[$labelField] <=> (string) $b[$labelField]);
        }

        // Даты приходят в порядке показателя («дни с выручкой больше 20 млн» — от лучшего дня к худшему), а ось времени идёт слева
        // направо. Динамика, тренд, сглаженный ряд, прирост к предыдущему и «последний период» считались по порядку выручки:
        // «последним» оказывался день с наименьшей выручкой, а «приростом» — разница соседних строк рейтинга.
        $rawLabels = array_map(static fn (array $row): string => (string) ($row[$labelField] ?? ''), $rows);

        if ($rawLabels !== [] && array_filter($rawLabels, static fn (string $label): bool => preg_match('/^\d{4}-\d{2}(-\d{2})?/', $label) !== 1) === []) {
            usort($rows, static fn (array $a, array $b): int => (string) $a[$labelField] <=> (string) $b[$labelField]);
        } elseif ($rawLabels !== [] && in_array($labelField, self::TIME_FIELDS, true)) {
            // Подписи уже по-русски («26 сентября 2026», «декабрь 2025», «3 кв. 2026»): порядок задаёт разобранная дата, а не алфавит.
            $keys = array_map(fn (string $label): ?string => $this->timeKey($label), $rawLabels);

            if (! in_array(null, $keys, true)) {
                $order = array_keys($keys);
                usort($order, static fn (int $a, int $b): int => $keys[$a] <=> $keys[$b]);
                $rows = array_map(static fn (int $i): array => $rows[$i], $order);
            }
        }

        $labels = array_map(
            static fn (array $row): string => (string) ($row[$labelField] ?? ''),
            $rows,
        );

        // Строки двух разрезов сразу («категория × месяц») подписаны одним полем, и «Алкогольная
        // продукция» стояла на графике дважды без отличий. Когда подписи повторяются, к ним
        // добавляется второй разрез: «Алкогольная продукция · август 2026».
        if (count(array_unique($labels)) < count($labels)) {
            $fields = array_slice($this->labelCandidates($rows[0]), 0, 2);

            if (count($fields) === 2) {
                $combined = array_map(
                    static fn (array $row): string => implode(' · ', array_filter(
                        array_map(static fn (string $field): string => (string) ($row[$field] ?? ''), $fields),
                        static fn (string $part): bool => $part !== '',
                    )),
                    $rows,
                );

                if (count(array_unique($combined)) > count(array_unique($labels))) {
                    $labels = $combined;
                }
            }
        }
        // Повторяющийся ряд ничего не добавляет.
        //
        // Разбор свойств отдаёт колонку «value» — это тот же показатель,
        // по которому шёл анализ, под служебным именем. На графике выходили
        // два одинаковых столбца рядом и две одинаковые карточки, одна из
        // которых подписана латиницей.
        $measures = array_values(array_filter($measures, static fn (string $measure): bool => ! array_filter($rows, static fn (array $row): bool => ! is_numeric($row[$measure] ?? null))));
        if ($measures === []) {
            return null;
        }
        $measures = $this->withoutDuplicateSeries($measures, $rows);

        $datasets = [];
        foreach ($measures as $measure) {
            $label = $measure === 'value' && $declaredLabel !== null ? $declaredLabel : $measure;

            $datasets[] = [
                'label' => $label,
                // Подпись для человека едет рядом с именем поля, а не вместо
                // него: по имени клиент достаёт значения из строк таблицы,
                // и перевод на его месте сломал бы выборку. Подписывает
                // сервер — на клиенте словарь был копией и разошёлся:
                // в легенде ABC/XYZ стояло «Выручка», а рядом «rank»
                // и «variation_percent».
                // Название показателя называет инструмент: у таблицы заказов «orders_count» — заказы, а общий словарь называл их «Чеков».
                'title' => $declaredTitles[$measure] ?? Measures::title($label),
                // Единица измерения — часть описания графика, а не оформление:
                // по ней клиент разводит деньги и штуки на разные оси.
                'unit' => Measures::isMoney($measure) ? 'money' : 'count',
                'data' => array_map(
                    static fn (array $row): float => round((float) $row[$measure], 3),
                    $rows,
                ),
            ];
        }

        $isTime = $this->labelIsTime($labelField, $labels);

        return [
            'type' => $this->pickType($isTime, $rows, $measures),
            'label_field' => $labelField,
            // Ось времени опознаётся признаком, а не именем «date».
            //
            // Разрез по времени приходит из витрины колонкой с именем шага —
            // month, week, day, — и сравнение с «date» его не узнавало.
            // Динамика за год рисовалась столбцами вместо линии, а виджет
            // диапазона не строился вовсе.
            'label_is_time' => $isTime,
            'labels' => $labels,
            // Наименование рядом с подписью.
            //
            // Подписью остаётся артикул: он короткий, точный и не повторяется,
            // а название «Йогурт «Лугово» 0,5 л» на оси не помещается. Но без
            // названия таблица показателей состояла из одних кодов, и понять,
            // о каком товаре строка, было нельзя.
            'label_titles' => $this->describeLabels($rows, $labelField, $labels),
            'datasets' => $datasets,
        ];
    }

    /**
     * Названия показателей, как их назвал инструмент: поле → подпись.
     *
     * @return array<string, string>
     */
    private function declaredMeasureTitles(mixed $result): array
    {
        $measures = is_array($result) ? ($result['data']['measures'] ?? null) : null;
        $titles = [];

        if (is_array($measures)) {
            foreach ($measures as $key => $description) {
                $label = is_array($description) ? ($description['label'] ?? null) : null;

                if (is_string($key) && is_string($label) && $label !== '') {
                    $titles[$key] = $label;
                }
            }
        }

        return $titles;
    }

    /**
     * Сортируемая дата из русской подписи шага ряда: «26 сентября 2026», «декабрь 2025», «3 кв. 2026», «неделя с 27.07.2026», «2025».
     */
    public function timeKey(string $label): ?string
    {
        $label = mb_strtolower(trim($label));
        $nominative = ['январь' => 1, 'февраль' => 2, 'март' => 3, 'апрель' => 4, 'май' => 5, 'июнь' => 6, 'июль' => 7, 'август' => 8, 'сентябрь' => 9, 'октябрь' => 10, 'ноябрь' => 11, 'декабрь' => 12];
        $genitive = ['января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6, 'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12];

        if (preg_match('/^(\d{1,2})\s+(\p{L}+)\s+(\d{4})$/u', $label, $m) === 1 && isset($genitive[$m[2]])) {
            return sprintf('%04d-%02d-%02d', $m[3], $genitive[$m[2]], $m[1]);
        }

        if (preg_match('/^(\p{L}+)\s+(\d{4})$/u', $label, $m) === 1 && isset($nominative[$m[1]])) {
            return sprintf('%04d-%02d-01', $m[2], $nominative[$m[1]]);
        }

        if (preg_match('/^(\d)\s+кв\.\s+(\d{4})$/u', $label, $m) === 1) {
            return sprintf('%04d-%02d-01', $m[2], ((int) $m[1] - 1) * 3 + 1);
        }

        if (preg_match('/^неделя\s+с\s+(\d{2})\.(\d{2})\.(\d{4})$/u', $label, $m) === 1) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        if (preg_match('/^\d{4}$/', $label) === 1) {
            return $label.'-01-01';
        }

        return null;
    }

    /**
     * Человеческие названия для подписей.
     *
     * Возвращает пустой массив, если названий нет или они совпадают
     * с подписью: дублировать колонку незачем.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<string>  $labels
     * @return array<string, string>
     */
    private function describeLabels(array $rows, string $labelField, array $labels): array
    {
        $field = null;

        foreach (self::DESCRIPTION_FIELDS as $candidate) {
            if ($candidate !== $labelField && isset($rows[0][$candidate]) && is_scalar($rows[0][$candidate])) {
                $field = $candidate;

                break;
            }
        }

        if ($field === null) {
            return [];
        }

        $titles = [];

        foreach ($rows as $index => $row) {
            $label = $labels[$index] ?? null;
            $title = (string) ($row[$field] ?? '');

            if ($label !== null && $title !== '' && $title !== $label) {
                $titles[$label] = $title;
            }
        }

        return $titles;
    }

    /**
     * Поле, которым подписываются точки.
     *
     * Подпись обязана различать строки. В выдаче по товарам есть и отдел,
     * и артикул; отдел стоит в списке раньше — и на графике повторялся,
     * потому что один отдел приходится на десяток товаров. Столбцы с
     * одинаковыми подписями невозможно сопоставить с данными.
     *
     * Поэтому сначала ищется поле с уникальными значениями, и лишь если
     * такого нет — берётся первое подходящее по порядку.
     *
     * Список имён здесь был, но не работал. В нём стояли date, department,
     * sku, warehouse, name и code — и не было ни category, ни product_name,
     * то есть двух разрезов, о которых спрашивают чаще всего. Любой ответ
     * «выручка по категориям» или «топ товаров» оставался без графика
     * вовсе: панель показателей молчала, хотя данные для неё были.
     *
     * Теперь признак структурный: подпись — это поле, значения которого
     * не числа. Такое правило не расходится с инструментами при добавлении
     * нового разреза, потому что не знает их имён. Порядок предпочтения
     * остался прежним — сначала поля из списка (там задан удобный порядок),
     * затем все прочие нечисловые.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function pickLabelField(array $rows): ?string
    {
        $candidates = [];

        foreach ($this->labelCandidates($rows[0]) as $field) {
            $candidates[] = $field;

            $values = array_map(static fn (array $row): string => (string) ($row[$field] ?? ''), $rows);

            if (count(array_unique($values)) === count($values)) {
                return $field;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * Отбросить ряды, повторяющие уже взятый.
     *
     * Сравниваются сами значения, а не имена колонок: имя служебного дубля
     * у каждого инструмента своё, а совпадение по всей длине ряда означает
     * одно и то же независимо от названия.
     *
     * @param  list<string>  $measures
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function withoutDuplicateSeries(array $measures, array $rows): array
    {
        $kept = [];
        $seen = [];

        foreach ($measures as $measure) {
            $signature = implode('|', array_map(
                static fn (array $row): string => (string) ($row[$measure] ?? ''),
                $rows,
            ));

            if (isset($seen[$signature])) {
                continue;
            }

            $seen[$signature] = true;
            $kept[] = $measure;
        }

        return $kept;
    }

    /** Колонка подписи, объявленная самим инструментом. */
    private function declaredLabelColumn(mixed $result): ?string
    {
        $column = is_array($result) ? ($result['data']['chart_label'] ?? null) : null;

        return is_string($column) && $column !== '' ? $column : null;
    }

    /**
     * Название показателя, объявленное самим инструментом.
     */
    private function declaredMeasureLabel(mixed $result): ?string
    {
        $label = is_array($result) ? ($result['data']['measure_label'] ?? null) : null;

        return is_string($label) && $label !== '' ? $label : null;
    }

    /**
     * Готовый итог, посчитанный инструментом по всей совокупности.
     *
     * Берётся как есть и никогда не пересчитывается по строкам: строки
     * бывают выборкой, итог — нет.
     *
     * @return array<string, float>|null
     */
    private function declaredTotals(mixed $result): ?array
    {
        $totals = is_array($result) ? ($result['data']['totals'] ?? null) : null;

        if (! is_array($totals) || $totals === []) {
            return null;
        }

        $numeric = [];

        foreach ($totals as $key => $value) {
            if (is_string($key) && is_numeric($value)) {
                $numeric[$key] = (float) $value;
            }
        }

        return $numeric === [] ? null : $numeric;
    }

    /**
     * Неполные шаги ряда, названные инструментом: первый и последний месяц окна, в которых не весь шаг.
     *
     * Экстремумы и приросты по таким шагам — число дней, а не продажи: «худший месяц» оказывался
     * первым, в котором было пять дней данных. Определяет это инструмент, виджеты только исключают.
     *
     * @return list<string>
     */
    private function declaredPartialLabels(mixed $result): array
    {
        $data = is_array($result) ? ($result['data'] ?? null) : null;
        $labels = is_array($data) ? ($data['partial_labels'] ?? $data['summary']['partial_periods'] ?? []) : [];

        return is_array($labels) ? array_values(array_map(static fn (mixed $label): string => (string) $label, $labels)) : [];
    }

    /**
     * Из скольких строк взята показанная выдача.
     *
     * Инструменты урезают перечни, чтобы оставить модели контекст на ответ,
     * и объявляют полный размер отдельным счётчиком. Панель обязана знать
     * это число: сумма по части, подписанная «итого», — не приблизительный
     * ответ, а неверный.
     */
    /**
     * Инструмент назвал размер всей выборки, и он равен числу показанных строк: перечень не усечён.
     * Без названного размера полнота неизвестна, и «хвост» нельзя считать суммой показанного.
     */
    private function selectionIsShownInFull(mixed $result, int $shown): bool
    {
        if (! is_array($result) || ! is_array($result['data'] ?? null)) {
            return false;
        }

        $total = $result['data']['rows_in_selection'] ?? null;

        return is_numeric($total) && (int) $total === $shown && ($result['data']['truncated'] ?? false) !== true;
    }

    private function sampleSize(mixed $result, int $shown): ?int
    {
        if (! is_array($result) || ! is_array($result['data'] ?? null)) {
            return null;
        }

        foreach (self::POPULATION_FIELDS as $field) {
            $total = $result['data'][$field] ?? null;

            // Счётчик «X_total» описывает тот перечень, у которого рядом стоит «X_shown». Если показанных строк
            // другое число, график построен из ДРУГОГО набора (по складам), а счётчик — соседнего списка позиций:
            // подпись «показано 38 из 300» брала 300 у списка, которого на графике нет.
            $listShown = str_ends_with($field, '_total') ? ($result['data'][substr($field, 0, -6).'_shown'] ?? null) : null;

            if ($listShown !== null && (int) $listShown !== $shown) {
                continue;
            }

            if (is_numeric($total) && (int) $total > $shown) {
                return (int) $total;
            }
        }

        return null;
    }

    /**
     * Идёт ли подпись по времени.
     *
     * Проверяется и имя поля, и сами значения: разрез по времени приходит
     * колонкой с именем шага (month, week, day), а значения в ней — даты
     * начала периода. Достаточно любого из двух признаков, поэтому новый
     * шаг ряда не потребует правки этого места.
     *
     * @param  list<string>  $labels
     */
    private function labelIsTime(string $labelField, array $labels): bool
    {
        if (in_array($labelField, self::TIME_FIELDS, true)) {
            return true;
        }

        if ($labels === []) {
            return false;
        }

        foreach ($labels as $label) {
            if (preg_match('/^\d{4}-\d{2}(-\d{2})?/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Имя колонки в нижнем регистре со знаками подчёркивания: «IsFolder» → «is_folder».
     *
     * Инструменты витрины отдают поля в snake_case, а живая подключённая база — колонки как есть
     * («Price», «Code», «Ref_Key»). Все списки в этом классе и в Measures записаны в snake_case,
     * и «Price» им не находилось: цены складывались в «Итого за период», а подписью точек
     * становился первый столбец — GUID записи.
     */
    private function snakeKey(string $key): string
    {
        return strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withSnakeCaseKeys(array $rows): array
    {
        $needed = false;

        foreach (array_keys($rows[0]) as $key) {
            if ((string) $key !== $this->snakeKey((string) $key)) {
                $needed = true;

                break;
            }
        }

        if (! $needed) {
            return $rows;
        }

        return array_map(function (array $row): array {
            $converted = [];

            foreach ($row as $key => $value) {
                $name = $this->snakeKey((string) $key);

                if (! array_key_exists($name, $converted)) {
                    $converted[$name] = $value;
                }
            }

            return $converted;
        }, $rows);
    }

    /**
     * Служебные колонки записи: ссылка на строку справочника (GUID), внешний ключ, флаг.
     *
     * Подписью точки на графике человек такое читать не может, а флаг «папка / не папка»
     * не показатель: его «итог за период» ничего не значит.
     */
    private function isServiceColumn(string $field, mixed $value): bool
    {
        if (preg_match('/^(?:is|has)_|_(?:key|id|ref|guid|uuid)$|^(?:id|guid|uuid|ref)$/', $field) === 1) {
            return true;
        }

        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * Поля, годные в подпись: скалярные и нечисловые.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function labelCandidates(array $row): array
    {
        $known = [];
        $rest = [];

        foreach ($row as $field => $value) {
            // Год приходит строкой «2025» и числом выглядит, но это подпись шага, а не показатель:
            // вопрос «какой год был лучшим» оставался без единого виджета.
            if (! is_scalar($value) || (is_numeric($value) && ! in_array($field, self::TIME_FIELDS, true))) {
                continue;
            }

            if ($this->isServiceColumn((string) $field, $value) && ! in_array($field, self::LABEL_FIELDS, true)) {
                continue;
            }

            if (in_array($field, self::LABEL_FIELDS, true)) {
                $known[array_search($field, self::LABEL_FIELDS, true)] = $field;

                continue;
            }

            $rest[] = $field;
        }

        ksort($known);

        return [...array_values($known), ...$rest];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    private function pickMeasures(array $row): array
    {
        $measures = [];

        foreach ($row as $field => $value) {
            if (in_array($field, self::IDENTIFIER_FIELDS, true) || ! is_numeric($value) || $this->isServiceColumn((string) $field, $value)) {
                continue;
            }

            $measures[] = $field;
        }

        // Порядковый номер строки — не показатель: столбцы «Место» рядом с выручкой (ABC-анализ) ничего
        // не измеряли и читались как величина. Остаётся только там, где кроме него нечего рисовать.
        $withoutRank = array_values(array_filter($measures, static fn (string $field): bool => $field !== 'rank'));
        $measures = $withoutRank === [] ? $measures : $withoutRank;

        // Доля — это тот же показатель, выраженный иначе.
        //
        // Рядом с выручкой она давала второй ряд другого порядка величины,
        // отдельную карточку с подписью «share_percent» латиницей посреди
        // русского ответа и дублирующие виджеты: структура и доли и без того
        // строятся из самой выручки. Отбрасывается только тогда, когда есть
        // что оставить: у ответа, где кроме долей ничего нет, доля — это
        // и есть показатель.
        $withoutShares = array_values(array_filter(
            $measures,
            static fn (string $field): bool => ! str_contains($field, 'share_percent'),
        ));

        return $withoutShares === [] ? $measures : $withoutShares;
    }

    /**
     * Строка-образец: для каждого поля — первое значение, не равное NULL.
     *
     * Первая строка выдачи бывает неполной (за этот день данных нет), и по ней
     * показатель, у которого в других строках есть числа, не опознавался вовсе.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function probeRow(array $rows): array
    {
        $probe = $rows[0];

        foreach ($probe as $field => $value) {
            if ($value !== null) {
                continue;
            }

            foreach ($rows as $row) {
                if (($row[$field] ?? null) !== null) {
                    $probe[$field] = $row[$field];

                    break;
                }
            }
        }

        return $probe;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $measures
     */
    private function pickType(bool $labelIsTime, array $rows, array $measures): string
    {
        // Дата задаёт линию времени — тренд читается линией и ничем иным.
        if ($labelIsTime) {
            return 'line';
        }

        // Один показатель на немногих категориях — это доли, и кольцо
        // показывает их нагляднее столбцов.
        if (count($measures) === 1 && count($rows) <= RequestedChartType::MAX_SLICES) {
            return 'doughnut';
        }

        return 'bar';
    }
}
