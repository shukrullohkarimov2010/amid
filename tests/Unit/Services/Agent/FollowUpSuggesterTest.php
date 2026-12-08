<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Agent\FollowUpSuggester;
use App\Services\Agent\QueryPlanner;
use Tests\TestCase;

/**
 * Подсказки «что спросить дальше».
 *
 * Главное, что здесь проверяется, — не формулировки, а рубеж: предложить
 * можно только тот вопрос, до которого дойдёт маршрут. Кнопка, предложенная
 * приложением и отвечающая «я не понял, что именно посчитать», хуже, чем
 * отсутствие подсказок вовсе.
 */
final class FollowUpSuggesterTest extends TestCase
{
    private function suggester(): FollowUpSuggester
    {
        return new FollowUpSuggester(app(QueryPlanner::class));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function toolCall(string $tool, array $arguments): ToolCall
    {
        return new ToolCall(
            id: 'call-1',
            name: $tool,
            arguments: $arguments,
            result: ['success' => true, 'data' => ['rows' => [['revenue' => 1]]]],
        );
    }

    public function test_every_suggestion_reaches_a_tool(): void
    {
        $planner = app(QueryPlanner::class);
        $suggester = new FollowUpSuggester($planner);

        $cases = [
            ['run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_month']],
            ['run_pivot_query', ['table' => 'sales', 'measures' => ['margin'], 'dimensions' => ['category']]],
            ['run_pivot_query', ['table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['warehouse']]],
            ['analyze_trend', ['measure' => 'revenue', 'grain' => 'month']],
            ['explain_change', ['measure' => 'revenue']],
            ['inventory_analytics', ['action' => 'dead_stock']],
            ['abc_xyz_analysis', ['dimension' => 'product_name']],
            ['analyze_average_check', []],
            ['basket_analysis', []],
            ['customer_retention', ['action' => 'overview']],
            ['order_analytics', []],
            ['detect_anomalies', ['measure' => 'revenue']],
            ['analyze_underperformance', []],
            ['product_profile', ['name' => 'молоко']],
        ];

        foreach ($cases as [$tool, $arguments]) {
            $suggestions = $suggester->for('вопрос пользователя', [$this->toolCall($tool, $arguments)]);

            $this->assertNotEmpty($suggestions, "после {$tool} не предложено ни одного вопроса");

            foreach ($suggestions as $suggestion) {
                $this->assertNotNull(
                    $planner->plan($suggestion),
                    "подсказка «{$suggestion}» после {$tool} не доходит ни до одного инструмента",
                );
            }
        }
    }

    public function test_it_offers_exactly_three(): void
    {
        $suggestions = $this->suggester()->for(
            'какая выручка за прошлый месяц',
            [$this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_month'])],
        );

        $this->assertCount(3, $suggestions);
    }

    /**
     * Направление вопроса: разрез, время, рейтинг, период, причина.
     */
    private function kindOf(string $suggestion): string
    {
        return match (true) {
            str_contains($suggestion, 'за счёт чего') => 'cause',
            preg_match('/^(топ|худшие) /u', $suggestion) === 1 => 'ranking',
            preg_match('/по (месяцам|неделям|дням недели)$/u', $suggestion) === 1 => 'time',
            preg_match('/ за (прошлый месяц|этот месяц|последние \d+ дней)$/u', $suggestion) === 1 => 'period',
            preg_match('/ по (категориям|складам|товарам)$/u', $suggestion) === 1 => 'breakdown',
            default => 'other',
        };
    }

    /**
     * Три направления, а не три формулировки одного.
     *
     * Первая редакция предлагала «по категориям», «по складам», «по товарам» —
     * три кнопки об одном и том же. Разрез, время, рейтинг, период и причина
     * отвечают на разные вопросы, и под одним ответом не должно быть двух из одного направления.
     */
    public function test_the_three_directions_differ(): void
    {
        foreach (['какая выручка за прошлый месяц', 'сколько продали за неделю', 'выручка', 'сколько заработали в ноябре'] as $question) {
            $suggestions = $this->suggester()->for(
                $question,
                [$this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_month'])],
            );

            $kinds = array_map($this->kindOf(...), $suggestions);

            $this->assertCount(3, $suggestions, $question);
            $this->assertCount(3, array_unique($kinds), $question.': '.implode(' | ', $suggestions));
            $this->assertNotContains('other', $kinds, implode(' | ', $suggestions));
        }
    }

    /**
     * «Каждый раз одно и то же».
     *
     * Тройка «по категориям — по месяцам — за счёт чего» стояла под любым ответом о продажах. Порядок направлений
     * теперь зависит от вопроса, поэтому разные вопросы о тех же продажах дают разные наборы, а один и тот же —
     * один и тот же (кнопки не прыгают при перерисовке).
     */
    public function test_different_questions_get_different_suggestions_and_the_same_question_the_same(): void
    {
        $call = $this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['quantity'], 'period' => 'last_30_days']);
        $sets = [];

        foreach (['сколько продаж', 'количество продаж', 'сколько продали', 'сколько штук продано за месяц', 'продажи в штуках', 'объём продаж'] as $question) {
            $first = $this->suggester()->for($question, [$call]);
            $this->assertSame($first, $this->suggester()->for($question, [$call]), 'Один вопрос — один набор.');
            $sets[] = implode(' | ', $first);
        }

        $this->assertGreaterThanOrEqual(3, count(array_unique($sets)), implode("\n", $sets));
    }

    /** Что уже спрашивали в этом диалоге, под ответом не предлагается. */
    public function test_questions_asked_earlier_in_the_conversation_are_not_offered_again(): void
    {
        $call = $this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_30_days']);
        $question = 'какая выручка';
        $all = $this->suggester()->for($question, [$call]);

        $again = $this->suggester()->for($question, [$call], $all);

        $this->assertCount(3, $again);
        $this->assertSame([], array_intersect($all, $again), 'Предложенное и заданное повторно не предлагается.');
    }

    /** Лидер списка — самое уместное продолжение: ответ показал категорию, о ней и спрашиваем. */
    public function test_a_ranking_by_category_offers_a_look_inside_the_leader(): void
    {
        $call = new ToolCall('c', 'run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_30_days'], [
            'success' => true,
            'data' => ['rows' => [['category' => 'Колы', 'revenue' => 100.0], ['category' => 'Соки', 'revenue' => 50.0]]],
        ]);

        $suggestions = $this->suggester()->for('выручка по категориям за месяц', [$call]);

        $this->assertSame('выручка в категории «Колы» по товарам', $suggestions[0]);
    }

    public function test_a_product_ranking_offers_the_stores_of_its_leader(): void
    {
        $call = new ToolCall('c', 'run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['product_name'], 'period' => 'last_30_days'], [
            'success' => true,
            'data' => ['rows' => [['product_name' => 'Гушти лахми №1 Гов Мясо филе', 'revenue' => 100.0], ['product_name' => 'Сыр', 'revenue' => 50.0]]],
        ]);

        $suggestions = $this->suggester()->for('топ товаров по выручке', [$call]);

        $this->assertSame('в каких магазинах продаётся Гушти лахми №1 Гов Мясо филе', $suggestions[0]);
    }

