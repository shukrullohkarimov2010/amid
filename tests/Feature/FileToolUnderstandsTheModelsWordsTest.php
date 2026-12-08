<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\DatasetQueryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $queries = &$this->queries;

        $this->app->instance(ClickHouseService::class, new class($queries) extends ClickHouseService
        {
            /** @param  list<string>  $queries */
            public function __construct(private array &$queries) {}

            public function readQuery(string $query): array
            {
                $this->queries[] = $query;

                return [['sum_vyruchka_0' => 100.0]];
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
