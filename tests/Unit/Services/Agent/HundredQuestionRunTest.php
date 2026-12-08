<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Analytics\PivotSpec;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Agent\DataGapAdvisor;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\ProductAttributeExtractor;
use App\Services\Analytics\QueryCompiler;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Дефекты, найденные живым прогоном ста вопросов 07.09.2026.
 *
 * Общее у всех: ответ выглядел безупречно. Числа настоящие, взяты из
 * витрины, рубеж происхождения их пропускает, — и значат они не то,
 * о чём спросили. Такую ошибку нельзя поймать проверкой ответа, её ловит
 * только повторение того же вопроса.
 *
 * Маршрутные дефекты того же прогона живут в RoutingVariationsTest:
 * там их проверять дешевле — одним провайдером.
 */
final class HundredQuestionRunTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    /**
     * Словарь показателей перебирается до первого совпадения, и основа
     * «количеств» стояла выше формы «чек». Вопрос «как менялось количество
     * чеков по неделям» получал показатель «Количество», инструмент считал
     * sum(quantity), а ответ называл результат чеками: «лучший период
     * 2025-12-29 — 61 170,84 ед.» при настоящих 9 426 чеках. Число
     * совпадало с витриной до сотых — это и была сумма количества.
     */
    public function test_a_count_of_receipts_is_measured_in_receipts(): void
    {
        foreach ([
            'как менялось количество чеков по неделям',
            'покажи количество чеков по месяцам',
            'какое число чеков было за месяц',
        ] as $question) {
            $plan = $this->planner->plan($question);

            $this->assertNotNull($plan, "«{$question}» не получил плана");
            $this->assertSame(
                'orders_count',
                $plan->arguments['measure'] ?? $plan->arguments['measures'][0] ?? null,
                "«{$question}» считает не чеки",
            );
        }
    }

    /**
     * Разбор выбирал одно слово из названия товара, и второе молча
     * пропадало: «покажи карточку виски виноградник» превращалось в отбор
     * по всем виски, а ответ гласил, что такого товара в данных нет —
     * при третьем месте этого товара по выручке за всю историю витрины.
     */
    public function test_a_two_word_product_keeps_both_words(): void
    {
        $subject = (new SubjectResolver(new FakeAssortment))->resolve('сколько стоит молоко простоквашино');

        $this->assertNotNull($subject);
        $this->assertSame('words_start', $subject->filterOperator());
        $this->assertSame(['молоко', 'простоквашино'], $subject->filterValue());
        $this->assertSame('молоко простоквашино', $subject->phrase());
    }

    /**
     * Пара, которой в справочнике нет, уточнением не считается: сузив отбор
     * до пустоты, ответ сообщил бы «данных нет» о товаре, который есть.
     */
    public function test_a_pair_absent_from_the_directory_does_not_narrow(): void
    {
        // «Криница» есть среди лимонадов, «молоко» — среди молока,
        // вместе не встречаются ни разу.
        $subject = (new SubjectResolver(new FakeAssortment))->resolve('сколько стоит молоко криница');

        $this->assertNotNull($subject);
        $this->assertSame('word_starts', $subject->filterOperator());
        $this->assertSame([], $subject->extraTerms);
    }

    /**
     * Отбор по нескольким словам требует, чтобы наименование содержало
     * каждое из них с начала слова. Порядок слов в наименовании
     * произволен — «Виски «Виноградник» 0,5 л», — и одним шаблоном,
     * требующим их подряд, такая пара не ловится вовсе.
     */
    public function test_the_multi_word_filter_requires_every_word(): void
    {
        $sql = (new QueryCompiler(new AnalyticsSchema))->compile(PivotSpec::fromArray([
            'table' => 'sales',
            'measures' => ['revenue'],
            'filters' => [[
                'column' => 'product_name',
                'operator' => 'words_start',
                'value' => ['виски', 'виноградник'],
            ]],
        ], new AnalyticsSchema, new PeriodResolver));

        $this->assertSame(2, substr_count($sql, 'match(lowerUTF8(product_name)'));
        $this->assertStringContainsString(' AND ', $sql);
        $this->assertStringContainsString('виски', $sql);
        $this->assertStringContainsString('виноградник', $sql);
    }

    /**
     * Одно слово отбирается прежним оператором — тем же, которым справочник
     * считал совпадения. Разные правила для счёта и отбора однажды уже
     * разошлись молча, и повторять это незачем.
     */
    public function test_a_single_word_is_refused_by_the_multi_word_operator(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        PivotSpec::fromArray([
            'table' => 'sales',
            'measures' => ['revenue'],
            'filters' => [[
                'column' => 'product_name',
                'operator' => 'words_start',
                'value' => ['виски'],
            ]],
        ], new AnalyticsSchema, new PeriodResolver);
    }

    /**
     * Разрез по дням недели собирает строки из разного числа дней, и без
     * счётчика дней ответ называл худшим днём недели тот, которого
     * в периоде было вдвое меньше.
     */
    public function test_a_weekday_split_counts_its_days(): void
    {
        $plan = $this->planner->plan('выручка по дням недели за прошлый месяц');

        $this->assertNotNull($plan);
        $this->assertSame(['weekday'], $plan->arguments['dimensions'] ?? null);
        $this->assertContains('days_count', $plan->arguments['measures'] ?? []);
    }

    /**
     * Названный статус передаётся инструменту отдельно, отбор при этом
     * остаётся полным: на вопросе «сколько заказов отменили» модель
     * выбирала первую строку перечня и отвечала «крупнейший статус —
     * Доставлен» при 345 отменённых в том же результате.
     */
    public function test_the_asked_order_status_is_named_by_the_application(): void
    {
        $plan = $this->planner->plan('сколько заказов отменили');

        $this->assertNotNull($plan);
        $this->assertSame('status_breakdown', $plan->arguments['action'] ?? null);
        $this->assertSame('отмен', $plan->arguments['status_asked'] ?? null);
    }

    /**
     * Одно названное свойство прежде отбрасывалось, и вопрос о марках
     * получал разбор всех признаков разом: перечень марок с выручкой
     * лежал внутри седьмого по счёту, и модель отвечала, что сведений
     * о брендах в данных нет.
     */
    public function test_one_named_attribute_is_analysed_alone(): void
    {
        $plan = $this->planner->plan('какие бренды продаются лучше');

        $this->assertNotNull($plan);
        $this->assertSame(['brand'], $plan->arguments['attributes'] ?? null);
    }

    /**
     * Марка стоит в наименовании в кавычках, доля — числом с процентом.
     * Оба признака измеримы, и без них вопросы о марках и жирности
     * не имели ответа вовсе.
     */
    public function test_brand_and_percentage_are_read_from_the_name(): void
    {
        $attributes = (new ProductAttributeExtractor)->extract('Молоко «Милава» 2,5%');

        $this->assertSame('Милава', $attributes['brand']);
        $this->assertSame('2.5 %', $attributes['percent']);

        // Наименование без кавычек марки не имеет — это честный null,
        // а не повод взять первое попавшееся слово.
        $this->assertNull((new ProductAttributeExtractor)->extract('Хлеб бородинский нарезка')['brand']);
    }

    /**
     * Образцы записаны словами, а живой вопрос почти всегда с запятой.
     * Совпадения не было, и вопрос о регламенте объявлялся пробелом
     * в данных: пользователю сообщали, что брака в витрине нет, вместо
     * порядка действий, который лежит в документах.
     */
    public function test_a_comma_does_not_turn_a_procedure_into_a_data_gap(): void
    {
        $advisor = new DataGapAdvisor;

        $this->assertNull($advisor->find('что делать, если товар бракованный'));
        // Возвраты загружены (customer_returns, supplier_returns): вопрос о них больше не пробел, а расчёт по таблице.
        $this->assertNull($advisor->find('сколько было возвратов'));
        $this->assertNotNull($advisor->find('сколько мы должны поставщикам на сегодня'));
    }

    /**
     * У продажи есть дата и нет времени, у заказа время есть. Один и тот же
     * вопрос про часы поэтому в одном случае пробел, а в другом — расчёт.
     */
    public function test_the_hour_gap_knows_which_table_has_the_time(): void
    {
        $advisor = new DataGapAdvisor;

        $this->assertNotNull($advisor->find('в какие часы больше всего покупок'));
        $this->assertNull($advisor->find('в какие часы приходят заказы'));
    }

    /**
     * Предмет из двух слов уходит в карточку целиком: инструмент ищет
     * по каждому слову с начала слова.
     */
    public function test_a_product_card_receives_the_whole_name(): void
    {
        $plan = $this->planner->plan('покажи карточку молоко простоквашино');

        $this->assertNotNull($plan);
        $this->assertSame('product_profile', $plan->tool);
        $this->assertSame('молоко простоквашино', $plan->arguments['name'] ?? null);
    }

    /**
     * Арифметика по числам вопроса считается инструментом, а не в уме:
     * счёт в уме — ровно тот случай, когда правдоподобное число появляется
     * ниоткуда. Маршрута к калькулятору не было вовсе.
     */
    public function test_arithmetic_goes_to_the_calculator_with_its_numbers(): void
    {
        $plan = $this->planner->plan('посчитай 15% от 2 350 000');

        $this->assertNotNull($plan);
        $this->assertSame('calculate', $plan->tool);
        $this->assertSame(['base' => 2350000.0, 'share' => 15.0], $plan->arguments['values'] ?? null);
    }
}