    /** Другой период, а не тот же: после «за 30 дней» предлагается неделя или прошлый месяц. */
    public function test_a_period_suggestion_is_a_different_period(): void
    {
        $call = $this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_30_days']);

        foreach (['а', 'б', 'в', 'г', 'д', 'е', 'ж'] as $question) {
            foreach ($this->suggester()->for($question, [$call]) as $suggestion) {
                $this->assertStringNotContainsString('за последние 30 дней', $suggestion);
            }
        }
    }

    public function test_it_does_not_repeat_the_question_just_asked(): void
    {
        $asked = 'выручка по категориям';

        $suggestions = $this->suggester()->for(
            $asked,
            [$this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['category']])],
        );

        $this->assertNotContains($asked, $suggestions);
    }

    /**
     * Разрез, который только что показали, не предлагается.
     *
     * Иначе подсказка означала бы «повтори то же самое»: ответ придёт
     * тот же, и кнопка окажется бесполезной.
     */
    public function test_it_does_not_offer_the_breakdown_already_shown(): void
    {
        $suggestions = $this->suggester()->for(
            'выручка по складам за месяц',
            [$this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['warehouse']])],
        );

        foreach ($suggestions as $suggestion) {
            $this->assertStringNotContainsString('выручка по складам', $suggestion);
        }
    }

    /**
     * Вопрос об остатках продолжается остатками.
     *
     * Без отдельной ветки «сколько молока на складе» получало подсказки
     * про выручку и динамику продаж: показатель там «Остаток», и разговор
     * идёт о складе, а не о деньгах.
     */
    public function test_a_stock_question_is_continued_with_stock_questions(): void
    {
        $suggestions = $this->suggester()->for(
            'сколько молока на складе',
            [$this->toolCall('run_pivot_query', ['table' => 'stock', 'measures' => ['quantity'], 'dimensions' => ['product_name']])],
        );

        $joined = mb_strtolower(implode(' | ', $suggestions));

        $this->assertStringNotContainsString('выручка', $joined);
        $this->assertTrue(
            str_contains($joined, 'остат') || str_contains($joined, 'хватит') || str_contains($joined, 'залежал'),
            "подсказки после вопроса об остатках ушли не туда: {$joined}",
        );
    }

    /**
     * Согласование рода.
     *
     * «Как менялась количество продаж» — подсказка, которая читается
     * как сбой, даже когда вопрос за ней верный.
     */
    public function test_the_verb_agrees_with_the_measure(): void
    {
        $call = $this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['orders_count']]);
        $seen = [];

        foreach (['сколько чеков было вчера', 'число чеков', 'чеков за неделю', 'количество чеков', 'чеки', 'сколько заказов', 'а чеков'] as $question) {
            $seen = [...$seen, ...$this->suggester()->for($question, [$call])];
        }

        $joined = implode(' | ', $seen);

        $this->assertStringContainsString('как менялось количество чеков', $joined);
        $this->assertStringNotContainsString('как менялась количество', $joined);
        $this->assertStringContainsString('за счёт чего изменилось количество чеков', $joined);
    }

    /** Без данных предлагать нечего: продолжать разговор не от чего. */
    public function test_no_suggestions_without_a_successful_call(): void
    {
        $failed = new ToolCall(
            id: 'call-1',
            name: 'run_pivot_query',
            arguments: ['table' => 'sales'],
            result: ['success' => false, 'error' => 'источник недоступен'],
        );

        $this->assertSame([], $this->suggester()->for('какая выручка', [$failed]));
        $this->assertSame([], $this->suggester()->for('какая выручка', []));
    }

    /** Агент передаёт подборщику вопросы пользователя из контекста диалога — и только их. */
    public function test_the_agent_hands_over_only_the_users_earlier_questions(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'userQuestionsIn');

        $questions = $method->invoke($agent, [
            ['role' => 'user', 'content' => 'выручка по категориям'],
            ['role' => 'assistant', 'content' => 'Выручка по категориям: ...'],
            ['role' => 'user', 'content' => 'топ 10 товаров по выручке'],
        ]);

        $this->assertSame(['выручка по категориям', 'топ 10 товаров по выручке'], $questions);
    }

    /** Внутри одной категории «по категориям» — та же категория одной строкой, а не продолжение. */
    public function test_inside_a_category_it_does_not_offer_a_breakdown_by_category(): void
    {
        $call = $this->toolCall('run_pivot_query', ['table' => 'sales', 'measures' => ['revenue'], 'period' => 'last_30_days', 'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Колы']]]);

        foreach (['а', 'б', 'в', 'г', 'д', 'е'] as $question) {
            foreach ($this->suggester()->for($question, [$call]) as $suggestion) {
                $this->assertStringNotContainsString('по категориям', $suggestion);
            }
        }
    }

    /** Подсказки, уже показанные страницей, агент принимает как список строк разумной длины — и ничего другого. */
    public function test_the_agent_accepts_only_short_strings_as_shown_suggestions(): void
    {
        $agent = app(AgentService::class);
        $method = new \ReflectionMethod($agent, 'shownSuggestionsIn');

        $this->assertSame(['выручка по складам'], $method->invoke($agent, ['shown_suggestions' => ['выручка по складам', 7, ['x'], str_repeat('я', 301)]]));
        $this->assertSame([], $method->invoke($agent, ['shown_suggestions' => 'не список']));
        $this->assertSame([], $method->invoke($agent, []));
    }
}
