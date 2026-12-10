<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Services\Agent\ClarificationBuilder;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Уточняющий вопрос с вариантами вместо заглушки «я не понял, переформулируйте».
 *
 * Варианты составляет код, и главное его свойство — не предлагать того, до чего маршрут не дойдёт:
 * каждый вариант обязан получить план, не называть несуществующих сущностей и не повторять
 * вопрос, который человек только что написал.
 */
final class ClarificationBuilderTest extends TestCase
{
    private ClarificationBuilder $builder;

    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(warehouses: [
            'Гипермаркет Москва Северный', 'Супермаркет Москва Заречный', 'Экспресс Москва Парковый',
            'Гипермаркет Омск Северный', 'Супермаркет Нижний Новгород Заречный', 'РЦ Центральный',
        ]);

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );

        $this->builder = new ClarificationBuilder($this->planner, $assortment);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_every_option_is_a_question_the_planner_can_route(): void
    {
        foreach (['помоги с отчётом', 'дай сводку за сентябрь 2026', 'маржа', 'лимонад'] as $question) {
            $clarification = $this->builder->forMisunderstood($question);

            $this->assertNotNull($clarification, $question);
            $this->assertNotEmpty($clarification['options'], $question);
            $this->assertLessThanOrEqual(4, count($clarification['options']));
            $this->assertSame($clarification['options'], array_values(array_unique($clarification['options'])), 'Варианты повторяются.');

            foreach ($clarification['options'] as $option) {
                $this->assertNotSame([], $this->planner->planAll($option), "Вариант «{$option}» остался без плана.");
                $this->assertNull($this->planner->missingEntity($option), "Вариант «{$option}» называет несуществующее.");
                $this->assertNotSame(mb_strtolower($question), mb_strtolower($option), 'Вариант повторяет вопрос.');
            }
        }
    }

    /**
     * @param  list<string>  $questions
     */
    private function proposing(array $questions): ClarificationBuilder
    {
        $llm = new class($questions) implements LLMDriver
        {
            public function __construct(private readonly array $questions) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: json_encode(['questions' => $this->questions], JSON_UNESCAPED_UNICODE), toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield '';
            }
        };

        return new ClarificationBuilder($this->planner, new FakeAssortment(warehouses: ['Гипермаркет Омск Северный']), $llm);
    }

    public function test_the_options_follow_the_question_instead_of_the_same_four(): void
    {
        $clarification = $this->proposing([
            'Маржа по категориям за прошлый месяц',
            'Выручка по дням недели за прошлый месяц',
            'Средний чек по магазинам за прошлый месяц',
            'Выручка по неделям за прошлый месяц',
        ])->forMisunderstood('как у нас вообще дела идут');

        $this->assertSame('Маржа по категориям за прошлый месяц', $clarification['options'][0]);
        $this->assertCount(4, $clarification['options']);
    }

    public function test_a_proposal_about_a_store_the_person_never_named_is_dropped(): void
    {
        $clarification = $this->proposing(['Выручка магазина Гипермаркет Омск Северный за прошлый месяц'])
            ->forMisunderstood('как у нас вообще дела идут');

        $this->assertNotContains('Выручка магазина Гипермаркет Омск Северный за прошлый месяц', $clarification['options']);
    }

    public function test_an_unreadable_proposal_leaves_the_templates(): void
    {
        $this->assertContains('Выручка за прошлый месяц', $this->proposing([])->forMisunderstood('помоги с отчётом')['options']);
    }

    public function test_the_period_the_person_named_is_kept_in_the_options(): void
    {
        $clarification = $this->builder->forMisunderstood('дай сводку за сентябрь 2026');

        $this->assertStringContainsString('сентябрь 2026', $clarification['question']);

        foreach ($clarification['options'] as $option) {
            $this->assertStringContainsString('сентябрь 2026', $option);
        }
    }

    public function test_a_measure_without_a_breakdown_asks_for_the_breakdown(): void
    {
        $clarification = $this->builder->forMisunderstood('маржа');

        $this->assertStringContainsString('разрезе', $clarification['question']);
        $this->assertContains('Маржа по категориям за прошлый месяц', $clarification['options']);
        $this->assertContains('Динамика маржи по месяцам', $clarification['options']);
    }

    public function test_a_question_with_nothing_recognised_gets_general_starters(): void
    {
        $clarification = $this->builder->forMisunderstood('помоги с отчётом', 'выручка за прошлый месяц');

        $this->assertSame('Не совсем понял вопрос. Что показать?', $clarification['question']);
        $this->assertContains('Выручка за прошлый месяц', $clarification['options']);
    }

    public function test_a_short_reply_expands_the_previous_question_by_breakdown(): void
    {
        $clarification = $this->builder->forMisunderstood('почему так', 'выручка за прошлый месяц');

        $this->assertNotNull($clarification);
        $this->assertContains('выручка за прошлый месяц по категориям', $clarification['options']);
    }

    public function test_a_long_phrase_is_not_taken_for_a_follow_up(): void
    {
        $clarification = $this->builder->forMisunderstood('помоги мне разобраться с отчётом для руководства', 'выручка за прошлый месяц');

        foreach ($clarification['options'] as $option) {
            $this->assertStringNotContainsString('выручка за прошлый месяц по', $option);
        }
    }

    public function test_an_unknown_store_is_replaced_by_real_stores_only(): void
    {
        $clarification = $this->builder->forUnknownStore('Гипермаркета Север', 'выручка Гипермаркета Север за сентябрь 2026');

        $this->assertNotNull($clarification);
        $this->assertSame('Какой магазин вы имеете в виду?', $clarification['question']);
        $this->assertCount(2, $clarification['options']);

        foreach ($clarification['options'] as $option) {
            $this->assertMatchesRegularExpression('/Гипермаркет (Москва|Омск) Северный/u', $option);
            $this->assertStringContainsString('сентябрь 2026', $option);
        }
    }

    public function test_a_store_with_no_similar_names_gets_no_options(): void
    {
        $this->assertNull(
            $this->builder->forUnknownStore('Гипермаркета Луна', 'выручка Гипермаркета Луна'),
            'Для названия, не похожего ни на один магазин, подбирать «что-нибудь» нельзя.',
        );
    }

    public function test_a_distribution_centre_is_never_offered_as_a_store(): void
    {
        $clarification = $this->builder->forUnknownStore('Гипермаркета Центральный', 'выручка Гипермаркета Центральный');

        $this->assertTrue($clarification === null || ! str_contains(implode(' ', $clarification['options']), 'РЦ'));
    }
}
