<?php

declare(strict_types=1);

namespace App\DTO\Analytics;

use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;

/**
 * Одно условие отбора в аналитическом запросе.
 *
 * Колонка проверяется по AnalyticsSchema, оператор — по списку ниже,
 * значения остаются данными и попадают в SQL только через SqlEscaper.
 * Собрать из пользовательского ввода произвольное SQL-условие невозможно.
 */
final readonly class AnalyticsFilter
{
    public const OPERATORS = [
        'eq', 'ne', 'in', 'not_in', 'contains', 'word_starts', 'words_start', 'not_word_starts', 'not_words_start', 'starts_with', 'ends_with',
        'gt', 'gte', 'lt', 'lte', 'between',
    ];

    /**
     * Операторы, применимые к текстовым колонкам.
     *
     * `ends_with` появился ради объёма и веса: они стоят в конце
     * наименования («Напиток изотонический «Родник Плюс» 5 л»), и отобрать
     * их вхождением нельзя — «содержит 5 л» захватывает и «1,5 л», и
     * «0,5 л». Живой вопрос «сколько остаток у родник плюс 5л» из-за этого
     * складывал 68 наименований всей марки и выдавал 8 637 шт за остаток
     * одного товара при настоящих 1 095.
     */
    /**
     * `word_starts` появился из-за совпадений внутри слова.
     *
     * Вхождение подстроки границ слова не знает: «кола» стоит внутри
     * «шоколад» (131 позиция справочника, ни одной колы), «сок» — внутри
     * «Колосок» (100 позиций: лаваш, багет, кекс). Живой вопрос «есть ли
     * в наличии кока-кола» отвечал перечнем шоколада, а «сколько стоит
     * сок» ответил бы ценами на хлеб. Оператор требует, чтобы искомое
     * начинало слово, и падежи при этом сохраняет: «молок» находит
     * «Молоко» и «Молока».
     */
    /**
     * `words_start` — тот же оператор, но по нескольким словам разом:
     * наименование обязано содержать каждое из них, и каждое — с начала
     * слова.
     *
     * Появился из-за вопросов, называющих товар двумя словами. Разбор
     * выбирал из них одно — самое частое в справочнике, — и второе слово
     * молча пропадало. «Покажи карточку виски виноградник» отбирало все
     * виски подряд: сумма приходила настоящая, 2 159 820,99 ₽ по отбору,
     * а ответ гласил, что такого товара в данных нет. Между тем виски
     * «Виноградник» 0,5 л — третий товар витрины по выручке за всё время
     * (51,4 млн ₽). Существующий товар, объявленный несуществующим, —
     * ошибка того же рода, что и выдуманный: доверять нельзя ни тому,
     * ни другому ответу.
     *
     * Порядок слов значения не имеет: между ними в наименовании стоят
     * кавычки и объём («Виски «Виноградник» 0,5 л»), и подстрокой такую
     * пару не поймать вовсе.
     */
    private const STRING_OPERATORS = ['eq', 'ne', 'in', 'not_in', 'contains', 'word_starts', 'words_start', 'not_word_starts', 'not_words_start', 'starts_with', 'ends_with'];

    /**
     * `not_word_starts` и `not_words_start` — отрицательные отборы по началу слова («без табака», «без сока яблочного»).
     *
     * `not_word_starts` исключает наименование, в котором ХОТЬ ОДНО из названных слов начинает слово: «без табака и лимонада»
     * убирает и табак, и лимонад. `not_words_start` исключает наименование, содержащее ВСЕ названные слова (с начала слова,
     * в любом порядке): «без сока яблочного» не убирает ни другой сок, ни яблоки. Правило границы слова общее с `word_starts`
     * (WordStart), отбор ставится в том же месте и под той же областью доступа, что и остальные.
     */
    private const NEGATIVE_WORD_OPERATORS = ['not_word_starts', 'not_words_start'];

    /**
     * Операторы, применимые к числам и датам.
     */
    private const ORDERED_OPERATORS = ['eq', 'ne', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between'];

    private const MAX_VALUES = 100;

    /**
     * @param  list<string|int|float>  $values
     */
    public function __construct(
        public string $column,
        public string $operator,
        public array $values,
    ) {}

    /**
     * Построить фильтр из аргументов инструмента.
     *
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw, AnalyticsSchema $schema, string $table): self
    {
        $column = $raw['column'] ?? null;

        if (! is_string($column) || $column === '') {
            throw InvalidAnalyticsQueryException::invalidFilter('не указана колонка');
        }

        // Проверка колонки по схеме — именно здесь отсекается выдуманное поле.
        $type = $schema->columnType($table, $column);

        $operator = strtolower((string) ($raw['operator'] ?? 'eq'));

        if (! in_array($operator, self::OPERATORS, true)) {
            throw InvalidAnalyticsQueryException::unknownOperator($operator, self::OPERATORS);
        }

        $allowed = $type === 'string' ? self::STRING_OPERATORS : self::ORDERED_OPERATORS;

        if (! in_array($operator, $allowed, true)) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'оператор «%s» неприменим к колонке «%s» типа %s. Доступны: %s',
                $operator,
                $column,
                $type,
                implode(', ', $allowed),
            ));
        }

        $values = self::normalizeValues($raw['value'] ?? $raw['values'] ?? null, $column);

        self::assertArity($operator, $values, $column);

        return new self($column, $operator, $values);
    }

    /**
     * @return list<string|int|float>
     */
    private static function normalizeValues(mixed $value, string $column): array
    {
        if ($value === null) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                "для колонки «{$column}» не передано значение",
            );
        }

        $values = is_array($value) ? array_values($value) : [$value];

        if (count($values) > self::MAX_VALUES) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'слишком много значений для «%s»: максимум %d',
                $column,
                self::MAX_VALUES,
            ));
        }

        $normalized = [];

        foreach ($values as $item) {
            if (is_bool($item) || is_array($item) || is_object($item) || $item === null) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    "значение фильтра по «{$column}» должно быть строкой или числом",
                );
            }

            $normalized[] = is_int($item) || is_float($item) ? $item : (string) $item;
        }

        return $normalized;
    }

    /**
     * @param  list<string|int|float>  $values
     */
    private static function assertArity(string $operator, array $values, string $column): void
    {
        if ($values === []) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                "для колонки «{$column}» не передано значение",
            );
        }

        if ($operator === 'between' && count($values) !== 2) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                "оператор between по «{$column}» требует ровно два значения",
            );
        }

        // Одно слово отбирается оператором word_starts — тем же, которым
        // справочник считал совпадения. Разные правила для счёта и отбора
        // однажды уже разошлись молча, и повторять это здесь незачем.
        if ($operator === 'words_start' && count($values) < 2) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'оператор words_start по «%s» требует не менее двух слов (для одного используйте word_starts)',
                $column,
            ));
        }

        if ($operator === 'not_words_start' && count($values) < 2) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'оператор not_words_start по «%s» требует не менее двух слов (для одного используйте not_word_starts)',
                $column,
            ));
        }

        $singleValueOperators = ['eq', 'ne', 'contains', 'word_starts', 'starts_with', 'ends_with', 'gt', 'gte', 'lt', 'lte'];

        if (in_array($operator, $singleValueOperators, true) && count($values) !== 1) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'оператор %s по «%s» требует ровно одно значение (для списка используйте in)',
                $operator,
                $column,
            ));
        }
    }
}
