<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\AudienceProfiles;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * Вопросы-продолжения: «а по складам», «покажи ещё», «а подробнее».
 *
 * Живой прогон 200 вопросов нашёл пять провалов, и все пять — реплики
 * этого вида, заданные сразу после уже понятого и отвеченного вопроса:
 * «насколько свежие данные», «а подробнее», «а по складам», «покажи ещё»,
 * «не понял ответ». Без обращения к прошлому вопросу такая реплика не
 * узнаётся вовсе — своего показателя в ней нет, а разрез или счётчик
 * не с чем связать, — и человек получал «Я не понял, что именно
 * посчитать» сразу после того, как только что заданный вопрос уже дал
 * ответ.
 *
 * Механизм решает только часть этих пяти: те, что переспрашивают ДАННЫЕ
 * другим разрезом или полнее. «Не понял ответ» — жалоба на изложение,
 * а не запрос других данных, и «насколько свежие данные» — самостоятельный
 * вопрос о происхождении витрины, а не продолжение предыдущего. Оба
 * останутся отдельной задачей — подменять их разрешение продолжением
 * значило бы отвечать не на то, о чём спросили.
 */
class QueryPlannerContinuationTest extends TestCase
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
     * План опорного вопроса — так, как его строит настоящий путь.
     *
     * AgentService всегда разбирает вопрос с точкой зрения, выведенной
     * из него самого (audienceFor → AudienceProfiles::resolve). Сверять
     * продолжение с планом, посчитанным БЕЗ точки зрения, значило бы
     * сверяться с тем, чего человек никогда не видел.
     *
     * @return list<QueryPlan>
     */
    private function anchorPlans(string $question): array
    {
        return $this->planner->planAll(
            $question,
            (new AudienceProfiles)->resolve(null, $question),
        );
    }

    public function test_a_bare_dimension_word_reuses_the_measure_and_period_of_the_previous_question(): void
    {
        $previous = 'какая выручка по категориям за прошлый месяц';

        // Сверка идёт с САМИМ планом опорного вопроса, а не со списком
        // показателей, выписанным в тест руками: показатели туда добавляет
        // и точка зрения вопроса, и правила planPivot, и продолжение обязано
        // повторить ровно то, что человек уже увидел, каким бы оно ни было.
        $anchor = $this->anchorPlans($previous);
        $this->assertCount(1, $anchor);

        $plans = $this->planner->planAll(query: 'а по складам', previousQuery: $previous);

        $this->assertCount(1, $plans);
        $plan = $plans[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame($anchor[0]->arguments['measures'], $plan->arguments['measures']);
        $this->assertSame('last_month', $plan->arguments['period'], 'период прошлого вопроса обязан сохраниться');
        $this->assertSame(['warehouse'], $plan->arguments['dimensions'], 'разрез обязан смениться на запрошенный');
    }

    public function test_another_dimension_word_works_the_same_way(): void
    {
        $plans = $this->planner->planAll(
            query: 'а по категориям',
            previousQuery: 'средний чек по складам за неделю',
        );

        $this->assertCount(1, $plans);
        $plan = $plans[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame('last_7_days', $plan->arguments['period']);
        $this->assertSame(['category'], $plan->arguments['dimensions']);
        // Показатель прошлого вопроса — средний чек — переносится как был,
        // включая сопутствующую величину (число чеков), которую добавляет
        // сам planPivot: продолжение не отменяет то, что решил обычный разбор.
        $this->assertContains('average_check', $plan->arguments['measures']);
    }

    /**
     * Склады и категории — закрытые перечни в два десятка строк, и разрез
     * по ним обязан отдаваться целиком, а не топ-20 по умолчанию: иначе
     * «а по складам» после рейтинга отвечало бы не всеми складами.
     */
    public function test_a_closed_list_dimension_asks_for_the_full_list(): void
    {
        $plans = $this->planner->planAll(
            query: 'а по складам',
            previousQuery: 'выручка за месяц',
        );

        $this->assertCount(1, $plans);
        $this->assertGreaterThanOrEqual(100, $plans[0]->arguments['limit']);
    }

    public function test_show_more_widens_an_open_dimension_moderately(): void
    {
        $plans = $this->planner->planAll(
            query: 'покажи ещё',
            previousQuery: 'топ 5 товаров по выручке',
        );

        $this->assertCount(1, $plans);
        $plan = $plans[0];

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame(['product_name'], $plan->arguments['dimensions']);
        $this->assertGreaterThan(5, $plan->arguments['limit'], 'лимит обязан вырасти относительно прошлого ответа');
        // «Ещё» — это больше, а не всё: скачок сразу на сотню строк товара
        // (в отличие от закрытого перечня складов) нечитаем и не нужен.
        $this->assertLessThan(100, $plan->arguments['limit']);
    }

    public function test_more_detail_is_understood_the_same_way_as_show_more(): void
    {
        $previous = 'топ 10 товаров по марже';
        $anchor = $this->anchorPlans($previous);
        $this->assertCount(1, $anchor);

        $plans = $this->planner->planAll(query: 'а подробнее', previousQuery: $previous);

        $this->assertCount(1, $plans);
        $this->assertSame($anchor[0]->arguments['measures'], $plans[0]->arguments['measures']);
        $this->assertGreaterThan($anchor[0]->arguments['limit'], $plans[0]->arguments['limit']);
    }

    /**
     * «Покажи ещё» после ОДНОГО ИТОГА (без разреза) расширять нечего:
     * там уже вся ответная строка — одно число, а не перечень.
     * Продолжение обязано честно отступить, а не выдумывать разрез,
     * которого вопрос не называл.
     */
    public function test_show_more_after_a_single_total_does_not_invent_a_dimension(): void
    {
        $plans = $this->planner->planAll(
            query: 'покажи ещё',
            previousQuery: 'какая выручка за прошлый месяц',
        );

        $this->assertSame([], $plans);
    }

    /**
     * Реплика со своим показателем — новый вопрос, а не продолжение,
     * даже когда обычный путь этот вопрос тоже не узнал (например, назван
     * товар, которого в витрине нет). Подставлять сюда разрез прошлого
     * ответа значило бы ответить не про то, о чём спросили на самом деле.
     */
    public function test_a_question_with_its_own_measure_is_never_treated_as_a_continuation(): void
    {
        $plans = $this->planner->planAll(
            query: 'какая маржа по товару НесуществующийТовар12345',
            previousQuery: 'выручка по складам за месяц',
        );

        $this->assertSame(
            [],
            $plans,
            'вопрос про товара нет в данных не должен подменяться складским разрезом прошлого ответа',
        );
    }

    /**
     * Без previousQuery поведение обязано остаться ровно таким же, как
     * до появления механизма продолжений: это чистое расширение, а не
     * замена прежнего пути.
     */
    public function test_without_a_previous_query_nothing_changes(): void
    {
        $this->assertSame([], $this->planner->planAll('а по складам'));
        $this->assertSame([], $this->planner->planAll('покажи ещё'));
    }

    /**
     * Продолжение продолжения не разрешается — и не зацикливается.
     * Один уровень назад достаточен: если прошлая реплика сама была
     * непонятной короткой фразой, второй такой же не из чего собрать.
     */
    public function test_a_continuation_of_a_continuation_does_not_crash_or_loop(): void
    {
        $plans = $this->planner->planAll(
            query: 'покажи ещё',
            previousQuery: 'а по складам',
        );

        $this->assertSame([], $plans);
    }

    /**
     * Период, заданный ТОЧКОЙ ЗРЕНИЯ прошлого вопроса, обязан сохраниться.
     *
     * Дефект найден живым прогоном, а не разбором кода, и тестами он
     * не ловился: «топ 5 товаров по выручке» разбирается с точки зрения
     * категорийного менеджера и отвечается за 90 дней, а в короткой реплике
     * «покажи ещё» точки зрения не видно — планировщик разбирал прошлый
     * вопрос заново уже без неё и возвращал период по умолчанию, 30 дней.
     *
     * Человек при этом видит тот же перечень с ДРУГИМИ числами и ничего
     * не знает о подмене: и 90 дней, и 30 дней — настоящие данные, просто
     * ответ не о том, что он только что смотрел.
     */
    public function test_a_period_that_came_from_the_previous_questions_perspective_is_kept(): void
    {
        $profiles = new AudienceProfiles;
        $anchor = 'топ 5 товаров по выручке';

        $anchorPlans = $this->planner->planAll($anchor, $profiles->resolve(null, $anchor));
        $this->assertCount(1, $anchorPlans);
        $anchorPeriod = $anchorPlans[0]->arguments['period'];

        // Предпосылка теста: период опорного вопроса действительно взят
        // у точки зрения, а не из слов вопроса — иначе проверять нечего.
        $this->assertSame('last_90_days', $anchorPeriod);

        $followUp = 'покажи ещё';
        $continuation = $this->planner->planAll(
            $followUp,
            $profiles->resolve(null, $followUp),
            $anchor,
        );

        $this->assertCount(1, $continuation);
        $this->assertSame(
            $anchorPeriod,
            $continuation[0]->arguments['period'],
            'продолжение отвечает за другой период, чем тот ответ, который человек только что видел',
        );
        $this->assertSame(
            $anchorPlans[0]->arguments['measures'],
            $continuation[0]->arguments['measures'],
            'показатели прошлого ответа обязаны сохраниться целиком',
        );
        $this->assertGreaterThan(
            $anchorPlans[0]->arguments['limit'],
            $continuation[0]->arguments['limit'],
            'меняться должен только объём перечня',
        );
    }

    /**
     * «Не понял ответ» — просьба объяснить ТО ЖЕ САМОЕ понятнее.
     *
     * Запрос повторяется без единого изменения: если переспрос вернёт
     * другие числа, станет хуже, чем было, — человек и так уже сказал,
     * что запутался.
     */
    public function test_a_complaint_about_clarity_repeats_the_very_same_query(): void
    {
        $previous = 'какая выручка по категориям за прошлый месяц';
        $anchor = $this->anchorPlans($previous);
        $this->assertCount(1, $anchor);

        $plans = $this->planner->planAll(query: 'не понял ответ', previousQuery: $previous);

        $this->assertCount(1, $plans);
        $this->assertSame($anchor[0]->tool, $plans[0]->tool);
        $this->assertSame(
            $anchor[0]->arguments,
            $plans[0]->arguments,
            'переспрос обязан спросить витрину ровно о том же — иначе числа разойдутся с тем ответом, который человек не понял',
        );
    }

    /**
     * Указание модели меняется — и только оно.
     *
     * Числа переспрос не пересказывает из прошлого текста, а берёт заново
     * из витрины: пересказ собственного ответа рубеж происхождения чисел
     * отверг бы, и правильно — проверять в нём было бы нечего.
     */
    public function test_the_clarity_complaint_changes_only_the_instruction(): void
    {
        $previous = 'какая выручка по категориям за прошлый месяц';
        $anchor = $this->anchorPlans($previous);

        $plans = $this->planner->planAll(query: 'не понял ответ', previousQuery: $previous);

        $focus = (string) $plans[0]->focus;

        $this->assertStringContainsString('понятнее', $focus);
        $this->assertStringContainsString('Ничего не вычисляй', $focus);

        // Указание прошлого плана — это не слог, а условия правильности:
        // какую строку называть и какие группы сравнивать. Потерять их,
        // переписывая ответ «попроще», значило бы починить изложение
        // ценой смысла.
        if ($anchor[0]->focus !== null) {
            $this->assertStringContainsString($anchor[0]->focus, $focus);
        }
    }

    /**
     * Переспрос работает для ЛЮБОГО инструмента, а не только для сводной
     * таблицы: план повторяется как есть, и заменять в нём нечего.
     */
    public function test_a_clarity_complaint_works_for_other_tools_too(): void
    {
        $previous = 'какая динамика выручки по месяцам';
        $anchor = $this->anchorPlans($previous);

        $this->assertSame('analyze_trend', $anchor[0]->tool, 'предпосылка теста: прошлый вопрос — не сводная таблица');

        $plans = $this->planner->planAll(query: 'объясни проще', previousQuery: $previous);

        $this->assertCount(1, $plans);
        $this->assertSame('analyze_trend', $plans[0]->tool);
        $this->assertSame($anchor[0]->arguments, $plans[0]->arguments);
    }

    /**
     * Настоящий аналитический вопрос переспросом не подменяется.
     *
     * «Объясни, почему упала выручка» — это разбор причин, а не просьба
     * пересказать прошлый ответ. Механизм защищён тем, что включается
     * только там, где обычный разбор не узнал НИЧЕГО, — и эта проверка
     * стережёт именно это свойство.
     */
    public function test_a_real_analytical_question_is_not_hijacked_by_the_rephrasing_branch(): void
    {
        $previous = 'какая выручка по категориям за прошлый месяц';

        foreach (['объясни почему упала выручка', 'непонятно почему просела маржа'] as $question) {
            $plans = $this->planner->planAll(query: $question, previousQuery: $previous);

            $this->assertNotEmpty($plans, $question);
            $this->assertSame(
                'explain_change',
                $plans[0]->tool,
                "«{$question}» — вопрос о причинах, а не просьба пересказать прошлый ответ",
            );
        }
    }

    /** Без прошлого вопроса пересказывать нечего. */
    public function test_a_clarity_complaint_without_history_resolves_to_nothing(): void
    {
        $this->assertSame([], $this->planner->planAll('не понял ответ'));
    }

    /**
     * Составной прошлый вопрос: продолжение относится к ПОСЛЕДНЕЙ его
     * части — она и есть самый вероятный предмет короткой реплики сразу
     * после ответа.
     *
     * Здесь последняя часть — динамика (analyze_trend), а её продолжение
     * механизм строить не умеет: разрез и лимит как заменяемые поля есть
     * только у run_pivot_query. Поэтому верный исход — отступить, а не
     * подставить разрез в первую попавшуюся часть вопроса: ответ «склады
     * вместо динамики» был бы ответом не на то, о чём спросили.
     *
     * Проверяется именно это: и выбор последней части, и честный отказ.
     */
    public function test_a_continuation_attaches_to_the_last_clause_and_declines_what_it_cannot_rebuild(): void
    {
        $previous = 'покажи выручку по категориям и сделай динамику по месяцам';

        // Предпосылка теста: прошлый вопрос действительно делится надвое,
        // и последняя часть — динамика. Если деление изменится, тест
        // обязан сказать об этом здесь, а не молча проверять другое.
        $previousPlans = $this->planner->planAll($previous);
        $this->assertCount(2, $previousPlans);
        $this->assertSame('analyze_trend', $previousPlans[1]->tool);

        $this->assertSame(
            [],
            $this->planner->planAll(query: 'а по складам', previousQuery: $previous),
            'продолжение динамики строить нечем — отступить честнее, чем ответить про другую часть вопроса',
        );
    }
}
