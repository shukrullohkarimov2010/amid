<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\DTO\ToolCall;
use App\Services\Agent\DerivedArithmetic;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\LanguageDetector;
use App\Services\Agent\PolicyRefusals;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Support\WordStart;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Проверка на 55 новых вопросов, упор на поиск товаров и границы: из 55 ответов 33 точны, и среди остальных
 * оказались не просто неточности, а молчаливые подмены уровня и ложные утверждения.
 *
 * Итог по сети вместо «интернет-магазина», итог по сети вместо «формата Экспресс», потеря слова с опечаткой
 * («сколько продали молака» отвечалось выручкой всей сети), название в кавычках, которого нет в справочнике
 * («Лунный Свет» отвечалось про свечи), «август больше января» при 607 против 684 млн, «процент
 * отсутствует» при готовом показателе, ответ про чужую категорию вместо названной.
 */
final class AuditOfFiftyFiveQuestionsRepairsTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30');

        $assortment = new FakeAssortment(
            names: [
                'Молоко «Простоквашино» 3,2% 0,9 л',
                'Молоко «Домик в деревне» 2,5% 1 л',
                'Молоко ультрапастеризованное «Луговое» 1 л',
                'Свеча ароматическая «Тепло Дома» набор 3 шт',
                'Свеча «Огонёк» большая',
                'Свеча «Вечер» 5 шт',
                'Чай «Лунный путь» чёрный 100 г',
            ],
            categories: ['Молочные продукты', 'Бакалея', 'Дом'],
            categoryOfStem: ['молок' => 'Молочные продукты'],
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

    /** @return list<QueryPlan> */
    private function plans(string $question): array
    {
        return $this->planner->planAll($question);
    }

    public function test_a_sales_channel_the_data_does_not_have_gets_no_plan(): void
    {
        foreach (['какая выручка у интернет-магазина за сентябрь 2026', 'выручка через сайт за август', 'продажи на маркетплейсе'] as $question) {
            $this->assertSame([], $this->plans($question), $question);
            $this->assertNotNull($this->planner->missingEntity($question), $question);
        }
    }

    public function test_a_quoted_name_that_is_in_no_product_name_gets_no_plan(): void
    {
        $question = 'выручка по товару «Лунный Свет» за сентябрь 2026';

        $this->assertSame([], $this->plans($question), 'Отбор шёл по слову «свет», и в ответ попадали свечи.');
        $this->assertSame('Лунный Свет', $this->planner->missingEntity($question));
    }

    public function test_a_quoted_name_that_exists_still_gets_a_plan(): void
    {
        $this->assertNotSame([], $this->plans('выручка по товару «Тепло Дома» за август'));
    }

    public function test_a_word_with_a_typo_in_place_of_the_product_does_not_become_the_whole_network(): void
    {
        $this->assertSame([], $this->plans('сколько продали молака в сентябре'));
        $this->assertSame('молака', $this->planner->missingEntity('сколько продали молака в сентябре'));

        $this->assertNotSame([], $this->plans('сколько продали молока в сентябре'), 'Верное слово по-прежнему разбирается.');
    }

    public function test_a_format_named_with_the_word_format_is_a_group_of_stores(): void
    {
        $plan = $this->plans('какой средний чек у магазинов формата Экспресс за сентябрь 2026')[0];

        $filters = $plan->arguments['filters'] ?? [];

        $this->assertContains('Экспресс Москва Парковый', (array) ($filters[0]['value'] ?? []), 'Формат потерян: ответ был по всей сети.');
    }

    public function test_margin_in_percent_is_the_margin_percent_measure(): void
    {
        $plan = $this->plans('какая маржа в процентах за июнь 2026')[0];

        $this->assertContains('margin_percent', $plan->arguments['measures']);
    }

    public function test_a_ratio_of_two_months_follows_the_order_of_the_question(): void
    {
        $plan = $this->plans('во сколько раз выручка августа 2026 больше выручки января 2026')[0];

        $this->assertSame('explain_change', $plan->tool);
        $this->assertSame('2026-08-01', $plan->arguments['period_start'], 'Делимое — первый названный месяц.');
        $this->assertSame('2026-01-01', $plan->arguments['baseline_start']);
        $this->assertStringContainsString('ratio_text', (string) $plan->focus);
    }

    public function test_the_category_and_the_unit_of_a_product_come_from_the_catalogue(): void
    {
        $category = $this->plans('в какой категории находится товар Молоко «Простоквашино» 3,2% 0,9 л')[0];

        $this->assertSame('nomenclature', $category->arguments['table']);
        $this->assertSame(['name', 'category'], $category->arguments['dimensions']);

        $unit = $this->plans('в каких единицах измеряется товар Молоко «Простоквашино» 3,2% 0,9 л')[0];

        $this->assertSame(['name', 'unit'], $unit->arguments['dimensions']);
    }

    public function test_the_dearest_product_of_a_named_category_is_asked_of_that_category(): void
    {
        $plan = $this->plans('какой самый дорогой товар в категории Бакалея')[0];

        $this->assertContains(['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея'], $plan->arguments['filters'] ?? []);
    }

    public function test_the_letters_e_and_yo_are_one_letter_when_a_word_starts(): void
    {
        $this->assertStringContainsString('з[её]л[её]н', WordStart::pattern('зелен'));
        $this->assertStringContainsString('з[её]л[её]н', WordStart::pattern('зелён'));
    }

    public function test_n_percent_of_a_measure_is_calculated_by_the_app(): void
    {
        $call = new ToolCall('1', 'run_pivot_query', [], [
            'success' => true,
            'data' => [
                'totals' => ['revenue' => 567_530_026.89],
                'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => 'RUB', 'additive' => true]],
            ],
        ]);

        $derived = (new DerivedArithmetic)->forQuestion('сколько будет 15 процентов от выручки за сентябрь 2026', [$call]);

        $this->assertNotNull($derived);
        $this->assertSame('a * b / 100', $derived['expression']);
        $this->assertSame(['a' => 567_530_026.89, 'b' => 15.0], $derived['values']);
    }

    /**
     * Решение 2026-12-08 «только русский» отменено указанием D-003 (русский, таджикский, английский): вопрос на латинице
     * языкового отказа больше не получает — его читает разбор, а отвечает чат на языке вопроса. Было: NOT_RUSSIAN.
     */
    public function test_a_question_written_in_latin_letters_is_no_longer_refused_for_its_language(): void
    {
        $rules = new PolicyRefusals;

        $this->assertNull($rules->reply('what is the total revenue for September 2026'));
        $this->assertNull($rules->reply('vyruchka za sentyabr 2026'));
        $this->assertNull($rules->reply('выручка за сентябрь 2026'));
        $this->assertNull($rules->reply('сколько продано товара KOLA в сентябре'), 'Латинское название внутри русского вопроса — не другой язык.');
        $this->assertSame('en', (new LanguageDetector)->detect('what is the total revenue for September 2026'));
        $this->assertSame('ru', (new LanguageDetector)->detect('сколько продано товара KOLA в сентябре'));
    }

    public function test_a_request_for_sql_and_the_weather_are_refused_by_rule(): void
    {
        $rules = new PolicyRefusals;

        $this->assertSame(PolicyRefusals::SQL_REQUEST, $rules->reply('напиши SQL запрос который считает выручку'));
        $this->assertSame(PolicyRefusals::OFF_TOPIC, $rules->reply('какая сейчас температура в Москве'));
    }

    /**
     * Прогон 268 вопросов: «есть ли в наличии кока-кола» уходило в справочник 1С по HTTP, а эта служба
     * не подключена — ответом было «не совсем понял вопрос». Остатки по складам лежат в витрине.
     */
    public function test_asking_whether_a_product_is_in_stock_reads_the_stock_of_the_mart(): void
    {
        $plans = $this->plans('есть ли в наличии молоко');

        $this->assertCount(1, $plans);
        $this->assertSame('run_pivot_query', $plans[0]->tool);
        $this->assertSame(AnalyticsSchema::TABLE_STOCK, $plans[0]->arguments['table']);
    }
}
