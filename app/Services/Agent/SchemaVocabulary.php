<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\Analytics\AnalyticsSchema;

/**
 * Какой показатель какой таблицы назван в вопросе — по словам самой схемы данных.
 *
 * Правила планировщика знают те фразы, под которые их писали. Всё остальное, что в данных есть («сумма оплат», «пришло
 * на склад», «установленная цена», «излишек»), раньше не имело плана, и инструмент выбирала небольшая модель наугад.
 * Названия показателей и таблиц в схеме — те слова, которыми ответ называет число, и спрашивают их теми же словами. Поэтому
 * каждый показатель схемы можно спросить по его названию, а новый показатель начинает отвечаться сразу, без новых правил.
 *
 * Выбор строгий: показатель берётся, только если он назван целиком и ни один другой не назван так же хорошо. «Количество
 * артикулов» есть в пятнадцати таблицах — это не выбор, а вопрос, на который нужно уточнение, и плана он не получает.
 */
final class SchemaVocabulary
{
    /** Слова названий, которые показатель не различают. */
    private const STOP = [
        'за', 'по', 'на', 'во', 'из', 'от', 'со', 'для', 'при', 'или', 'без', 'где', 'что', 'это', 'как', 'шт', 'ед', 'руб', 'rub',
        'период', 'периоде', 'периода', 'всего', 'итого',
    ];

    /** Слова, из которых одних показатель не выбрать: они есть в названиях десятков показателей. */
    private const GENERIC = [
        'количество', 'сумма', 'средняя', 'средний', 'средние', 'цена', 'число', 'наименьшая', 'наибольшая', 'минимальная', 'максимальная',
        'записях', 'записей', 'документов', 'артикулов', 'поставщиков', 'контрагентов', 'дней',
    ];

    /**
     * Слова вопроса, которыми называют то же, что слово названия. Ключ — слово названия.
     *
     * @var array<string, list<string>>
     */
    private const SAME_AS = [
        'количество' => ['сколько', 'число', 'штук', 'единиц', 'количеству'],
        'сумма' => ['стоимость', 'денег', 'рублей', 'сомони', 'итог'],
        'средняя' => ['средн'],
        'средний' => ['средн'],
        'наименьшая' => ['минимальн', 'самая низкая', 'самую низкую', 'самой низкой', 'дешевле'],
        'наибольшая' => ['максимальн', 'самая высокая', 'самую высокую', 'самой высокой', 'дороже'],
        'минимальная' => ['наименьш', 'самая низкая', 'самую низкую', 'дешевле'],
        'максимальная' => ['наибольш', 'самая высокая', 'самую высокую', 'дороже'],
    ];

    /** @var array<string, list<array{table: string, measure: string, words: list<string>, table_words: list<string>}>>|null */
    private ?array $entries = null;

