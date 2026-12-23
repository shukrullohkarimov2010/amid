<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\AnalystAdvisor;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Data\ClickHouseService;
use App\Services\Llm\WebResearch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Агент-аналитик: рекомендации и вопросы о рынке — одним агентом в трёх ролях.
 *
 * Главное правило: во внешний поиск уходит только общая формулировка темы. Вопрос пользователя, числа, названия
 * магазинов, товаров и клиентов в запрос не попадают — ни целиком, ни частями.
 */
final class AnalystAdvisorTest extends TestCase
{
    private AnalystAdvisor $advisor;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-13');
        Cache::flush();
        Cache::put('analytics:data-freshness', [
            'sales_first_date' => '2024-09-29', 'sales_last_date' => '2026-09-28', 'sales_rows' => 1, 'stock_updated_at' => null,
            'stock_balance_date' => null, 'lag_days' => 15, 'checked_at' => now()->toIso8601String(), 'available' => true,
        ], 300);

        $assortment = new FakeAssortment(
            names: ['Молоко «Простоквашино» 3,2% 0,9 л'],
            categories: ['Молочные продукты', 'Бакалея', 'Алкогольная продукция'],
            categoryOfStem: ['молок' => 'Молочные продукты', 'алког' => 'Алкогольная продукция'],
            warehouses: ['Гипермаркет Москва Северный', 'Экспресс Москва Парковый'],
        );

        $this->advisor = new AnalystAdvisor(new SubjectResolver($assortment), new DataFreshnessProbe(new ClickHouseService, new AnalyticsSchema));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_advice_requests_go_to_the_analyst_and_plain_number_questions_do_not(): void
    {
        foreach ([
            'Дай рекомендации по улучшению продаж', 'Что делать, чтобы вырос средний чек?', 'Как нам удержать клиентов?',
            'Посоветуй, как поднять маржу', 'Предложи стратегию по категории Бакалея', 'Какие тренды в ритейле 2026, приведи источники',
            'Как делают конкуренты акции?', 'Что говорят исследования рынка о лояльности?',
        ] as $question) {
            $this->assertNotNull($this->advisor->detect($question), $question);
        }

        foreach ([
            'Какая выручка за сентябрь 2026?', 'Сколько магазинов продали больше 10 млн?', 'Покажи тренд выручки по месяцам',
            'Что стало с прошлыми рекомендациями?', 'Какой источник данных у витрины?',
        ] as $question) {
            $this->assertNull($this->advisor->detect($question), $question);
        }
    }

    public function test_the_role_follows_the_topic_of_the_question(): void
    {
        $this->assertSame(AnalystAdvisor::MARKETING, $this->advisor->detect('Как нам удержать клиентов и провести акции?')['role']);
        $this->assertSame(AnalystAdvisor::CATEGORY, $this->advisor->detect('Дай рекомендации по ассортименту и категориям: что с наценкой?')['role']);
        $this->assertSame(AnalystAdvisor::SALES, $this->advisor->detect('Дай рекомендации по улучшению продаж')['role']);
        $this->assertSame('Категорийный менеджер', $this->advisor->detect('Что делать с неликвидом и запасами?')['label']);
    }

    public function test_a_word_inside_another_word_does_not_choose_the_role(): void
    {
        // «цен» стоит внутри «процентов» и «оценка»: ценообразование категорийного менеджера они не вызывают.
        $this->assertSame(AnalystAdvisor::SALES, $this->advisor->detect('Дай рекомендации по магазину: нужна оценка и рост на 5 процентов')['role']);
    }

    public function test_a_pure_market_question_does_not_pull_in_the_database(): void
    {
        $brief = $this->advisor->detect('Какие тренды рынка ритейла в 2026 году? Приведи источники');

        $this->assertTrue($brief['wantsWeb']);
        $this->assertFalse($brief['needsData']);

        $ours = $this->advisor->detect('Какие тренды рынка важны для нашей сети? Приведи источники');

        $this->assertTrue($ours['needsData']);
    }

    public function test_the_web_brief_is_built_from_the_topic_alone_and_never_from_the_question(): void
    {
        $question = 'Почему упала выручка Гипермаркет Москва Северный на 12 345 678 рублей и как удержать клиента Иван Петров? Дай рекомендации';
        $brief = $this->advisor->detect($question);
        $text = $this->advisor->webBrief($brief);

        foreach (['Гипермаркет', 'Москва', 'Северный', 'Иван', 'Петров', '12 345', 'рублей', 'выручк'] as $leak) {
            $this->assertStringNotContainsString($leak, $text, $leak);
        }

        $this->assertSame([(string) now()->year], array_values(array_unique(array_merge(...[(array) (preg_match_all('/\d+/', $text, $m) ? $m[0] : [])]))));
        $this->assertTrue((new WebResearch)->isSafe($text, ['Гипермаркет Москва Северный']));
    }

    public function test_only_general_category_names_may_appear_in_the_web_brief(): void
    {
        $brief = $this->advisor->detect('Дай рекомендации по категории Бакалея и молоку');

        $this->assertSame(['Молочные продукты', 'Бакалея'], array_values(array_intersect(['Молочные продукты', 'Бакалея'], $brief['categories'])));
        $this->assertStringContainsString('Бакалея', $this->advisor->webBrief($brief));
    }

    public function test_the_outbound_check_refuses_digits_store_names_and_long_text(): void
    {
        $web = new WebResearch;

        $this->assertFalse($web->isSafe('Выручка составила 567530026 рублей'));
        $this->assertFalse($web->isSafe('Тренды для Гипермаркет Москва Северный', ['Гипермаркет Москва Северный']));
        $this->assertFalse($web->isSafe(str_repeat('рынок ', 300)));
        $this->assertFalse($web->isSafe(''));
        $this->assertTrue($web->isSafe('Тренды продуктового ритейла за '.now()->year.' год'));
    }

