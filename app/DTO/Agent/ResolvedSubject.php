<?php

declare(strict_types=1);

namespace App\DTO\Agent;

/**
 * Предмет вопроса, найденный в витрине.
 *
 * Хранит не только слово для фильтра, но и то, чем это слово оказалось:
 * наименованием товара, категорией или артикулом. Различие определяет, каким
 * аргументом слово уходит в инструмент — «query» ищет по вхождению
 * в наименование, «category» требует точного названия категории, «sku»
 * требует точного совпадения кода, — и подмена одного другим означала бы
 * фильтр, не находящий ничего.
 *
 * Столбец и оператор фильтра называет сам предмет — методами filterColumn()
 * и filterOperator(), а не вызывающий код тройным вопросом isCategory(). Эта
 * пара разрослась бы копиями по десятку мест сборки фильтра, и добавление
 * артикула как источника предмета потребовало бы править каждое — вместо
 * этого потребовалось поправить только эти два метода.
 */
final readonly class ResolvedSubject
{
    public const IN_PRODUCT_NAME = 'product_name';

    public const IN_CATEGORY = 'category';

    public const IN_SKU = 'sku';

    /**
     * @param  string  $term  что подставить в фильтр: основа слова, точное название категории
     *                        либо точный артикул в написании витрины
     * @param  string  $source  где слово найдено: IN_PRODUCT_NAME, IN_CATEGORY или IN_SKU
     * @param  string  $word  слово пользователя, от которого произошёл term
     * @param  int  $matches  сколько наименований содержат основу (для категории и артикула — 0)
     */
    /**
     * @param  list<string>  $extraTerms  прочие основы того же предмета, названные
     *                                    вопросом: «виски виноградник» — это term
     *                                    «виски» и extraTerms ['виноградник']
     */
    public function __construct(
        public string $term,
        public string $source,
        public string $word,
        public int $matches = 0,
        public array $extraTerms = [],
    ) {}

    /**
     * Все основы предмета: главная и уточняющие.
     *
     * @return list<string>
     */
    public function terms(): array
    {
        return array_values(array_merge([$this->term], $this->extraTerms));
    }

    /** Предмет, названный вопросом целиком, — для фразы ответа и пояснения. */
    public function phrase(): string
    {
        return implode(' ', $this->terms());
    }

    /**
     * Значение фильтра: одна основа либо все разом.
     *
     * @return string|list<string>
     */
    public function filterValue(): string|array
    {
        return $this->extraTerms === [] ? $this->term : $this->terms();
    }

    public function isCategory(): bool
    {
        return $this->source === self::IN_CATEGORY;
    }

    public function isSku(): bool
    {
        return $this->source === self::IN_SKU;
    }

    /** Столбец таблицы для фильтра вида {column, operator, value}. */
    public function filterColumn(): string
    {
        return match ($this->source) {
            self::IN_CATEGORY => 'category',
            self::IN_SKU => 'sku',
            default => 'product_name',
        };
    }

    /**
     * Оператор фильтра. Категория и артикул — готовые значения справочника
     * и требуют точного совпадения; наименование найдено обрезкой падежного
     * окончания и ищется по началу слова — тем же правилом, которым
     * справочник считал совпадения, когда принимал этот предмет.
     *
     * Раньше здесь стояло вхождение, и отбор не совпадал со счётом:
     * предмет «кола» принимался по 57 настоящим колам, а фильтр возвращал
     * 188 позиций вместе со 131 шоколадом.
     */
    public function filterOperator(): string
    {
        if ($this->source !== self::IN_PRODUCT_NAME) {
            return 'eq';
        }

        // Названо два слова — отбираются оба разом. Отбор по одному из них
        // означал бы молча потерянное условие: «виски виноградник»
        // возвращало все виски витрины, а ответ утверждал, что товара нет.
        return $this->extraTerms === [] ? 'word_starts' : 'words_start';
    }
}
