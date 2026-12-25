<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\SqlChat\CaveatRelevance;
use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\SqlClauses;
use App\Services\SqlChat\SqlWidgetBuilder;
use App\Services\SqlChat\TopicCheck;
use App\Services\SqlChat\TopicColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Ответ по теме вопроса: сначала ответ, без служебных колонок, оговорок и виджетов не по делу.
 */
class TopicFocusTest extends TestCase
{
    private function column(string $name, string $title, string $kind = ColumnMeaning::NUMBER, ?string $unit = null): ColumnMeaning
    {
        return new ColumnMeaning($name, $title, $kind, $kind === ColumnMeaning::MONEY ? 'сомони' : null, $unit);
    }

    public function test_service_columns_are_hidden_until_they_are_asked_for(): void
    {
        $meanings = [
            'sku' => $this->column('sku', 'Артикул', ColumnMeaning::LABEL),
            'product_name' => $this->column('product_name', 'Товар', ColumnMeaning::LABEL),
            'days_idle' => $this->column('days_idle', 'Дней без продаж'),
            'stores_without_cost' => $this->column('stores_without_cost', 'Магазинов с остатком без себестоимости'),
            'stock_date' => $this->column('stock_date', 'Дата остатков', ColumnMeaning::DATE),
            'days_in_data' => $this->column('days_in_data', 'Дней с данными'),
        ];
        $result = new SqlResult(array_keys($meanings), [], [
            ['sku' => 'А1', 'product_name' => 'Торт', 'days_idle' => 94, 'stores_without_cost' => 0, 'stock_date' => '2026-12-10', 'days_in_data' => 30],
            ['sku' => 'А2', 'product_name' => 'Кази', 'days_idle' => 93, 'stores_without_cost' => 1, 'stock_date' => '2026-12-10', 'days_in_data' => 30],
        ], 0.1, false);

        $this->assertEqualsCanonicalizing(['sku', 'stores_without_cost', 'stock_date', 'days_in_data'], TopicColumns::offTopic('какие товары дольше всего лежат без продаж', $result, $meanings));
        $this->assertNotContains('sku', TopicColumns::offTopic('дай артикулы залежалых товаров', $result, $meanings));
        $this->assertNotContains('days_in_data', TopicColumns::offTopic('за сколько дней есть данные', $result, $meanings));
    }

    public function test_background_caveats_move_out_of_the_answer_and_material_ones_stay(): void
    {
        $result = new SqlResult(['supplier'], [], [['supplier' => 'Амид РЦ']], 0.1, false);
        $material = 'Маржа посчитана только по строкам продаж с известной себестоимостью: строки без неё в маржу не вошли.';
        $internal = 'Среди поставщиков есть внутренний распределительный центр «Амид РЦ»: его поставки — перемещение внутри компании, а не внешняя закупка.';
        $snapshot = 'Остатки — снимок на одну дату: истории остатков в данных нет.';

        [$body, $background] = CaveatRelevance::split([$material, $internal, $snapshot], $result, []);

        $this->assertSame([$material, $internal], $body);
        $this->assertSame([$snapshot], $background);
    }

    public function test_the_first_sentence_has_to_answer_the_question(): void
    {
        $meanings = ['category' => $this->column('category', 'Категория', ColumnMeaning::LABEL), 'change' => $this->column('change', 'Изменение', ColumnMeaning::MONEY)];
        $result = new SqlResult(['category', 'change'], [], [['category' => 'Колы', 'change' => -5]], 0.1, false);

        $this->assertSame('Сильнее всего упали колы.', TopicCheck::withoutPreamble('Сравниваю одинаковые отрезки. Сильнее всего упали колы.'));
        $this->assertSame('Считаю по всей сети.', TopicCheck::withoutPreamble('Считаю по всей сети.'));
        $this->assertTrue(TopicCheck::answers('какие категории упали', 'Сильнее всего упали колы.', $result, $meanings));
        $this->assertFalse(TopicCheck::answers('какие категории упали', 'Ниже приведено сравнение двух месяцев.', $result, $meanings));
        $this->assertFalse(TopicCheck::answers('сколько продали колы', 'Ниже приведены продажи колы.', $result, $meanings));
        $this->assertTrue(TopicCheck::answers('сколько продали колы', 'Таких продаж нет.', $result, $meanings));
    }

