<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\NameFilters;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Заземление отборов по названиям: обрезки слов, слова формы и домыслы не становятся подстрокой в названии.
 */
final class NameFiltersTest extends TestCase
{
    public function test_the_full_name_matches_declensions_but_not_longer_company_names(): void
    {
        $question = 'Сколько купили у «Северной звезды» за квартал?';
        $this->assertTrue(NameFilters::mentionsFullName($question, 'Северная Звезда'));
        $this->assertFalse(NameFilters::mentionsFullName($question, 'Северная Звезда Акция'));
        $this->assertFalse(NameFilters::mentionsFullName($question, 'ООО (Северная Звезда)'));
        $this->assertFalse(NameFilters::mentionsFullName($question, 'Звезда Северная'));
    }

    private function sql(string $condition): string
    {
        return "SELECT sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND {$condition}";
    }

    /**
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function badFilters(): array
    {
        return [
            'обрезок «картам»' => ["positionCaseInsensitiveUTF8(product_name, 'карт') > 0", 'сколько продано по дисконтным картам', [], ['карт']],
            'обрезок «пакетиков»' => ["product_name LIKE '%паке%'", 'сколько продано пакетиков чая', [], ['паке']],
            'обрезок «молоч» из «молочка»' => ["lower(product_name) LIKE '%мол%'", 'продажи молочки за ноябрь', [], ['мол']],
        ];
    }

    #[DataProvider('badFilters')]
    public function test_a_cut_of_a_question_word_is_a_bad_filter(string $condition, string $question, array $candidates, array $cut): void
    {
        $findings = NameFilters::assess($this->sql($condition), $question, $candidates);

        $this->assertCount(1, $findings);
        $this->assertSame($cut, array_column($findings[0]['bad'], 'word'));
        $this->assertSame('cut', $findings[0]['bad'][0]['kind']);
    }

    public function test_a_form_word_next_to_a_real_name_is_bad_but_alone_it_is_not(): void
    {
        $withName = NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'кукуруз') > 0 AND positionCaseInsensitiveUTF8(product_name, 'банк') > 0"), 'сколько стоит банка кукурузы', []);
        $alone = NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'бутылк') > 0"), 'сколько продали бутылок', []);

        $this->assertSame([['word' => 'банк', 'kind' => 'form']], array_values(array_merge(...array_column($withName, 'bad'))));
        $this->assertSame([], array_merge(...array_column($alone, 'bad')));
    }

    public function test_whole_question_words_and_long_stems_are_grounded(): void
    {
        $this->assertSame([], NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'горошек') > 0"), 'остаток горошек по магазинам', []));
        $stem = NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'горошк') > 0"), 'остаток горошка по магазинам', []);
        $this->assertSame([], $stem[0]['bad'] ?? []);
        $this->assertSame(['горошк'], $stem[0]['weak'] ?? [], 'основа слова вопроса — слабое слово: годится, но снимается при пустом результате');
    }

    public function test_a_candidate_from_the_directory_grounds_a_short_word(): void
    {
        $this->assertSame([], NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'сыр') > 0"), 'продажи сыров', ['сыр', 'Сыр Голландский']));
    }

    public function test_a_word_from_nowhere_is_foreign_and_droppable_but_not_bad(): void
    {
        $findings = NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'консерв') > 0"), 'сколько стоит горошек', ['горошек']);

        $this->assertSame([], $findings[0]['bad']);
        $this->assertSame(['консерв'], $findings[0]['foreign']);
    }

    public function test_equality_negation_and_dates_are_not_checked(): void
    {
        $this->assertSame([], NameFilters::assess($this->sql("category = 'Картон'"), 'по картам', []));
        $this->assertSame([], NameFilters::assess($this->sql("category IN ('Картон', 'Бумага')"), 'по картам', []));
        $this->assertSame([], NameFilters::assess($this->sql("positionCaseInsensitiveUTF8(product_name, 'карт') = 0"), 'без карт', []));
        $this->assertSame([], NameFilters::assess($this->sql("NOT (positionCaseInsensitiveUTF8(product_name, 'карт') > 0)"), 'кроме картам', []));
    }

    public function test_substring_conditions_are_listed_for_the_composition_probe(): void
    {
        $this->assertCount(1, NameFilters::substringConditions($this->sql("positionCaseInsensitiveUTF8(category, 'молок') > 0")));
        $this->assertSame([], NameFilters::substringConditions($this->sql("category = 'Молоко'")));
        $this->assertSame([], NameFilters::substringConditions($this->sql('store_number = 5')));
    }

    public function test_stems_ignore_russian_case_endings(): void
    {
        $this->assertSame(NameFilters::stem('Молочной'), NameFilters::stem('Молочная'));
        $this->assertSame(NameFilters::stem('радости'), NameFilters::stem('радость'));
        $this->assertSame('подсолнечн', NameFilters::stem('подсолнечного'));
        $this->assertSame('сыр', NameFilters::stem('сыр'), 'короткое слово не режется');
    }
}
