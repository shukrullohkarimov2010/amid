<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\DTO\ToolCall;
use App\Services\Agent\ChartClaimGuard;
use App\Services\Charts\RequestedChartType;
use App\Services\Charts\WidgetBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Тип графика из вопроса («круговой», «кольцевой», «линейный», «столбчатой») и честность текста о нём.
 *
 * Найдено сквозной проверкой в браузере: просьба «круговой диаграммой» рисовала горизонтальные столбцы,
 * а ответ утверждал «показана на круговой диаграмме»; модель вставляла в текст блок ```mermaid pie.
 */
class RequestedChartTypeTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function panel(array $rows, string $question): array
    {
        return (new WidgetBuilder)->build([
            new ToolCall(id: '1', name: 'get_sales', arguments: [], result: [
                'success' => true,
                'data' => ['rows' => $rows],
            ]),
        ], $question);
    }

    /** @return list<array<string, mixed>> */
    private function categories(int $count): array
    {
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['category' => 'Категория '.$i, 'revenue' => 1000.0 * ($count - $i + 1)];
        }

        return $rows;
    }

    /** @return array<string, array{string, ?string}> */
    public static function questions(): array
    {
        return [
            'круговой' => ['Покажи долю категорий круговой диаграммой', 'pie'],
            'кольцевая' => ['Выручка по форматам кольцевой диаграммой', 'doughnut'],
            'линейный' => ['Динамика выручки линейным графиком', 'line'],
            'линейная диаграмма' => ['Нужна линейная диаграмма продаж', 'line'],
            'столбчатой' => ['Выручка по магазинам в виде столбчатой диаграммы', 'bar'],
            'горизонтальные' => ['Покажи горизонтальные столбцы по категориям', 'hbar'],
            'без типа' => ['Выручка по категориям за октябрь', null],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_chart_type_is_read_from_the_question(string $question, ?string $expected): void
    {
        $this->assertSame($expected, RequestedChartType::fromQuestion($question));
    }

    public function test_a_circle_is_drawn_when_the_data_are_parts_of_a_whole(): void
    {
        $panel = $this->panel($this->categories(4), 'Покажи долю категорий круговой диаграммой');

        $this->assertSame('pie', $panel[array_key_first(array_filter($panel, static fn (array $w): bool => $w['type'] === 'pie'))]['type']);
        $this->assertNotContains('hbar', array_column($panel, 'type'));
    }

    public function test_a_ring_is_drawn_for_a_ring_request(): void
    {
        $panel = $this->panel($this->categories(5), 'Выручка по категориям кольцевой диаграммой');

        $this->assertContains('doughnut', array_column($panel, 'type'));
    }

    public function test_a_circle_is_not_drawn_for_eighteen_categories(): void
    {
        $panel = $this->panel($this->categories(18), 'Долю категорий круговой диаграммой');

        $this->assertNotContains('pie', array_column($panel, 'type'));
        $this->assertContains('hbar', array_column($panel, 'type'));
    }

    public function test_the_request_does_not_change_the_numbers(): void
    {
        $plain = $this->panel($this->categories(4), 'Выручка по категориям');
        $asked = $this->panel($this->categories(4), 'Выручка по категориям круговой диаграммой');

        $firstPlain = array_values(array_filter($plain, static fn (array $w): bool => isset($w['datasets'])))[0];
        $firstAsked = array_values(array_filter($asked, static fn (array $w): bool => $w['type'] === 'pie'))[0];

        $this->assertSame($firstPlain['datasets'][0]['data'], $firstAsked['datasets'][0]['data']);
        $this->assertSame($firstPlain['labels'], $firstAsked['labels']);
    }

    public function test_the_text_never_names_a_chart_type_the_widgets_do_not_have(): void
    {
        $panel = $this->panel($this->categories(18), 'Долю категорий круговой диаграммой');
        $text = (new ChartClaimGuard)->reconcile('Доля категорий показана на круговой диаграмме справа.', $panel, 'Долю категорий круговой диаграммой');

        $this->assertStringContainsString('показана на диаграмме справа', $text);
        $this->assertStringContainsString('вы просили: круговая диаграмма', $text);
        $this->assertStringContainsString('частей 18', $text);
        $this->assertStringContainsString('горизонтальные столбцы', $text);
    }

    public function test_a_true_claim_is_left_alone_and_no_note_is_added(): void
    {
        $question = 'Покажи долю категорий круговой диаграммой';
        $panel = $this->panel($this->categories(4), $question);
        $text = (new ChartClaimGuard)->reconcile('Доли показаны на круговой диаграмме.', $panel, $question);

        $this->assertSame('Доли показаны на круговой диаграмме.', $text);
    }

    public function test_a_diagram_drawn_by_code_is_removed_from_the_text(): void
    {
        $guard = new ChartClaimGuard;
        $text = "Выручка по форматам:\n\n```mermaid\npie title Форматы\n  \"Супермаркет\" : 42\n```\n\nИтог ниже.";

        $cleaned = $guard->reconcile($text, [], null);

        $this->assertStringNotContainsString('mermaid', $cleaned);
        $this->assertStringNotContainsString('pie title', $cleaned);
        $this->assertStringContainsString('Выручка по форматам', $cleaned);
        $this->assertStringContainsString('Итог ниже', $cleaned);

        $bars = "Вот график:\n```text\nА ██████ 60\nБ ███ 30\n```";
        $this->assertStringNotContainsString('██', $guard->withoutPseudoDiagrams($bars));
    }

    public function test_an_ordinary_code_block_is_not_touched(): void
    {
        $text = "Пример:\n```text\nколонка1 | колонка2\n```";

        $this->assertSame($text, (new ChartClaimGuard)->withoutPseudoDiagrams($text));
    }

    public function test_the_system_prompt_forbids_drawing_charts_in_text(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../../app/Services/Agent/AgentService.php');

        $this->assertStringContainsString('NEVER draw charts or diagrams in the answer text', $source);
    }
}