    public function test_the_role_plans_start_from_the_last_loaded_date_and_do_not_repeat_planner_tools(): void
    {
        $brief = $this->advisor->detect('Дай рекомендации по улучшению продаж');
        $planner = new QueryPlan('analyze_underperformance', ['period' => 'last_90_days'], 'x', 'y');

        $plans = $this->advisor->plans($brief, [$planner]);
        $tools = array_map(static fn (QueryPlan $plan): string => $plan->tool, $plans);

        $this->assertSame('analyze_underperformance', $tools[0]);
        $this->assertSame(1, count(array_keys($tools, 'analyze_underperformance', true)));
        $this->assertContains('explain_change', $tools);

        $explain = $plans[array_search('explain_change', $tools, true)]->arguments;

        $this->assertSame('2026-09-01', $explain['period_start']);
        $this->assertSame('2026-09-28', $explain['period_end']);
        $this->assertSame('2026-08-01', $explain['baseline_start']);
        $this->assertSame('2026-08-28', $explain['baseline_end']);
    }

    public function test_every_role_collects_its_own_facts(): void
    {
        $tools = static fn (array $plans): array => array_map(static fn (QueryPlan $plan): string => $plan->tool, $plans);

        $this->assertContains('customer_retention', $tools($this->advisor->plans($this->advisor->detect('Как удержать клиентов? Дай рекомендации'))));
        $this->assertContains('abc_xyz_analysis', $tools($this->advisor->plans($this->advisor->detect('Дай рекомендации по ассортименту категорий'))));
        $this->assertContains('analyze_underperformance', $tools($this->advisor->plans($this->advisor->detect('Дай рекомендации по улучшению продаж'))));
    }

    public function test_the_prompt_separates_the_database_from_the_internet_and_forbids_own_numbers(): void
    {
        $brief = $this->advisor->detect('Дай рекомендации по улучшению продаж');

        $withWeb = $this->advisor->systemPrompt($brief, true, true);
        $withoutWeb = $this->advisor->systemPrompt($brief, false, true);

        $this->assertStringContainsString('Аналитик продаж', $withWeb);
        $this->assertStringContainsString('ДАННЫЕ ИЗ БАЗЫ', $withWeb);
        $this->assertStringContainsString('ИНТЕРНЕТ', $withWeb);
        $this->assertStringContainsString('Своих вычислений', $withWeb);
        $this->assertStringContainsString('Сведений из интернета у тебя нет', $withoutWeb);
        $this->assertStringNotContainsString('Что говорит рынок', $withoutWeb);
    }

    public function test_the_footer_lists_the_sources_and_the_general_queries_or_explains_why_there_are_none(): void
    {
        $web = ['sources' => [['title' => 'Обзор [рынка]', 'url' => 'https://example.org/a']], 'queries' => ['ритейл тренды']];

        $footer = $this->advisor->footer($web, true, true);

        $this->assertStringContainsString('[Обзор рынка](https://example.org/a)', $footer);
        $this->assertStringContainsString('без данных вашей сети', $footer);
        $this->assertStringContainsString('только в облачных моделях OpenAI', $this->advisor->footer(null, true, false));
        $this->assertStringContainsString('Поиск в интернете не удался', $this->advisor->footer(null, true, true));
        $this->assertSame('', $this->advisor->footer(null, false, true));
        $this->assertStringContainsString('Поиск в интернете отключён', $this->advisor->footer(null, true, false, false));
        $this->assertStringNotContainsString('выберите', $this->advisor->footer(null, true, false, false));
    }

    public function test_the_search_request_carries_only_the_brief_and_the_links_come_from_the_provider_annotations(): void
    {
        config(['services.openai.api_key' => 'sk-test']);

        Http::fake(['*/responses' => Http::response([
            'model' => 'gpt-6.1-sol',
            'output' => [
                ['type' => 'web_search_call', 'action' => ['queries' => ['ритейл 2026']]],
                ['type' => 'message', 'content' => [[
                    'text' => 'Дискаунтеры растут на 17%. Придуманная ссылка https://fake.example/x не должна попасть в список.',
                    'annotations' => [['type' => 'url_citation', 'url' => 'https://retail.ru/a', 'title' => 'Retail.ru']],
                ]]],
            ],
        ])]);

        $brief = $this->advisor->webBrief($this->advisor->detect('Дай рекомендации по улучшению продаж'));
        $found = (new WebResearch)->search($brief, 'gpt-6.1-sol');

        $this->assertSame([['title' => 'Retail.ru', 'url' => 'https://retail.ru/a']], $found['sources']);
        $this->assertSame(['ритейл 2026'], $found['queries']);

        Http::assertSent(function ($request) use ($brief): bool {
            $body = $request->data();

            return $body['input'] === $brief
                && $body['tools'] === [['type' => 'web_search']]
                && $body['store'] === false
                && ! str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), 'выручк');
        });
    }

    public function test_a_search_with_no_sources_is_not_information_from_the_internet(): void
    {
        config(['services.openai.api_key' => 'sk-test']);

        Http::fake(['*/responses' => Http::response([
            'output' => [['type' => 'message', 'content' => [['text' => 'Рынок растёт.', 'annotations' => []]]]],
        ])]);

        $this->assertNull((new WebResearch)->search('Тренды ритейла', 'gpt-6.1-sol'));
    }

    public function test_an_unsafe_brief_is_never_sent(): void
    {
        config(['services.openai.api_key' => 'sk-test']);
        Http::fake();

        $this->assertNull((new WebResearch)->search('Выручка 567530026 рублей, что делать', 'gpt-6.1-sol'));

        Http::assertNothingSent();
    }
}
