<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use Tests\TestCase;

/**
 * Ответ по загруженному файлу: рейтинг из названного числа строк приходит целиком, а слово «мало»
 * без названного показателя сопровождается оговоркой, по какому показателю список.
 *
 * Живой прогон: «топ 5 магазинов по выручке и по количеству» — в тексте три строки из пяти;
 * «какие продукты мало продаются» — список по количеству без слова о том, что по выручке он другой.
 */
final class FileAnswerIsCompleteTest extends TestCase
{
    use RefreshDatabase;

    private function activeUser(): User
    {
        $user = User::factory()->create();

        UploadedDataset::factory()->active()->create(['user_id' => $user->id, 'clickhouse_table' => 'dataset_test']);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<array<string, mixed>>  $rows
     */
    private function fileCall(array $arguments, array $rows): ToolCall
    {
        return new ToolCall('1', 'query_uploaded_file', $arguments, [
            'success' => true,
            'data' => [
                'rows' => $rows,
                'truncated' => true,
                'field_labels' => [
                    'magazin' => 'Магазин',
                    'sum_vyruchka_0' => 'Выручка (сумма)',
                    'sum_kolichestvo_1' => 'Количество (сумма)',
                ],
            ],
        ]);
    }

    private function notes(string $answer, ToolCall $call, string $question, ?User $user): string
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('withFileNotes');

        return (string) $method->invoke($agent, $answer, [$call], $question, $user);
    }

    /** @return list<array<string, mixed>> */
    private function stores(): array
    {
        return [
            ['magazin' => 'Амид-19', 'sum_vyruchka_0' => 366280.35, 'sum_kolichestvo_1' => 6976.91],
            ['magazin' => 'Амид-8', 'sum_vyruchka_0' => 275426.65, 'sum_kolichestvo_1' => 6029.5],
            ['magazin' => 'Амид-5', 'sum_vyruchka_0' => 248713.49, 'sum_kolichestvo_1' => 4702.66],
            ['magazin' => 'Амид-2', 'sum_vyruchka_0' => 201236.8, 'sum_kolichestvo_1' => 3557.23],
            ['magazin' => 'Амид-3', 'sum_vyruchka_0' => 155487.59, 'sum_kolichestvo_1' => 2576.38],
        ];
    }

    public function test_the_missing_rows_of_a_file_ranking_are_added_from_the_tool_data(): void
    {
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'limit' => 5], $this->stores());

        $result = $this->notes('Лидирует Амид-19, затем Амид-8 и Амид-5.', $call, 'Топ 5 магазинов по выручке и по количеству', $this->activeUser());

        $this->assertStringContainsString('Полный список (5)', $result);
        $this->assertStringContainsString('4. Амид-2 — 201 236,80; 3 557,23', $result);
        $this->assertStringContainsString('5. Амид-3 — 155 487,59; 2 576,38', $result);
    }

    public function test_a_complete_file_answer_is_left_alone(): void
    {
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'limit' => 5], $this->stores());
        $answer = 'Амид-19, Амид-8, Амид-5, Амид-2, Амид-3.';

        $this->assertSame($answer, $this->notes($answer, $call, 'Топ 5 магазинов по выручке', $this->activeUser()));
    }

    public function test_nothing_is_added_when_no_file_is_active(): void
    {
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'limit' => 5], $this->stores());

        $this->assertSame('Амид-19.', $this->notes('Амид-19.', $call, 'Топ 5 магазинов', User::factory()->create()));
    }

    public function test_a_least_sold_list_without_a_named_measure_says_which_measure_it_is_ordered_by(): void
    {
        $rows = [
            ['magazin' => 'Амид-4', 'sum_vyruchka_0' => 106270.62, 'sum_kolichestvo_1' => 1704.48],
            ['magazin' => 'Амид-3', 'sum_vyruchka_0' => 155487.59, 'sum_kolichestvo_1' => 2576.38],
        ];
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'order_by' => 'kolichestvo', 'order_direction' => 'asc', 'limit' => 10], $rows);

        $result = $this->notes('Меньше всего продаётся в Амид-4 и Амид-3.', $call, 'Какие продукты мало продаются?', $this->activeUser());

        $this->assertStringContainsString('Слово «мало» в вопросе не определено', $result);
        $this->assertStringContainsString('по показателю «Количество (сумма)»', $result);
    }

    public function test_a_named_measure_needs_no_note(): void
    {
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'order_by' => 'vyruchka', 'order_direction' => 'asc', 'limit' => 10], $this->stores());
        $answer = 'Меньше всего выручки у Амид-3.';

        $this->assertSame($answer, $this->notes($answer, $call, 'Какие товары мало продаются по выручке?', $this->activeUser()));
    }

    public function test_a_why_question_gets_no_note(): void
    {
        $call = $this->fileCall(['dimensions' => ['Магазин'], 'order_direction' => 'asc', 'limit' => 10], $this->stores());
        $answer = 'Причина в другом.';

        $this->assertSame($answer, $this->notes($answer, $call, 'Почему мало продаётся в Амид-3?', $this->activeUser()));
    }
}
