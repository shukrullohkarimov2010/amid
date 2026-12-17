<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\VerifiedLine;
use App\Support\Currency;
use App\Support\NumberFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Строка «Проверено: …» и числа по языку ответа (волна 3, P-LANG-01): метки, даты, десятичный знак и валюта.
 *
 * Таджикские формулировки составлены без носителя языка и носителем не проверены.
 */
final class VerifiedLineLanguagesTest extends TestCase
{
    protected function tearDown(): void
    {
        Currency::forget();

        parent::tearDown();
    }

    private function pivot(array $filters = [], array $data = [], array $arguments = []): ToolCall
    {
        return new ToolCall('c1', 'run_pivot_query', ['filters' => $filters] + $arguments, [
            'success' => true,
            'data' => $data + [
                'table' => 'sales',
                'measures' => ['revenue' => ['label' => 'Выручка']],
                'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
                'data_last_available_date' => '2026-12-04',
            ],
        ]);
    }

    private function lineIn(string $language, ToolCall $call, ?string $answer = null): string
    {
        return app(VerifiedLine::class)->forLanguage($language)->for([$call], $answer);
    }

    public function test_the_english_line_is_fully_english(): void
    {
        $line = $this->lineIn('en', $this->pivot([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4']]));

        $this->assertSame(
            'Verified: source — Sales; period — 2026-11-01–2026-11-30; filter — store «Амид-4»; '
            .'formula — revenue = sum over receipt lines; customer returns are tracked separately and not subtracted.',
            $line,
        );
    }

    public function test_the_tajik_line_is_fully_tajik(): void
    {
        $line = $this->lineIn('tg', $this->pivot([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4']]));

        $this->assertSame(
            'Санҷида шуд: манбаъ — Фурӯш; давра — 01.11.2026–30.11.2026; интихоб — мағоза «Амид-4»; '
            .'формула — даромад = ҷамъи сатрҳои чекҳо; бозгашти харидорон алоҳида ҳисоб карда мешавад ва тарҳ намешавад.',
            $line,
        );
    }

    public function test_the_russian_line_is_unchanged(): void
    {
        $line = $this->lineIn('ru', $this->pivot([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4']]));

        $this->assertStringStartsWith('Проверено: источник — Продажи; период — 01.11.2026–30.11.2026; отбор — магазин «Амид-4»; формула — выручка', $line);
    }

    public function test_an_unknown_language_falls_back_to_russian(): void
    {
        $this->assertStringStartsWith('Проверено: источник — ', $this->lineIn('de', $this->pivot()));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function filterOperators(): array
    {
        $column = 'category';

        return [
            'not in' => [['column' => $column, 'operator' => 'not_in', 'value' => ['Молочные']], 'category except «Молочные»', 'категория ғайр аз «Молочные»'],
            'word starts' => [['column' => $column, 'operator' => 'word_starts', 'value' => ['молок']], 'category by words in the name «молок»', 'категория аз рӯи калимаҳои ном «молок»'],
            'contains' => [['column' => $column, 'operator' => 'contains', 'value' => ['сок']], 'category contains «сок»', 'категория дорои «сок»'],
            'starts with' => [['column' => $column, 'operator' => 'starts_with', 'value' => ['Сы']], 'category starts with «Сы»', 'категория бо «Сы» оғоз мешавад'],
            'ends with' => [['column' => $column, 'operator' => 'ends_with', 'value' => ['ы']], 'category ends with «ы»', 'категория бо «ы» анҷом меёбад'],
            'greater' => [['column' => 'quantity', 'operator' => 'gt', 'value' => [5]], 'greater than 5', 'зиёдтар аз 5'],
            'at least' => [['column' => 'quantity', 'operator' => 'gte', 'value' => [5]], 'at least 5', 'на камтар аз 5'],
            'between' => [['column' => 'quantity', 'operator' => 'between', 'value' => [5, 9]], 'from 5 to 9', 'аз 5 то 9'],
            'more than three values' => [['column' => $column, 'operator' => 'in', 'value' => ['А', 'Б', 'В', 'Г', 'Д']], 'and 2 more', 'ва боз 2'],
        ];
    }

    #[DataProvider('filterOperators')]
    public function test_filter_phrases_are_translated(array $filter, string $english, string $tajik): void
    {
        $this->assertStringContainsString($english, $this->lineIn('en', $this->pivot([$filter])));
        $this->assertStringContainsString($tajik, $this->lineIn('tg', $this->pivot([$filter])));
    }

    public function test_dates_follow_the_language(): void
    {
        $call = $this->pivot(data: ['period' => ['start' => '2026-12-01', 'end' => '2026-12-31']]);

        $this->assertStringContainsString('2026-12-01–2026-12-31 (data to 2026-12-04)', $this->lineIn('en', $call));
        $this->assertStringContainsString('01.12.2026–31.12.2026 (маълумот то 04.12.2026)', $this->lineIn('tg', $call));
        $this->assertStringContainsString('01.12.2026–31.12.2026 (данные по 04.12.2026)', $this->lineIn('ru', $call));
    }

    public function test_the_partly_loaded_day_is_said_in_every_language(): void
    {
        $call = $this->pivot(data: ['period' => ['start' => '2026-12-04', 'end' => '2026-12-04'], 'provenance_is_partial' => true], arguments: []);
        $call = new ToolCall('c1', 'run_pivot_query', [], ['success' => true, 'data' => $call->result['data'], 'provenance' => ['period' => ['is_partial' => true]]]);

        $this->assertStringContainsString('the period includes a partly loaded day — its total is understated', $this->lineIn('en', $call));
        $this->assertStringContainsString('дар давра рӯзи нопурра боршуда ҳаст', $this->lineIn('tg', $call));
        $this->assertStringContainsString('this is the last loaded day, it may be incomplete', $this->lineIn('en', $call));
    }

    public function test_access_limits_caveats_failed_checks_and_blocked_conclusions_are_translated(): void
    {
        $call = new ToolCall('c1', 'run_pivot_query', [], [
            'success' => true,
            'data' => ['table' => 'sales', 'measures' => ['revenue' => ['label' => 'Выручка']], 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'], 'data_last_available_date' => '2026-12-04'],
            'provenance' => [
                'scope' => ['limited' => true, 'stores_count' => 2],
                'checks' => [['id' => 'sales.negative', 'status' => 'fail', 'detail' => 'Check detail']],
                'conclusion_blocked_by' => ['sales.negative'],
                'metrics' => [['id' => 'revenue', 'caveat_texts' => ['x' => ['ru' => 'Русская оговорка.', 'en' => 'English caveat.', 'tg' => 'Эзоҳи тоҷикӣ.']]]],
            ],
        ]);

        $en = $this->lineIn('en', $call);
        $this->assertStringContainsString('within your stores (2)', $en);
        $this->assertStringContainsString('caveat — English caveat.', $en);
        $this->assertStringContainsString('data check failed — Check detail', $en);
        $this->assertStringContainsString('a conclusion from this data cannot be taken as an established fact (sales.negative)', $en);

        $tg = $this->lineIn('tg', $call);
        $this->assertStringContainsString('дар доираи мағозаҳои шумо (2)', $tg);
        $this->assertStringContainsString('эзоҳ — Эзоҳи тоҷикӣ.', $tg);
        $this->assertStringContainsString('санҷиши маълумот нагузашт — Check detail', $tg);
    }

    public function test_the_currency_word_follows_the_language(): void
    {
        config(['one-c.currency' => 'TJS']);
        Currency::forget();
        $call = $this->pivot();

        $this->assertStringContainsString('amounts — in somoni', $this->lineIn('en', $call));
        $this->assertStringContainsString('маблағҳо — бо сомонӣ', $this->lineIn('tg', $call));
        $this->assertStringContainsString('суммы — в сомони', $this->lineIn('ru', $call));
    }

    public function test_thresholds_use_the_decimal_sign_of_the_language(): void
    {
        $call = $this->pivot(arguments: ['materiality' => [['measure' => 'revenue', 'min_value' => 2.5]]]);

        $this->assertStringContainsString('only items where revenue is greater than 2.5', $this->lineIn('en', $call));
        $this->assertStringContainsString('танҳо мавқеъҳое, ки даромад зиёдтар аз 2,5', $this->lineIn('tg', $call));
        $this->assertStringContainsString('только позиции, где выручка больше 2,5', $this->lineIn('ru', $call));
    }

    public function test_the_line_is_cut_from_the_history_in_every_language(): void
    {
        $call = $this->pivot();

        foreach (['ru', 'en', 'tg'] as $language) {
            $answer = "Revenue is 100.\n\n".$this->lineIn($language, $call);

            $this->assertSame('Revenue is 100.', VerifiedLine::strip($answer), $language);
        }
    }

    /**
     * @return array<string, array{0: string, 1: float, 2: int, 3: string}>
     */
    public static function numbers(): array
    {
        return [
            'ru thousands' => ['ru', 1234567.891, 2, '1 234 567,89'],
            'tg thousands' => ['tg', 1234567.891, 2, '1 234 567,89'],
            'en thousands' => ['en', 1234567.891, 2, '1,234,567.89'],
            'en whole' => ['en', 1000.0, 0, '1,000'],
            'ru small' => ['ru', 12.5, 1, '12,5'],
            'en small' => ['en', 12.5, 1, '12.5'],
            'unknown language is russian' => ['de', 1234.5, 1, '1 234,5'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_follow_the_language(string $language, float $value, int $decimals, string $expected): void
    {
        $this->assertSame($expected, NumberFormat::number($value, $decimals, $language));
    }

    public function test_dates_and_decimals_of_the_helper(): void
    {
        $this->assertSame('07.12.2026', NumberFormat::date('2026-12-07', 'ru'));
        $this->assertSame('07.12.2026', NumberFormat::date('2026-12-07', 'tg'));
        $this->assertSame('2026-12-07', NumberFormat::date('2026-12-07', 'en'));
        $this->assertSame('2,5', NumberFormat::localizedDecimal('2.5', 'tg'));
        $this->assertSame('2.5', NumberFormat::localizedDecimal('2.5', 'en'));
    }

    public function test_the_helper_takes_the_application_language_when_none_is_given(): void
    {
        app()->setLocale('en');
        $this->assertSame('1,234.50', NumberFormat::number(1234.5));

        app()->setLocale('ru');
        $this->assertSame('1 234,50', NumberFormat::number(1234.5));
    }
}