    #[DataProvider('talkWithTheCheck')]
    public function test_the_reader_never_sees_the_model_arguing_with_the_number_check(string $written, string $shown): void
    {
        $this->assertSame($shown, TopicCheck::withoutPreamble($written));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function talkWithTheCheck(): array
    {
        return [
            'в начале ответа' => [
                "Перепроверил: все шесть перечисленных чисел есть в таблице, и это не мои подсчёты. Поэтому оставляю их без изменений.\n\nОт поставщиков пришло 8 395 767 шт.",
                'От поставщиков пришло 8 395 767 шт.',
            ],
            'в середине ответа' => [
                "От поставщиков пришло 8 395 767 шт.\n\nЯ сверил указанные вами числа с таблицей: все шесть стоят в колонках, поэтому оставляю их.\n\nСо складов — 2 765 908 шт.",
                "От поставщиков пришло 8 395 767 шт.\n\nСо складов — 2 765 908 шт.",
            ],
            'обычный ответ не меняется' => [
                'Проверить стоит Амид-13: там 1 055 товаров. Поэтому начните с этого магазина.',
                'Проверить стоит Амид-13: там 1 055 товаров. Поэтому начните с этого магазина.',
            ],
            'кроме спора ничего нет — текст остаётся' => ['Перепроверил: число есть в таблице.', 'Перепроверил: число есть в таблице.'],
        ];
    }

    public function test_advice_is_offered_only_for_problem_or_action_questions(): void
    {
        $this->assertTrue(TopicCheck::wantsAdvice('почему в ноябре упала выручка'));
        $this->assertTrue(TopicCheck::wantsAdvice('что делать с товарами без продаж'));
        $this->assertFalse(TopicCheck::wantsAdvice('сколько Coca-Cola продали в ноябре'));
    }

    public function test_a_falling_ranking_starts_with_the_biggest_fall_and_a_proportional_matrix_is_dropped(): void
    {
        $meanings = [
            'category' => $this->column('category', 'Категория', ColumnMeaning::LABEL),
            'change' => $this->column('change', 'Изменение выручки', ColumnMeaning::MONEY),
        ];
        $rows = [['category' => 'Колы', 'change' => -900], ['category' => 'Чай', 'change' => -500], ['category' => 'Мясо', 'change' => -100]];
        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null, question: 'какие категории упали сильнее всего');
        $list = $widgets[array_search('top-list', array_column($widgets, 'type'), true)];

        $this->assertStringStartsWith('Наибольшее снижение', $list['title']);
        $this->assertSame('Колы', $list['items'][0]['label']);

        $meanings = [
            'product_name' => $this->column('product_name', 'Товар', ColumnMeaning::LABEL),
            'receipts' => $this->column('receipts', 'Чеков', ColumnMeaning::NUMBER),
            'share' => $this->column('share', 'Доля чеков', ColumnMeaning::PERCENT),
        ];
        $rows = array_map(static fn (int $i): array => ['product_name' => 'Товар '.$i, 'receipts' => 1000 - $i * 100, 'share' => (1000 - $i * 100) / 50], range(0, 7));
        $widgets = (new SqlWidgetBuilder)->build(new SqlResult(array_keys($meanings), [], $rows, 0.1, false), $meanings, null, null, question: 'что покупают вместе с хлебом');

        $this->assertNotContains('quadrant', array_column($widgets, 'type'));
        $this->assertGreaterThanOrEqual(SqlWidgetBuilder::MIN_WIDGETS, count($widgets));
        $this->assertLessThanOrEqual(SqlWidgetBuilder::MAX_WIDGETS, count($widgets));
    }

    public function test_idle_days_of_a_product_are_taken_from_the_place_where_it_still_sells(): void
    {
        $byProduct = 'SELECT product_name, max(days_without_sales) AS idle FROM stock_coverage WHERE available_real > 0 GROUP BY product_name ORDER BY idle DESC';

        $this->assertStringContainsString('min(days_without_sales)', (string) SqlClauses::idleByPlaceMaximum($byProduct));
        $this->assertNull(SqlClauses::idleByPlaceMaximum('SELECT store, product_name, max(days_without_sales) AS idle FROM stock_coverage GROUP BY store, product_name'));
        $this->assertNull(SqlClauses::idleByPlaceMaximum('SELECT max(days_without_sales) AS idle FROM stock_coverage'));
    }

    public function test_a_change_counted_by_the_alphabet_of_period_names_is_noticed(): void
    {
        $sql = "WITH m AS (SELECT if(date < '2026-12-01', 'Ноябрь', 'Декабрь') AS month_name, sum(revenue) AS total FROM sales GROUP BY month_name) "
            .'SELECT month_name, total - lagInFrame(total) OVER (ORDER BY month_name) AS change FROM m';

        $this->assertTrue(SqlClauses::lagsOverTextLabel($sql));
        $this->assertFalse(SqlClauses::lagsOverTextLabel('SELECT toStartOfMonth(date) AS month, lagInFrame(sum(revenue)) OVER (ORDER BY month) AS before FROM sales GROUP BY month'));
    }

    public function test_a_claim_the_table_does_not_support_is_noticed(): void
    {
        $months = ['month' => $this->column('month', 'Месяц', ColumnMeaning::DATE), 'revenue' => $this->column('revenue', 'Выручка', ColumnMeaning::MONEY)];
        $series = new SqlResult(array_keys($months), [], [['month' => '2026-10-01', 'revenue' => 79], ['month' => '2026-11-01', 'revenue' => 84], ['month' => '2026-12-01', 'revenue' => 83]], 0.1, false);

        $this->assertNotNull(TopicCheck::contradiction('сравни по месяцам', 'Выручка растёт от месяца к месяцу.', $series, $months));
        $this->assertNull(TopicCheck::contradiction('сравни по месяцам', 'Больше всего выручки в ноябре.', $series, $months));
        $this->assertNotNull(TopicCheck::contradiction('сравни по месяцам', 'Выручка по месяцам падала: в октябре 79, в декабре 83.', $series, $months));
        $this->assertNull(TopicCheck::contradiction('сравни по месяцам', 'Выручка по месяцам: больше всего в ноябре.', $series, $months));

        $meanings = ['category' => $this->column('category', 'Категория', ColumnMeaning::LABEL), 'change' => $this->column('change', 'Изменение', ColumnMeaning::MONEY), 'percent' => $this->column('percent', 'Изменение, %', ColumnMeaning::PERCENT)];
        $ranking = new SqlResult(array_keys($meanings), [], [
            ['category' => 'Мясо говядина', 'change' => -900, 'percent' => -6],
            ['category' => 'Колы', 'change' => -500, 'percent' => -15],
            ['category' => 'Яйца сюрприз', 'change' => -100, 'percent' => -64],
        ], 0.1, false);

        $this->assertStringContainsString('Мясо говядина', (string) TopicCheck::contradiction('какие категории упали сильнее всего', 'Сильнее всего упали яйца сюрприз.', $ranking, $meanings));
        $this->assertNull(TopicCheck::contradiction('какие категории упали сильнее всего', 'Сильнее всего упало мясо.', $ranking, $meanings));
    }
}
