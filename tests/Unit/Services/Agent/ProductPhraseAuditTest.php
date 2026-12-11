<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\DTO\LLMResponse;
use App\Exceptions\LlmConnectionException;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\ProductPhraseAudit;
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
 * Гибридный разбор названия товара: модель предлагает фразу, код принимает её только после проверки.
 *
 * Живой случай 2026-12-04: слово «посмотри», которого правила не знали, стало товаром, и выручка раскрасок была выдана
 * за продажи яиц. Здесь правилам «подсунуто» то же слово, а модель называет настоящий товар — и план исправляется;
 * придуманная моделью фраза, недоступная модель и согласие с правилами план не меняют.
 */
final class ProductPhraseAuditTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04');
        config(['chat.product_phrase_audit' => true]);

        $assortment = new FakeAssortment(
            names: [
                'Тухм Акция', 'Тухм Пахтакор акция', 'Тухм Саховат С-1', 'Раскраска Посмотри и раскрась', 'Молоко «Простоквашино» 3,2% 0,9 л',
                'Мыльница пластиковая',
            ],
            categories: ['Яйцо куриное шт', 'Книги'],
            warehouses: ['Магазин Амид-18'],
        );

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function llm(string|\Throwable $reply, int &$calls = 0): LLMDriver
    {
        return new class($reply, $calls) implements LLMDriver
        {
            public function __construct(private string|\Throwable $reply, private int &$calls) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->calls++;

                if ($this->reply instanceof \Throwable) {
                    throw $this->reply;
                }

                return new LLMResponse(content: $this->reply, toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield $this->reply instanceof \Throwable ? '' : $this->reply;
            }
        };
    }

    /**
     * @param  list<array{role: string, content: string}>  $context
     * @return list<QueryPlan>
     */
    private function audit(LLMDriver $llm, string $query, array $context = [], ?string $previous = null): array
    {
        $plans = $this->planner->planAll($query, null, $previous, []);
        $context[] = ['role' => 'user', 'content' => $query];

        return (new ProductPhraseAudit($llm, $this->planner))->apply($plans, $query, $context, null, $previous, []);
    }

    /**
     * @param  list<QueryPlan>  $plans
     * @return list<string>
     */
    private function words(array $plans): array
    {
        return (new ProductPhraseAudit($this->llm('{}'), $this->planner))->productWordsOf($plans);
    }

    public function test_a_request_word_taken_for_a_product_is_replaced_by_the_product_the_model_named(): void
    {
        // Ровно тот план, который правила построили в живом диалоге до правки списка служебных слов: «посмотри» — товар.
        $wrong = new QueryPlan(
            tool: 'analyze_trend',
            arguments: [
                'measure' => 'revenue', 'grain' => 'day', 'period' => 'last_12_months',
                'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'посмотри']],
            ],
            stage: 'Считаю динамику',
            rationale: 'тест',
        );
        $previous = 'посмотри продажи номенклатуры - тухм акция и сравни по магазинам';
        $question = 'посмотри обе артикула, и данные по продажам по ним по дням';
        $context = [
            ['role' => 'user', 'content' => $previous],
            ['role' => 'assistant', 'content' => 'По запросу «тухм акция» найдено 2 артикула.'],
            ['role' => 'user', 'content' => $question],
        ];

        $audited = (new ProductPhraseAudit($this->llm('{"product": "тухм акция"}'), $this->planner))
            ->apply([$wrong], $question, $context, null, $previous, []);

        $this->assertNotSame([], $audited);
        $this->assertEqualsCanonicalizing(['акция', 'тухм'], $this->words($audited));
        $this->assertNotContains('посмотри', $this->words($audited));
    }

    /**
     * Название на «л» кончается байтом, который обрезка по списку символов "«»" принимала за кавычку: слово
     * становилось нечитаемым, и ответ модели считался сбоем.
     */
    public function test_a_product_whose_name_ends_in_l_survives_the_trimming_of_quotes(): void
    {
        $audit = new ProductPhraseAudit($this->llm('{"product": "«бокал»"}'), $this->planner);
        $ask = new \ReflectionMethod($audit, 'askForPhrase');

        $this->assertSame('бокал', $ask->invoke($audit, [['role' => 'user', 'text' => 'сколько продали бокал']]));
    }

    public function test_when_the_model_says_there_is_no_product_the_rule_product_is_dropped(): void
    {
        $wrong = new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => ['revenue'], 'period' => 'last_90_days',
                'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'раскраска']],
            ],
            stage: 'Считаю',
            rationale: 'тест',
        );
        $question = 'раскраска за октябрь';

        $audited = (new ProductPhraseAudit($this->llm('{"product": null}'), $this->planner))
            ->apply([$wrong], $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertNotContains('раскраска', $this->words($audited));
    }

    public function test_a_quoted_name_is_never_dropped_by_the_model(): void
    {
        $plan = new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => ['revenue'],
                'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'раскраска']],
            ],
            stage: 'Считаю',
            rationale: 'тест',
        );
        $question = 'выручка «Раскраска» за октябрь';

        $audited = (new ProductPhraseAudit($this->llm('{"product": null}'), $this->planner))
            ->apply([$plan], $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertSame([$plan], $audited);
    }

    public function test_an_unreadable_reply_is_a_failure_not_a_verdict(): void
    {
        $plan = new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => ['revenue'],
                'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'раскраска']],
            ],
            stage: 'Считаю',
            rationale: 'тест',
        );

        $audited = (new ProductPhraseAudit($this->llm('не знаю'), $this->planner))
            ->apply([$plan], 'раскраска за октябрь', [], null, null, []);

        $this->assertSame([$plan], $audited);
    }

    public function test_agreement_with_the_rules_leaves_the_plan_alone(): void
    {
        $calls = 0;
        $question = 'продажи тухм акция по дням';
        $plans = $this->planner->planAll($question);
        $audited = (new ProductPhraseAudit($this->llm('{"product": "тухм акция"}', $calls), $this->planner))
            ->apply($plans, $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertSame($plans, $audited);
        $this->assertSame(1, $calls);
    }

    public function test_a_phrase_with_a_word_that_is_not_in_the_conversation_is_rejected(): void
    {
        $question = 'посмотри продажи за октябрь';
        $plans = $this->planner->planAll($question);
        $audited = (new ProductPhraseAudit($this->llm('{"product": "молоко простоквашино"}'), $this->planner))
            ->apply($plans, $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertSame($plans, $audited);
    }

    public function test_a_phrase_that_is_not_in_the_assortment_is_rejected(): void
    {
        $question = 'сколько продали вертолётов за октябрь';
        $plans = $this->planner->planAll($question);
        $audited = (new ProductPhraseAudit($this->llm('{"product": "вертолётов"}'), $this->planner))
            ->apply($plans, $question, [['role' => 'user', 'content' => $question]], null, null, []);

        $this->assertSame($plans, $audited);
    }

    public function test_an_unavailable_model_leaves_the_plan_as_it_was(): void
    {
        $question = 'продажи тухм акция по дням';
        $plans = $this->planner->planAll($question);

        $this->assertSame($plans, (new ProductPhraseAudit($this->llm(new LlmConnectionException('down')), $this->planner))
            ->apply($plans, $question, [['role' => 'user', 'content' => $question]], null, null, []));
    }

    public function test_a_reference_to_the_previous_answer_is_resolved_from_the_conversation(): void
    {
        $context = [
            ['role' => 'user', 'content' => 'продажи тухм акция за октябрь'],
            ['role' => 'assistant', 'content' => 'По «Тухм Акция» выручка за октябрь составила 100.'],
        ];
        $question = 'а покажи его по дням';
        $plans = $this->planner->planAll($question, null, 'продажи тухм акция за октябрь', []);
        $context[] = ['role' => 'user', 'content' => $question];

        $audited = (new ProductPhraseAudit($this->llm('{"product": "Тухм Акция"}'), $this->planner))
            ->apply($plans, $question, $context, null, 'продажи тухм акция за октябрь', []);

        $this->assertEqualsCanonicalizing(['акция', 'тухм'], $this->words($audited));
    }

    public function test_the_audit_does_nothing_when_switched_off(): void
    {
        config(['chat.product_phrase_audit' => false]);
        $calls = 0;
        $plans = $this->planner->planAll('продажи тухм акция');

        $this->assertSame($plans, (new ProductPhraseAudit($this->llm('{"product": "x"}', $calls), $this->planner))
            ->apply($plans, 'продажи тухм акция', [], null, null, []));
        $this->assertSame(0, $calls);
    }
}