    /**
     * @return array{table:string,measure:string}|null
     */
    public function registerNamedIn(string $question): ?array
    {
        $words = preg_split('/[^\p{L}]+/u', str_replace('ё', 'е', mb_strtolower($question)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $has = static function (array $stems) use ($words): bool {
            foreach ($stems as $stem) {
                foreach ($words as $word) {
                    if (str_starts_with($word, $stem)) {
                        return true;
                    }
                }
            }

            return false;
        };

        $matches = [];
        foreach (config('semantic-layer.registers', []) as $table => $register) {
            if (! $this->schema->hasTable($table) || count(array_filter($register['source'], $has)) !== count($register['source'])) {
                continue;
            }
            foreach ($register['measures'] as $measure => $stems) {
                if ($has($stems) && $this->schema->hasMeasure($table, $measure)) {
                    $matches[] = compact('table', 'measure');
                }
            }
        }

        if ($matches === [] && $has(['дисконтн', 'лояльност', 'скидочн']) && $has(['карт']) && $has(['продаж', 'реализац'])
            && ! $has(['возврат', 'скидок', 'скидк', 'банковск', 'платежн'])) {
            return ['table' => 'discount_card_sales', 'measure' => 'discount_sales'];
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function __construct(private readonly AnalyticsSchema $schema = new AnalyticsSchema) {}

    /**
     * Единственный показатель, названный в вопросе.
     *
     * @return array{table: string, measure: string}|null null — не назван вовсе или назван наравне с другим
     */
    public function measureNamedIn(string $question): ?array
    {
        $words = self::wordsOf($question);

        if ($words === []) {
            return null;
        }

        $scored = [];

        foreach ($this->entries() as $entry) {
            $matched = array_values(array_filter($entry['words'], fn (string $word): bool => $this->isNamed($word, $words)));
            $total = count($entry['words']);
            $needed = $total <= 2 ? $total : (int) ceil($total * 0.6);

            if ($total === 0 || count($matched) < $needed) {
                continue;
            }

            $tableMatched = count(array_filter($entry['table_words'], fn (string $word): bool => $this->isNamed($word, $words)));
            $distinctive = array_filter($matched, static fn (string $word): bool => ! in_array($word, self::GENERIC, true));

            // Одно общее слово («сумма», «количество») показателя не называет.
            if ($distinctive === [] && $tableMatched === 0) {
                continue;
            }

            $scored[] = [
                'table' => $entry['table'],
                'measure' => $entry['measure'],
                // Полнота названия весит больше всего: «средняя установленная цена» целиком лучше «установленных цен» на две трети.
                'score' => 2 * count($matched) / $total + 0.5 * min($tableMatched, 2) + 0.1 * count($distinctive),
            ];
        }

        if ($scored === []) {
            return null;
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        // Назван наравне с другим — выбрать нечем.
        if (isset($scored[1]) && $scored[0]['score'] - $scored[1]['score'] < 0.25) {
            return null;
        }

        return ['table' => $scored[0]['table'], 'measure' => $scored[0]['measure']];
    }

    /**
     * @return list<array{table: string, measure: string, words: list<string>, table_words: list<string>}>
     */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $this->entries = [];

        foreach ($this->schema->tables() as $table) {
            $definition = $this->schema->table($table);
            $tableWords = array_values(array_filter(
                self::significantWords((string) $definition['label']),
                static fn (string $word): bool => ! in_array($word, self::GENERIC, true),
            ));

            foreach ($definition['measures'] as $measure => $measureDefinition) {
                $this->entries[] = [
                    'table' => $table,
                    'measure' => (string) $measure,
                    'words' => self::significantWords((string) $measureDefinition['label']),
                    'table_words' => $tableWords,
                ];
            }
        }

        return $this->entries;
    }

    /**
     * @param  list<string>  $questionWords
     */
    private function isNamed(string $labelWord, array $questionWords): bool
    {
        $alternatives = self::SAME_AS[$labelWord] ?? [];

        foreach ($questionWords as $word) {
            if (self::sameWord($labelWord, $word)) {
                return true;
            }

            foreach ($alternatives as $alternative) {
                if (! str_contains($alternative, ' ') && (self::sameWord($alternative, $word) || str_starts_with($word, $alternative))) {
                    return true;
                }
            }
        }

        // Названия из двух слов («самая низкая») сверяются по соседним словам вопроса.
        foreach ($alternatives as $alternative) {
            if (str_contains($alternative, ' ') && str_contains(' '.implode(' ', $questionWords).' ', ' '.$alternative.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Одно и то же слово в разных падежах: общее начало почти всего слова.
     *
     * Короткое слово должно совпасть без одной буквы («цена» и «цены»), длинное — без двух-трёх, но не короче пяти букв
     * общего начала: иначе «остаток» совпал бы с «остальные».
     */
    private static function sameWord(string $a, string $b): bool
    {
        $min = min(mb_strlen($a), mb_strlen($b));

        if ($min < 3) {
            return $a === $b;
        }

        $common = 0;
        $limit = $min;

        while ($common < $limit && mb_substr($a, $common, 1) === mb_substr($b, $common, 1)) {
            $common++;
        }

        $needed = $min <= 5 ? $min - 1 : max(5, $min - 3);

        return $common >= 3 && $common >= $needed;
    }

    /**
     * Слова названия, которыми показатель отличается от других: без скобок, предлогов и единиц измерения.
     *
     * @return list<string>
     */
    private static function significantWords(string $label): array
    {
        $label = (string) preg_replace('/\([^)]*\)/u', ' ', $label);

        return array_values(array_unique(array_filter(
            self::wordsOf($label),
            static fn (string $word): bool => mb_strlen($word) >= 3 && ! in_array($word, self::STOP, true),
        )));
    }

    /**
     * @return list<string>
     */
    private static function wordsOf(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text));

        return preg_split('/[^\p{L}\d]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
