<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\DatasetQueryTool;
use App\Services\Tools\KnowledgeBaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Инструмент файла понимает слова, которыми его зовёт маленькая модель.
 *
 * Живой прогон на файле с подписями «Выручка», «Склад», «Категория»: модель
 * присылала `revenue` и `shop`, меняла местами `agg` и `column`, звала
 * инструмент аргументами соседнего («action: get_sales»). Первое отклонялось
 * без шанса на исправление, второе успешно возвращало образец из пяти строк —
 * и первое число образца выходило в ответ как итог по категории (109 837 вместо
 * 139 107 679). Здесь проверяется ровно это, на запросе к ClickHouse, который
 * подменён записью.
 */
class FileToolUnderstandsTheModelsWordsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $queries = [];

    /** @var array{matching_rows: int, distinct: list<string>} */
    private array $fake = ['matching_rows' => 5, 'distinct' => []];

    private function user(): User
    {
        $user = User::factory()->create();

        UploadedDataset::factory()->active()->create([
            'user_id' => $user->id,
            'original_name' => 'prodazhi.xlsx',
            'clickhouse_table' => 'dataset_test',
            'columns' => [
                ['name' => 'data', 'label' => 'Дата', 'type' => 'date'],
                ['name' => 'sklad', 'label' => 'Склад', 'type' => 'string'],
                ['name' => 'kategoriya', 'label' => 'Категория', 'type' => 'string'],
                ['name' => 'vyruchka', 'label' => 'Выручка', 'type' => 'number'],
                ['name' => 'kolichestvo', 'label' => 'Количество', 'type' => 'number'],
                ['name' => 'summa', 'label' => 'Сумма', 'type' => 'number'],
                ['name' => 'summa_skidki', 'label' => 'Сумма скидки', 'type' => 'number'],
            ],
        ]);

        $this->queries = [];
        $this->fake = ['matching_rows' => 5, 'distinct' => []];
        $queries = &$this->queries;
        $fake = &$this->fake;

        $this->app->instance(ClickHouseService::class, new class($queries, $fake) extends ClickHouseService
        {
            /**
             * @param  list<string>  $queries
             * @param  array{matching_rows: int, distinct: list<string>}  $fake
             */
            public function __construct(private array &$queries, private array &$fake) {}

            public function readQuery(string $query): array
            {
                $this->queries[] = $query;

                if (str_contains($query, 'SELECT DISTINCT')) {
                    return array_map(static fn (string $value): array => ['value' => $value], $this->fake['distinct']);
                }

                if (str_contains($query, 'AS first')) {
                    return [['first' => '2026-11-01', 'last' => '2026-11-30']];
                }

                return [[
                    'sum_vyruchka_0' => 100.0,
                    'avg_vyruchka_0' => 970.88631234,
                    'matching_rows' => $this->fake['matching_rows'],
                ]];
            }
        });

        return $user;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function askTool(User $user, array $arguments): array
    {
        return app(DatasetQueryTool::class)->execute($arguments, $user);
    }

    public function test_an_english_name_reaches_the_russian_column(): void
    {
        $user = $this->user();

        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'revenue']],
            'dimensions' => ['shop'],
            'filters' => [['column' => 'date', 'operator' => 'eq', 'value' => '2026-09-01']],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('sum(`vyruchka`)', $this->queries[0]);
        $this->assertStringContainsString('`sklad`', $this->queries[0]);
        $this->assertStringContainsString('`data` = ', $this->queries[0]);
    }

    public function test_the_action_and_the_column_swapped_are_put_back(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'revenue', 'column' => 'sum']],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('sum(`vyruchka`)', $this->queries[0]);
    }

    public function test_a_label_is_matched_without_its_punctuation_and_case(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'ВЫРУЧКА']],
            'dimensions' => ['категория'],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('`kategoriya`', $this->queries[0]);
    }

    public function test_two_candidates_are_refused_rather_than_guessed(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'total']],
        ]);

        // «Сумма» и «Сумма скидки» — разные показатели; угадать значило бы ответить про другой.
        $result2 = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'сум']],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertFalse($result2['success']);
        $this->assertSame([], $this->queries);
    }

    /**
     * Живой прогон: «какой магазин принёс больше всего» → order_by «sum_vyruchka» (псевдонима без номера нет),
     * сортировка молча отбрасывалась, LIMIT 1 брал случайную группу, и называлась четвёртая по выручке.
     *
     * @return array<string, array{string}>
     */
    public static function namesTheModelCallsTheMeasure(): array
    {
        return [
            'action and column without the number' => ['sum_vyruchka'],
            'action and label' => ['sum_Выручка'],
            'action in brackets' => ['sum(Выручка)'],
            'column only' => ['vyruchka'],
            'label only' => ['Выручка'],
            'the real alias' => ['sum_vyruchka_0'],
        ];
    }

    #[DataProvider('namesTheModelCallsTheMeasure')]
    public function test_the_order_by_names_the_models_use_all_sort_by_the_total(string $orderBy): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'dimensions' => ['Склад'],
            'order_by' => $orderBy,
            'order_direction' => 'desc',
            'limit' => 1,
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('ORDER BY `sum_vyruchka_0` DESC LIMIT 1', $this->queries[0]);
    }

    public function test_an_ascending_order_by_a_dimension_by_its_label_is_kept(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'dimensions' => ['Склад'],
            'order_by' => 'Склад',
            'order_direction' => 'asc',
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('ORDER BY `sklad` ASC', $this->queries[0]);
    }

    public function test_an_average_is_rounded_by_the_code_not_left_to_the_model(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'avg', 'column' => 'Выручка']],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertSame(970.89, $result['data']['rows'][0]['avg_vyruchka_0']);
        $this->assertSame(970.89, $result['data']['totals']['avg_vyruchka_0']);
    }

    public function test_a_one_letter_slip_in_a_column_name_still_finds_the_only_column(): void
    {
        // Латинская «u» среди кириллицы — живой промах модели в прогоне по файлу.
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Вырuчка']],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('sum(`vyruchka`)', $this->queries[0]);
    }

    public function test_a_name_typed_half_in_latin_half_in_cyrillic_is_read_in_latin(): void
    {
        // «kolichest» + кириллические «во»: две правки, но в латинице это ровно имя столбца.
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => "kolichest\u{0432}\u{043e}"]],
            'dimensions' => ['Склад'],
            'order_by' => "kolichest\u{0432}\u{043e}",
            'order_direction' => 'asc',
            'limit' => 3,
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('sum(`kolichestvo`)', $this->queries[0]);
        $this->assertStringContainsString('ORDER BY `sum_kolichestvo_0` ASC LIMIT 3', $this->queries[0]);
    }

    public function test_a_name_further_than_one_letter_from_every_column_is_still_refused(): void
    {
        // Угадывание кончается на одной правке: дальше это уже другое слово.
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручкаааа']],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertSame([], $this->queries);
    }

    public function test_a_text_filter_ignores_spaces_inside_the_stored_value(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-4']],
        ]);

        // В файле «Амид- 4 (Шелкокомбинат)»: без этого отбор молча не находил ничего.
        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString("replaceRegexpAll(`sklad`, '\\\\s+', '')", $this->queries[0]);
        $this->assertStringContainsString("'Амид-4'", $this->queries[0]);
    }

    public function test_a_text_filter_that_found_another_value_says_which(): void
    {
        $user = $this->user();
        $this->fake['distinct'] = ['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'];

        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-1']],
        ]);

        $match = $result['data']['text_filter_matches'][0];
        $this->assertSame('Склад', $match['column']);
        $this->assertSame(['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'], $match['matched_values']);
        $this->assertStringContainsString('одно значение', $match['note']);
    }

    public function test_a_text_filter_that_matched_several_values_names_them(): void
    {
        $user = $this->user();
        $this->fake['distinct'] = ['Магазин Амид-1', 'Магазин Амид-19'];

        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-1']],
        ]);

        $match = $result['data']['text_filter_matches'][0];
        $this->assertCount(2, $match['matched_values']);
        $this->assertStringContainsString('несколькими значениями', $match['note']);
    }

    public function test_a_text_filter_that_matched_exactly_what_was_named_adds_nothing(): void
    {
        $user = $this->user();
        $this->fake['distinct'] = ['Амид- 4'];

        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-4']],
        ]);

        $this->assertArrayNotHasKey('text_filter_matches', $result['data']);
    }

    public function test_an_empty_selection_says_what_period_the_file_covers(): void
    {
        $user = $this->user();
        $this->fake['matching_rows'] = 0;

        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Дата', 'operator' => 'gte', 'value' => '2026-10-01']],
        ]);

        $this->assertStringContainsString('с 2026-11-01 по 2026-11-30', $result['data']['empty_result']['note']);
        $this->assertArrayNotHasKey('matching_rows', $result['data']['totals']);
    }

    public function test_an_empty_text_selection_says_when_the_text_is_in_another_column(): void
    {
        $user = $this->user();
        $this->fake['matching_rows'] = 0;
        $this->fake['distinct'] = ['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'];

        // «Амид-19» отобрали по столбцу «Категория», а это значение другого столбца.
        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [['column' => 'Категория', 'operator' => 'contains', 'value' => 'Амид-19']],
        ]);

        $note = $result['data']['empty_result']['note'];
        $this->assertStringContainsString('есть в другом столбце', $note);
        $this->assertStringContainsString('Магазин Амид-19', $note);
    }

    public function test_two_different_equalities_on_one_column_are_called_out_as_empty_by_construction(): void
    {
        $user = $this->user();
        $this->fake['matching_rows'] = 0;
        $this->fake['distinct'] = ['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'];

        // «Сравни Амид-19 и Амид-4» модель записала двумя равенствами по «Категории» через «И».
        $result = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [
                ['column' => 'Категория', 'operator' => 'eq', 'value' => 'Амид-19'],
                ['column' => 'Категория', 'operator' => 'eq', 'value' => 'Амид-4'],
            ],
        ]);

        $note = $result['data']['empty_result']['note'];
        $this->assertStringContainsString('соединены «И»', $note);
        $this->assertStringContainsString('dimensions', $note);
        $this->assertStringContainsString('есть в другом столбце', $note);
    }

    public function test_two_different_contains_on_one_column_are_called_out_but_nested_texts_are_not(): void
    {
        $user = $this->user();
        $this->fake['matching_rows'] = 0;

        $apart = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [
                ['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-19'],
                ['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-4'],
            ],
        ]);
        $nested = $this->askTool($user, [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'filters' => [
                ['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-1'],
                ['column' => 'Склад', 'operator' => 'contains', 'value' => 'Амид-19'],
            ],
        ]);

        $this->assertStringContainsString('соединены «И»', $apart['data']['empty_result']['note']);
        $this->assertStringNotContainsString('соединены «И»', $nested['data']['empty_result']['note']);
    }

    public function test_a_selection_with_rows_has_no_empty_note(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
        ]);

        $this->assertArrayNotHasKey('empty_result', $result['data']);
    }

    /** Пустая база знаний: вектор запроса есть, документов нет. */
    private function emptyKnowledgeBase(): void
    {
        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn(array_fill(0, 8, 0.1));
        $this->app->instance(LLMDriver::class, $llm);
    }

    public function test_an_empty_knowledge_base_answer_points_to_the_file_tool_while_a_table_is_active(): void
    {
        $user = $this->user();
        $this->emptyKnowledgeBase();

        // Без подсказки модель отвечала «у меня нет инструмента» на «сравни Амид-19 и Амид-4 по выручке».
        $result = app(KnowledgeBaseTool::class)->execute(['query' => 'выручка Амид-19'], $user);

        $this->assertStringContainsString('query_uploaded_file', (string) $result['message']);
    }

    public function test_an_empty_knowledge_base_answer_stays_plain_without_a_file(): void
    {
        $this->emptyKnowledgeBase();

        $result = app(KnowledgeBaseTool::class)->execute(['query' => 'возврат товара'], User::factory()->create());

        $this->assertStringNotContainsString('query_uploaded_file', (string) $result['message']);
    }

    public function test_an_order_by_that_cannot_be_understood_is_refused_instead_of_dropped(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка']],
            'dimensions' => ['Склад'],
            'order_by' => 'самый_лучший',
            'limit' => 1,
        ]);

        // Запрос без ORDER BY с LIMIT 1 вернул бы случайную строку под видом лидера.
        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('sum_vyruchka_0', (string) $result['error']);
        $this->assertSame([], $this->queries);
    }

    public function test_an_order_by_with_two_totals_of_one_column_is_refused_not_guessed(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'Выручка'], ['agg' => 'avg', 'column' => 'Выручка']],
            'dimensions' => ['Склад'],
            'order_by' => 'Выручка',
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame([], $this->queries);
    }

    public function test_a_column_that_does_not_exist_is_still_refused_with_the_real_list(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'квазар']],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('vyruchka', $result['error']);
        $this->assertStringContainsString('повтори вызов', $result['error']);
        $this->assertSame([], $this->queries);
    }

    public function test_arguments_of_another_tool_are_refused_instead_of_returning_a_sample(): void
    {
        $result = $this->askTool($this->user(), ['action' => 'get_sales', 'period' => 'all']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('action', $result['error']);
        $this->assertArrayNotHasKey('sample_rows', $result['data'] ?? []);
        $this->assertSame([], $this->queries, 'отказ не должен ходить в витрину');
    }

    public function test_a_bare_call_still_describes_the_file(): void
    {
        $result = $this->askTool($this->user(), []);

        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('sample_rows', $result['data']);
    }

    public function test_a_dimension_listed_among_the_measures_without_an_action_becomes_a_dimension(): void
    {
        $result = $this->askTool($this->user(), [
            'measures' => [['agg' => 'sum', 'column' => 'revenue'], ['agg' => null, 'column' => 'category']],
            'dimensions' => ['category'],
        ]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('GROUP BY `kategoriya`', $this->queries[0]);
        $this->assertStringContainsString('sum(`vyruchka`)', $this->queries[0]);
    }

    public function test_dimensions_alone_list_the_values_with_a_row_count(): void
    {
        $result = $this->askTool($this->user(), ['measures' => [], 'dimensions' => ['Магазины']]);

        $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
        $this->assertStringContainsString('count(`sklad`)', $this->queries[0]);
        $this->assertStringContainsString('GROUP BY `sklad`', $this->queries[0]);
        $this->assertArrayNotHasKey('sample_rows', $result['data'] ?? []);
        $this->assertStringContainsString('LIMIT 200', $this->queries[0], 'перечень не обрезается двадцатью');
        $this->assertStringContainsString('Различных значений в столбце «Склад»: 1.', $result['data']['summary']);
    }

    public function test_dimensions_alone_with_an_unknown_column_are_refused(): void
    {
        $result = $this->askTool($this->user(), ['dimensions' => ['квазар']]);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertSame([], $this->queries);
    }

    public function test_the_description_states_the_row_count_in_a_ready_sentence(): void
    {
        $result = $this->askTool($this->user(), []);

        $this->assertStringContainsString('строк:', $result['data']['summary']);
        $this->assertStringContainsString('не итог', $result['data']['summary']);
    }
}
