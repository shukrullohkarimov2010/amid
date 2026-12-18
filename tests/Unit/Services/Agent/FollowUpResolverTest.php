<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\DTO\Analytics\PivotSpec;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolution;
use App\Services\Agent\FollowUpResolver;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\ReportEdit;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Agent\WriteRequestDetector;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Состояние диалога (волна 2, пункт A): короткая реплика меняет в прошлом запросе ровно названное, остальное наследует.
 *
 * Классы реплик проверяются на фейковых справочниках, без названий реальных магазинов и товаров: устройство разбора
 * одно для любых названий.
 */
class FollowUpResolverTest extends TestCase
{
    private QueryPlanner $planner;

    private FollowUpResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 12:00:00');

        $assortment = new FakeAssortment;
        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
        );
        $this->resolver = new FollowUpResolver($this->planner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function frameOf(string $question, string $scopeHash = ''): DialogueFrame
    {
        $plan = $this->planner->planAll($question)[0] ?? null;
        $this->assertNotNull($plan, 'Открывающий вопрос должен иметь план: '.$question);

        return DialogueFrame::fromPlan($plan, $question, 'ru', 'ok', $scopeHash);
    }

    private function followUp(string $question, string $utterance): ?QueryPlan
    {
        $resolution = $this->resolver->resolve($utterance, $this->frameOf($question), '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);

        return $resolution->plans[0];
    }

    /**
     * Реплика → что в плане изменено и что осталось от прошлого запроса.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function followUps(): array
    {
        $base = 'выручка по категориям за ноябрь';

        return [
            // Период: меняется только он.
            'прошлый месяц' => [$base, 'а в прошлом месяце?', ['period' => 'last_month', 'dimensions' => ['category'], 'inherits_measures' => true]],
            'за сентябрь' => [$base, 'то же за сентябрь', ['period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'dimensions' => ['category']]],
            'в октябре' => [$base, 'а в октябре?', ['period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'dimensions' => ['category']]],
            'прошлая неделя' => [$base, 'и за прошлую неделю', ['period' => 'last_week', 'dimensions' => ['category']]],
            'вчера' => [$base, 'а вчера?', ['period' => 'yesterday', 'dimensions' => ['category']]],
            'последние дни' => [$base, 'а за последние 14 дней?', ['period_start' => '2026-11-30', 'period_end' => '2026-12-13', 'dimensions' => ['category']]],
            'тот же месяц другого года' => [$base, 'а за ноябрь 2025?', ['period_start' => '2025-11-01', 'period_end' => '2025-11-30', 'dimensions' => ['category']]],
            // Разрез: меняется только он, период и показатели остаются.
            'по магазинам' => [$base, 'а по магазинам?', ['dimensions' => ['warehouse'], 'period_start' => '2026-11-01', 'inherits_measures' => true]],
            'теперь по товарам' => [$base, 'теперь по товарам', ['dimensions' => ['product_name'], 'period_start' => '2026-11-01']],
            'по дням' => [$base, 'и по дням', ['dimensions' => ['day'], 'period_start' => '2026-11-01']],
            'по месяцам' => [$base, 'а теперь по месяцам', ['dimensions' => ['month'], 'period_start' => '2026-11-01']],
            // Показатель: меняется только он.
            'маржа' => [$base, 'а маржа?', ['measures' => ['margin'], 'dimensions' => ['category'], 'period_start' => '2026-11-01']],
            'количество' => [$base, 'а количество?', ['measures' => ['quantity'], 'dimensions' => ['category'], 'period_start' => '2026-11-01']],
            'то же по среднему чеку' => [$base, 'то же по среднему чеку', ['measures' => ['average_check'], 'dimensions' => ['category'], 'period_start' => '2026-11-01']],
            'число чеков' => [$base, 'а сколько чеков?', ['measures' => ['orders_count'], 'dimensions' => ['category'], 'period_start' => '2026-11-01']],
            // Сколько строк.
            'топ пять' => [$base, 'топ 5', ['limit' => 5, 'dimensions' => ['category'], 'period_start' => '2026-11-01']],
            'три лучших' => [$base, 'а теперь 3 лучших', ['limit' => 3, 'dimensions' => ['category']]],
            // Вид ответа: тот же запрос.
            'таблицей' => [$base, 'покажи таблицей', ['dimensions' => ['category'], 'period_start' => '2026-11-01', 'inherits_measures' => true]],
            'графиком' => [$base, 'теперь графиком', ['dimensions' => ['category'], 'period_start' => '2026-11-01']],
            'диаграммой' => [$base, 'а в виде диаграммы?', ['dimensions' => ['category'], 'period_start' => '2026-11-01']],
            // Отбор: новое название (город, формат) — отбор по магазинам, остальное прежнее.
            'город' => [$base, 'а по Омску?', ['dimensions' => ['category'], 'period_start' => '2026-11-01', 'filter' => ['warehouse', 'eq', 'Омск']]],
            'другой город' => [$base, 'а в Химках', ['dimensions' => ['category'], 'filter' => ['warehouse', 'eq', 'Химки']]],
            'город из нескольких магазинов' => [$base, 'а по Москве', ['dimensions' => ['category'], 'filter' => ['warehouse', 'in', 'Москва']]],
            'формат' => [$base, 'а по гипермаркетам?', ['dimensions' => ['category'], 'filter' => ['warehouse', 'in', 'Гипермаркет']]],
            // Отбор: исключение названного.
            'без молочных' => [$base, 'а без молочных продуктов', ['dimensions' => ['category'], 'filter' => ['category', 'not_in', 'Молочные']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $expect
     */
    #[DataProvider('followUps')]
    public function test_a_short_reply_changes_only_what_it_names(string $question, string $utterance, array $expect): void
    {
        $plan = $this->followUp($question, $utterance);
        $before = $this->planner->planAll($question)[0];
        $arguments = $plan->arguments;

        $this->assertSame($before->tool, $plan->tool, $utterance);

        foreach (['period', 'period_start', 'period_end', 'limit'] as $key) {
            if (array_key_exists($key, $expect)) {
                $this->assertSame($expect[$key], $arguments[$key] ?? null, $utterance.': '.$key);
            }
        }

        if (isset($expect['measures'])) {
            $this->assertSame($expect['measures'], $arguments['measures'], $utterance.': показатели');
        }

        if (isset($expect['inherits_measures'])) {
            $this->assertSame($before->arguments['measures'], $arguments['measures'], $utterance.': показатели унаследованы');
        }

        if (isset($expect['dimensions'])) {
            $this->assertSame($expect['dimensions'], $arguments['dimensions'] ?? null, $utterance.': разрез');
        }

        if (isset($expect['filter'])) {
            [$column, $operator, $contains] = $expect['filter'];
            $found = array_filter(
                (array) ($arguments['filters'] ?? []),
                static fn (array $filter): bool => $filter['column'] === $column && $filter['operator'] === $operator
                    && str_contains(json_encode($filter['value'], JSON_UNESCAPED_UNICODE), $contains),
            );
            $this->assertNotEmpty($found, $utterance.': отбор '.$column.' '.$operator);
        }

        $this->assertStringContainsString('продолжение прошлого вопроса', (string) $plan->focus, $utterance.': ответ называет, что унаследовано');
    }

    public function test_the_replaced_period_is_marked_as_chosen_not_defaulted(): void
    {
        $plan = $this->followUp('выручка по категориям за ноябрь', 'а в прошлом месяце?');

        $this->assertTrue($plan->periodIsDeliberate);
        $this->assertArrayNotHasKey('period_start', $plan->arguments, 'старые границы не остаются рядом с новым окном');
    }

    public function test_a_new_store_replaces_the_previous_store_instead_of_adding_to_it(): void
    {
        $frame = $this->frameOf('топ 10 товаров по выручке за неделю по Омску');
        $first = $frame->toPlan();

        $resolution = $this->resolver->resolve('а по Химкам?', $frame, '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $columns = array_column((array) $resolution->plans[0]->arguments['filters'], 'column');
        $this->assertSame(array_count_values($columns)['warehouse'] ?? 0, 1, 'отбор по магазину один: новый заменил прежний');
        $this->assertSame($first->arguments['dimensions'], $resolution->plans[0]->arguments['dimensions']);
    }

    public function test_the_rest_turns_the_previous_filter_around(): void
    {
        $frame = $this->frameOf('выручка за ноябрь по Омску');
        $resolution = $this->resolver->resolve('и по остальным', $frame, '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $filters = (array) $resolution->plans[0]->arguments['filters'];
        $this->assertSame('not_in', $filters[0]['operator']);
        $this->assertContains('Гипермаркет Омск Северный', (array) $filters[0]['value'], 'те же магазины, что были в отборе, теперь исключены');
        $this->assertSame('warehouse', $filters[0]['column']);
    }

    public function test_the_rest_without_a_filter_to_turn_around_asks_one_question(): void
    {
        $resolution = $this->resolver->resolve('и по остальным', $this->frameOf('выручка по категориям за ноябрь'), '');

        $this->assertSame(FollowUpResolution::CLARIFY, $resolution->kind);
        $this->assertStringContainsString('Остальные — это кто', (string) $resolution->question);
        $this->assertStringContainsString('выручка по категориям за ноябрь', (string) $resolution->question, 'вопрос называет прошлый запрос');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function vagueReplies(): array
    {
        return [
            'по-другому' => ['а теперь по-другому'],
            'иначе' => ['а давай иначе'],
            'по-новому' => ['то же самое но по-новому'],
        ];
    }

    #[DataProvider('vagueReplies')]
    public function test_a_reply_that_does_not_say_what_to_change_gets_one_clarifying_question(string $utterance): void
    {
        $resolution = $this->resolver->resolve($utterance, $this->frameOf('выручка по категориям за ноябрь'), '');

        $this->assertSame(FollowUpResolution::CLARIFY, $resolution->kind, $utterance);
        $this->assertStringContainsString('период, показатель, разрез', (string) $resolution->question);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notFollowUps(): array
    {
        return [
            'полный вопрос' => ['выручка по магазинам за октябрь'],
            'свой показатель без связки' => ['маржа по категориям за ноябрь'],
            'новая тема' => ['сколько у нас магазинов'],
            'длинный вопрос' => ['покажи мне пожалуйста выручку и маржу по всем категориям за последние три месяца подробно'],
            'пустая реплика' => ['   '],
            'приветствие' => ['привет'],
        ];
    }

    #[DataProvider('notFollowUps')]
    public function test_what_is_not_an_edit_stays_with_the_old_path(string $utterance): void
    {
        $resolution = $this->resolver->resolve($utterance, $this->frameOf('выручка по категориям за ноябрь'), '');

        $this->assertSame(FollowUpResolution::NONE, $resolution->kind, $utterance);
    }

    /**
     * Найдено живой перепиской: после рейтинга горошка реплика «майнез кальве» прилипла к категории «Горошек» и ответилась
     * «ни одна строка не подошла». Название товара, которого нет в прежних категориях, — новый вопрос, а не уточнение.
     */
    public function test_a_product_that_is_not_in_the_previous_categories_starts_a_new_question(): void
    {
        $frame = $this->frameOf('выручка по товарам категории Молочные продукты за ноябрь');
        $categories = array_column(array_filter($frame->plan['arguments']['filters'] ?? [], static fn (array $filter): bool => ($filter['column'] ?? null) === 'category'), 'value');
        $this->assertNotEmpty($categories, 'опорный вопрос обязан иметь отбор по категории');

        $other = $this->resolver->resolve('лимонад криница', $frame, '');
        $this->assertNotEmpty($this->planner->followUpDelta('лимонад криница')['filters'], 'реплика разобрана как название товара');
        $this->assertSame(FollowUpResolution::NONE, $other->kind, 'лимонада нет среди молочных продуктов');

        $inside = $this->resolver->resolve('молоко домик', $frame, '');
        $this->assertSame(FollowUpResolution::PLANS, $inside->kind, 'такая марка есть среди молочных продуктов: это уточнение');
        $filters = array_column($inside->plans[0]->arguments['filters'], 'column');
        $this->assertContains('category', $filters, 'уточнение сужает прежний отбор');
        $this->assertContains('product_name', $filters);
    }

    public function test_without_a_frame_nothing_is_inherited(): void
    {
        $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve('а в прошлом месяце?', null, '')->kind);
    }

    public function test_a_frame_built_for_another_scope_is_not_applied(): void
    {
        $frame = $this->frameOf('выручка по категориям за ноябрь', 'scope-of-another-role');

        $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve('а в прошлом месяце?', $frame, 'scope-of-this-user')->kind);
        $this->assertSame(FollowUpResolution::PLANS, $this->resolver->resolve('а в прошлом месяце?', $frame, 'scope-of-another-role')->kind);
        $this->assertSame(FollowUpResolution::PLANS, $this->resolver->resolve('а в прошлом месяце?', $this->frameOf('выручка по категориям за ноябрь'), 'any')->kind, 'кадр без отпечатка области не блокируется');
    }

    public function test_a_clarifying_question_is_also_withheld_for_a_foreign_frame(): void
    {
        $frame = $this->frameOf('выручка по категориям за ноябрь', 'scope-of-another-role');

        $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve('а теперь по-другому', $frame, 'scope-of-this-user')->kind);
    }

    /**
     * Цепочки из трёх-четырёх реплик: правки накапливаются, каждая меняет своё.
     */
    public function test_a_chain_of_edits_accumulates_them_one_by_one(): void
    {
        $frame = $this->frameOf('выручка по категориям за ноябрь');
        $steps = [
            'а в прошлом месяце?' => static fn (array $a): bool => ($a['period'] ?? null) === 'last_month' && $a['dimensions'] === ['category'],
            'а маржа?' => static fn (array $a): bool => $a['measures'] === ['margin'] && ($a['period'] ?? null) === 'last_month' && $a['dimensions'] === ['category'],
            'теперь по магазинам' => static fn (array $a): bool => $a['dimensions'] === ['warehouse'] && $a['measures'] === ['margin'] && ($a['period'] ?? null) === 'last_month',
            'топ 3' => static fn (array $a): bool => $a['limit'] === 3 && $a['dimensions'] === ['warehouse'] && $a['measures'] === ['margin'],
        ];

        foreach ($steps as $utterance => $check) {
            $resolution = $this->resolver->resolve($utterance, $frame, '');
            $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);
            $this->assertTrue($check($resolution->plans[0]->arguments), $utterance.': '.json_encode($resolution->plans[0]->arguments, JSON_UNESCAPED_UNICODE));
            $frame = DialogueFrame::fromPlan($resolution->plans[0], $utterance);
        }
    }

    public function test_a_chain_survives_storage_between_replies(): void
    {
        $frame = $this->frameOf('топ 10 товаров по выручке за неделю');

        // Кадр лежит в JSON-поле сообщения: туда и обратно без потерь.
        $stored = json_decode(json_encode($frame->toArray(), JSON_UNESCAPED_UNICODE), true);
        $restored = DialogueFrame::fromArray($stored);

        $this->assertNotNull($restored);
        $this->assertEquals($frame->toPlan(), $restored->toPlan());
        $this->assertSame($frame->parsed->metrics, $restored->parsed->metrics);

        $resolution = $this->resolver->resolve('а за месяц?', $restored, '');
        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $this->assertSame(10, $resolution->plans[0]->arguments['limit'], 'лимит из кадра сохранён');
    }

    public function test_a_damaged_or_foreign_version_frame_is_not_a_frame(): void
    {
        $good = $this->frameOf('выручка за ноябрь')->toArray();

        $this->assertNotNull(DialogueFrame::fromArray($good));
        $this->assertNull(DialogueFrame::fromArray(['version' => 99] + $good));
        $this->assertNull(DialogueFrame::fromArray(null));
        $this->assertNull(DialogueFrame::fromArray('текст'));
        $this->assertNull(DialogueFrame::fromArray(['version' => 1, 'parsed' => [], 'plan' => $good['plan']]));
        $this->assertNull(DialogueFrame::fromArray(['version' => 1, 'parsed' => $good['parsed'], 'plan' => ['tool' => 'x']]));
    }

    public function test_the_frame_keeps_the_request_and_never_the_data(): void
    {
        $encoded = json_encode($this->frameOf('топ 5 товаров по выручке за неделю')->toArray(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('"rows"', $encoded);
        $this->assertStringContainsString('"tool":"run_pivot_query"', $encoded);
        $this->assertStringContainsString('"metrics"', $encoded);
        $this->assertStringContainsString('"result_digest":null', $encoded);
    }

    public function test_comparison_replays_only_the_two_windows_under_the_same_scope(): void
    {
        $frame = $this->frameOf('выручка за сентябрь', 'same');
        $prior = ['start' => '2026-08-01', 'end' => '2026-08-31'];
        $frame = new DialogueFrame($frame->parsed, $frame->plan, $frame->question, previousWindow: $prior);
        $decoded = DialogueFrame::fromArray($frame->toArray());
        $result = $this->resolver->resolve('Сопоставь их', $decoded, 'same');
        $this->assertCount(2, $result->plans);
        $this->assertSame('2026-08-01', $result->plans[1]->arguments['period_start']);
        $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve('Сопоставь их', $decoded, 'other')->kind);
        $this->assertSame('2026-08-31', $this->resolver->resolve('а за предыдущий месяц?', $decoded, 'same')->plans[0]->arguments['period_end']);
    }

    public function test_edits_rebuild_sorting_and_pagination_across_time_and_business_dimensions(): void
    {
        $schema = new AnalyticsSchema;
        $compiler = new QueryCompiler($schema);
        foreach (['revenue', 'margin', 'orders_count', 'average_check'] as $metric) {
            foreach (['day', 'week', 'month'] as $grain) {
                $plan = new QueryPlan('run_pivot_query', [
                    'table' => 'sales', 'measures' => [$metric], 'dimensions' => [$grain],
                    'order_by' => $grain, 'order_direction' => 'asc', 'limit' => 100, 'offset' => 50,
                    'period_start' => '2026-02-01', 'period_end' => '2026-02-28',
                ], 'query', 'test');
                foreach (['по категориям' => ['category', 'desc', 20], 'три худших' => ['category', 'asc', 3],
                    'пять лучших' => ['category', 'desc', 5], 'по возрастанию' => ['category', 'asc', 5],
                    'по магазинам' => ['warehouse', 'asc', 5], 'построй график' => ['warehouse', 'asc', 5]] as $text => [$dim, $direction, $limit]) {
                    $edit = $this->resolver->resolve($text, DialogueFrame::fromPlan($plan, 'тест'), '');
                    $this->assertSame(FollowUpResolution::PLANS, $edit->kind, $text);
                    $plan = $edit->plans[0];
                    $args = $plan->arguments;
                    $this->assertSame([$metric], $args['measures']);
                    $this->assertSame([$dim], $args['dimensions']);
                    $this->assertSame($metric, $args['order_by']);
                    $this->assertSame($direction, $args['order_direction']);
                    $this->assertSame($limit, $args['limit']);
                    $this->assertSame(0, $args['offset'] ?? 0);
                    $this->assertSame([], $args['filters'] ?? []);
                    $spec = PivotSpec::fromArray($args, $schema, new PeriodResolver);
                    $this->assertStringContainsString('ORDER BY m_'.$metric.' '.strtoupper($direction), $compiler->compile($spec));
                }
            }
        }
    }

    public function test_ranking_needs_a_subject_and_never_defaults_to_products(): void
    {
        $frame = $this->frameOf('выручка за ноябрь');
        $this->assertSame(FollowUpResolution::CLARIFY, $this->resolver->resolve('топ 4', $frame, '')->kind);
    }

    public function test_a_named_period_replaces_the_default_marker_and_resets_offset(): void
    {
        $plan = new QueryPlan('run_pivot_query', [
            'table' => 'sales', 'measures' => ['margin'], 'dimensions' => ['warehouse'], 'offset' => 40,
            'period' => 'last_month', 'assumed_period' => true,
        ], 'query', 'test');
        $args = $this->resolver->resolve('А за февраль?', DialogueFrame::fromPlan($plan, 'тест'), '')->plans[0]->arguments;
        $this->assertArrayNotHasKey('assumed_period', $args);
        $this->assertSame(0, $args['offset'] ?? 0);
    }

    public function test_only_complete_metric_names_can_be_added_to_an_existing_report(): void
    {
        $detector = new WriteRequestDetector;
        $frame = $this->frameOf('выручка по категориям за октябрь', 'here');
        foreach (['Добавь в отчёт маржу и число чеков', 'Включи маржу, количество чеков', 'Покажи также маржу и количество чеков'] as $text) {
            $this->assertFalse($detector->isWriteRequest($text, $frame));
            $resolved = $this->resolver->resolve($text, $frame, 'here');
            $this->assertSame(FollowUpResolution::PLANS, $resolved->kind);
            $args = $resolved->plans[0]->arguments;
            $this->assertSame(['margin', 'orders_count'], $args['summary_measures']);
            $this->assertSame('revenue', $args['measures'][0]);
            $this->assertSame('2026-10-01', $args['period_start']);
            $this->assertSame(['category'], $args['dimensions']);
            $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve($text, $frame, 'other')->kind);
        }
        $this->assertTrue($detector->isWriteRequest('Добавь маржу'));
        foreach (['Добавь выручку 500', 'Добавь маржу в базу', 'Добавь выручку и измени цену', 'Добавь выручку в 1С', 'Добавь запись в журнал'] as $write) {
            $this->assertTrue($detector->isWriteRequest($write, $frame), $write);
            $this->assertNull(ReportEdit::parse($write, $frame));
        }
    }

    public function test_removing_a_store_condition_keeps_filters_on_other_columns_for_both_windows(): void
    {
        $category = ['column' => 'category', 'operator' => 'eq', 'value' => 'Чай'];
        $plan = new QueryPlan('run_pivot_query', ['measures' => ['orders_count'],
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Филиал'], $category],
            'period_start' => '2025-11-01', 'period_end' => '2025-11-30', 'dimensions' => ['warehouse', 'category'],
            'order_by' => 'warehouse', 'offset' => 20], 'query', 'test');
        $frame = DialogueFrame::fromPlan($plan, 'test');
        $frame = new DialogueFrame($frame->parsed, $frame->plan, previousWindow: ['start' => '2025-10-01', 'end' => '2025-10-31'], comparing: true);
        $resolved = $this->resolver->resolve('А по сети в целом?', $frame, '');
        $this->assertCount(2, $resolved->plans);
        foreach ($resolved->plans as $current) {
            $this->assertSame([$category], $current->arguments['filters']);
            $this->assertSame(['category'], $current->arguments['dimensions']);
            $this->assertArrayNotHasKey('offset', $current->arguments);
            $this->assertArrayNotHasKey('order_by', $current->arguments);
        }
    }

    public function test_a_metric_selection_inherits_only_compatible_context_for_both_windows(): void
    {
        $filter = ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Север'];
        $plan = new QueryPlan('run_pivot_query', [
            'table' => 'sales', 'measures' => ['revenue', 'cost'], 'dimensions' => ['category'], 'filters' => [$filter],
            'period_start' => '2025-03-01', 'period_end' => '2025-03-31', 'order_by' => 'revenue', 'order_direction' => 'desc',
            'offset' => 10, 'limit' => 5, 'summary_measures' => ['cost'], 'daily_mean' => true,
        ], 'query', 'test');
        $frame = DialogueFrame::fromPlan($plan, 'test', scopeHash: 'here');
        $frame = new DialogueFrame($frame->parsed, $frame->plan, previousWindow: ['start' => '2025-01-01', 'end' => '2025-01-31'], comparing: true);
        foreach (['Маржа?' => ['margin'], 'Только средний чек' => ['average_check'],
            'Теперь маржа и количество чеков' => ['margin', 'orders_count'],
            'А средний чек, себестоимость и маржа?' => ['average_check', 'cost', 'margin']] as $text => $metrics) {
            $resolved = $this->resolver->resolve($text, $frame, 'here');
            $this->assertCount(2, $resolved->plans, $text);
            foreach ($resolved->plans as $index => $current) {
                $args = $current->arguments;
                $this->assertSame($metrics, $args['measures']);
                $this->assertSame($metrics[0], $args['order_by']);
                $this->assertSame(5, $args['limit']);
                $this->assertSame([$filter], $args['filters']);
                $this->assertSame(['category'], $args['dimensions']);
                $this->assertSame($index ? '2025-01-01' : '2025-03-01', $args['period_start']);
                $this->assertArrayNotHasKey('offset', $args);
                $this->assertArrayNotHasKey('daily_mean', $args);
                $this->assertArrayNotHasKey('summary_measures', $args);
            }
            $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve($text, $frame, 'elsewhere')->kind);
        }
    }

    public function test_changing_metrics_does_not_repurpose_a_threshold_or_a_time_sort(): void
    {
        $args = ['measures' => ['revenue'], 'dimensions' => ['week'], 'order_by' => 'week', 'period' => 'last_month'];
        $frame = DialogueFrame::fromPlan(new QueryPlan('run_pivot_query', $args, 'query', 'test'), 'test');
        $response = $this->resolver->resolve('Число чеков и маржа?', $frame, '');
        $this->assertSame('week', $response->plans[0]->arguments['order_by']);
        $this->assertTrue($response->plans[0]->arguments['list_measures']);
        $args['materiality'] = [['measure' => 'revenue', 'min_value' => 1000]];
        $frame = DialogueFrame::fromPlan(new QueryPlan('run_pivot_query', $args, 'query', 'test'), 'test');
        $this->assertSame(FollowUpResolution::CLARIFY, $this->resolver->resolve('Маржа?', $frame, '')->kind);
    }
}
