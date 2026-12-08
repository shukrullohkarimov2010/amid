<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Charts\WidgetBuilder;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\DatasetQueryTool;
use App\Support\Measures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Панель по загруженному файлу говорит по-русски.
 *
 * Живой случай: по файлу спросили «какие бренды продаются лучше», и виджеты
 * вышли с заголовками «Лидеры: avg_roznichnaya_cena_rub_0». Столбец файла
 * «Розничная цена, руб» превращается в служебное имя, показатель с действием —
 * в `avg_…_0`, и в словаре подписей таких имён быть не может: файлы у каждого
 * свои. Подпись знает инструмент, поэтому он её объявляет, а панель берёт.
 */
class UploadedFileWidgetsSpeakRussianTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $answer = [];

    private function dataset(User $user): UploadedDataset
    {
        return UploadedDataset::factory()->active()->create([
            'user_id' => $user->id,
            'original_name' => 'prodmag.xlsx',
            'clickhouse_table' => 'dataset_test',
            'columns' => [
                ['name' => 'naimenovanie_tovara', 'label' => 'Наименование товара', 'type' => 'string'],
                ['name' => 'roznichnaya_cena_rub', 'label' => 'Розничная цена, руб', 'type' => 'number'],
                ['name' => 'kolichestvo', 'label' => 'Количество', 'type' => 'number'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function ask(User $user): array
    {
        $this->answer = [];

        foreach ([904, 891, 824, 822, 801, 789, 741, 699, 665, 640] as $index => $price) {
            $this->answer[] = ['naimenovanie_tovara' => 'Товар '.($index + 1), 'avg_roznichnaya_cena_rub_0' => $price, 'sum_kolichestvo_1' => 100 + $index * 7];
        }

        $rows = $this->answer;

        $this->app->instance(ClickHouseService::class, new class($rows) extends ClickHouseService
        {
            /** @param  list<array<string, mixed>>  $rows */
            public function __construct(private readonly array $rows) {}

            public function readQuery(string $query): array
            {
                return str_contains($query, 'GROUP BY') ? $this->rows : [['avg_roznichnaya_cena_rub_0' => 780.0, 'sum_kolichestvo_1' => 1000.0]];
            }
        });

        return app(DatasetQueryTool::class)->execute([
            'measures' => [
                ['agg' => 'avg', 'column' => 'roznichnaya_cena_rub'],
                ['agg' => 'sum', 'column' => 'kolichestvo'],
            ],
            'dimensions' => ['naimenovanie_tovara'],
        ], $user);
    }

    public function test_the_tool_declares_a_russian_label_for_every_field_it_returns(): void
    {
        $user = User::factory()->create();
        $this->dataset($user);

        $result = $this->ask($user);

        $this->assertTrue($result['success']);
        $this->assertSame([
            'naimenovanie_tovara' => 'Наименование товара',
            'avg_roznichnaya_cena_rub_0' => 'Розничная цена, руб (среднее)',
            'sum_kolichestvo_1' => 'Количество (сумма)',
        ], $result['data']['field_labels']);

        foreach (array_keys($result['data']['rows'][0]) as $field) {
            $this->assertArrayHasKey($field, $result['data']['field_labels'], "У поля {$field} нет русской подписи.");
        }
    }

    public function test_the_panel_uses_the_declared_labels_everywhere(): void
    {
        $user = User::factory()->create();
        $this->dataset($user);
        $result = $this->ask($user);

        Log::spy();

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'query_uploaded_file', arguments: [], result: $result)]);

        $texts = [];
        array_walk_recursive($panel, static function (mixed $value, mixed $key) use (&$texts): void {
            if (in_array($key, ['title', 'caption', 'measure', 'x_label', 'y_label', 'size_label'], true) && is_string($value)) {
                $texts[] = $value;
            }
        });

        foreach ($texts as $text) {
            $this->assertFalse(Measures::looksLikeIdentifier($text), "На панели служебное имя: {$text}");
        }

        $titles = array_column($panel, 'title');

        $this->assertContains('Лидеры: Розничная цена, руб (среднее)', $titles);
        // Правило 80/20 по средней цене не строится: доля среднего в сумме средних ничего не значит.
        $this->assertNotContains('Правило 80/20: Розничная цена, руб (среднее)', $titles);
        $this->assertContains('Сводка: Розничная цена, руб (среднее)', $titles);

        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_chart_is_titled_by_the_file_column_it_is_split_by(): void
    {
        $user = User::factory()->create();
        $this->dataset($user);
        $result = $this->ask($user);

        $panel = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'query_uploaded_file', arguments: [], result: $result)]);
        $chart = array_values(array_filter($panel, static fn (array $widget): bool => isset($widget['datasets'])))[0];

        $this->assertStringStartsWith('По: Наименование товара', $chart['title']);
        $this->assertSame('Розничная цена, руб (среднее)', $chart['datasets'][0]['title']);
    }

    public function test_labels_of_one_answer_do_not_leak_into_the_next(): void
    {
        $user = User::factory()->create();
        $this->dataset($user);
        $result = $this->ask($user);

        (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'query_uploaded_file', arguments: [], result: $result)]);

        $this->assertSame('avg_roznichnaya_cena_rub_0', Measures::title('avg_roznichnaya_cena_rub_0'), 'Подпись прошлого ответа осталась в памяти.');
    }

    /** Сторож: подпись без перевода не молчит, а пишется в журнал. */
    public function test_an_untranslated_field_is_reported(): void
    {
        Log::spy();

        (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'tool', arguments: [], result: ['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'mystery_metric_7' => 10.0],
            ['category' => 'B', 'mystery_metric_7' => 20.0],
            ['category' => 'C', 'mystery_metric_7' => 15.0],
        ]]])]);

        Log::shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => in_array('mystery_metric_7', $context['fields'] ?? [], true))->atLeast()->once();
    }

    /** Подписи из общего словаря не считаются ошибкой. */
    public function test_known_fields_raise_no_alarm(): void
    {
        Log::spy();

        (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'tool', arguments: [], result: ['success' => true, 'data' => ['rows' => [
            ['category' => 'A', 'revenue' => 10.0, 'average_check' => 4.0],
            ['category' => 'B', 'revenue' => 20.0, 'average_check' => 5.0],
            ['category' => 'C', 'revenue' => 15.0, 'average_check' => 3.0],
        ]]])]);

        Log::shouldNotHaveReceived('warning');
    }
}
