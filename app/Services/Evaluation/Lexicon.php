<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use DateTimeImmutable;

/**
 * Языковые заготовки генератора: названия месяцев, слова разрезов и обороты вопросов.
 *
 * Здесь нет ни одного названия магазина, товара или числа из данных: только язык. Всё, что берётся из
 * данных, подставляет генератор из профиля витрины.
 */
final class Lexicon
{
    /** @var array<string, list<string>> */
    private const MONTHS = [
        'ru' => ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'],
        'ru_prep' => ['январе', 'феврале', 'марте', 'апреле', 'мае', 'июне', 'июле', 'августе', 'сентябре', 'октябре', 'ноябре', 'декабре'],
        'ru_gen' => ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
        'tg' => ['январ', 'феврал', 'март', 'апрел', 'май', 'июн', 'июл', 'август', 'сентябр', 'октябр', 'ноябр', 'декабр'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];

    /** @var array<string, array<string, string>> */
    private const DIMENSIONS = [
        'ru' => ['store' => 'магазинам', 'category' => 'категориям', 'sku' => 'товарам', 'supplier' => 'поставщикам', 'day' => 'дням', 'week' => 'неделям', 'month' => 'месяцам', 'weekday' => 'дням недели'],
        'tg' => ['store' => 'мағозаҳо', 'category' => 'категорияҳо', 'sku' => 'маҳсулот', 'supplier' => 'таъминкунандагон', 'day' => 'рӯзҳо', 'week' => 'ҳафтаҳо', 'month' => 'моҳҳо', 'weekday' => 'рӯзҳои ҳафта'],
        'en' => ['store' => 'stores', 'category' => 'categories', 'sku' => 'products', 'supplier' => 'suppliers', 'day' => 'days', 'week' => 'weeks', 'month' => 'months', 'weekday' => 'weekdays'],
    ];

    /** @var array<string, array<string, string>> */
    private const ENTITY_GENITIVE = [
        'ru' => ['store' => 'магазинов', 'category' => 'категорий', 'sku' => 'товаров', 'supplier' => 'поставщиков'],
        'tg' => ['store' => 'мағоза', 'category' => 'категория', 'sku' => 'маҳсулот', 'supplier' => 'таъминкунанда'],
        'en' => ['store' => 'stores', 'category' => 'categories', 'sku' => 'products', 'supplier' => 'suppliers'],
    ];

    public static function month(DateTimeImmutable $day, string $form = 'ru'): string
    {
        return self::MONTHS[$form][(int) $day->format('n') - 1];
    }

    public static function dimension(string $language, string $dimension): string
    {
        return self::DIMENSIONS[$language][$dimension] ?? $dimension;
    }

    public static function entityGenitive(string $language, string $entity): string
    {
        return self::ENTITY_GENITIVE[$language][$entity] ?? $entity;
    }

    /**
     * Дата словами: «15 ноября 2026».
     */
    public static function dayInWords(DateTimeImmutable $day): string
    {
        return $day->format('j').' '.self::MONTHS['ru_gen'][(int) $day->format('n') - 1].' '.$day->format('Y');
    }

    /**
     * Слово «топ N» для разных языков.
     */
    public static function top(string $language, int $count, string $entity, string $byPhrase, string $period): string
    {
        return match ($language) {
            'tg' => "{$count} ".self::ENTITY_GENITIVE['tg'][$entity]." беҳтарин {$byPhrase} барои {$period}",
            'en' => "top {$count} ".self::ENTITY_GENITIVE['en'][$entity]." by {$byPhrase} for {$period}",
            'mixed' => "топ {$count} ".self::ENTITY_GENITIVE['en'][$entity]." {$byPhrase} за {$period}",
            default => "топ {$count} ".self::ENTITY_GENITIVE['ru'][$entity]." по {$byPhrase} за {$period}",
        };
    }

    /**
     * Название месяца в падеже, нужном обороту.
     *
     * @return array{nom: string, prep: string, tg: string, en: string}
     */
    public static function monthForms(DateTimeImmutable $day): array
    {
        return [
            'nom' => self::month($day, 'ru'),
            'prep' => self::month($day, 'ru_prep'),
            'tg' => self::month($day, 'tg'),
            'en' => self::month($day, 'en'),
        ];
    }
}
