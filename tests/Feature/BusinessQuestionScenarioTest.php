<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartSync;
use App\Services\Authorization\AccessControlService;
use App\Services\Data\ClickHouseService;
use App\Services\RAG\RAGService;
use App\Services\Tools\AttributeAnalysisTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Два деловых вопроса, проверенные насквозь: от формулировки пользователя
 * до текста, который увидит человек.
 *
 *  1. «Что закупать, а что вывести из ассортимента».
 *  2. «На что покупатели лимонада обращают внимание — на вкус».
 *
 * Проверяется не то, что агент отвечает, а то, что он отвечает ТОЛЬКО
 * измеренным. Для каждого вопроса есть пара сценариев: добросовестный ответ
 * обязан дойти до пользователя целиком, ответ с выдуманной цифрой — не дойти
 * вовсе.
 *
 * Граница метода, важная для доверия к этим тестам: модель здесь подставная,
 * и её реплики заданы сценарием. Тесты доказывают поведение системы при
 * данном ответе модели, но не доказывают, что живой qwen3.5:9b выберет
 * нужный инструмент. Первое — предмет кода и проверяется здесь; второе —
 * предмет промпта и описаний инструментов, и проверяется только на стенде.
 */
class BusinessQuestionScenarioTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Без пользователя ни один инструмент не проходит авторизацию,
        // список доступных оказывается пустым, и рубежи, завязанные на
        // наличие инструментов, не включаются вовсе. Тест без этого
        // проверял бы пустоту.
        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    /**
     * Подставная модель: на первом круге вызывает инструмент, на втором
     * выдаёт заданный ответ.
     */
    private function agentThatCalls(string $tool, array $arguments, string $finalAnswer): AgentService
    {
        $llm = new class($tool, $arguments, $finalAnswer) implements LLMDriver
        {
            private int $turn = 0;

            public function __construct(
                private readonly string $tool,
                private readonly array $arguments,
                private readonly string $answer,
            ) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: $this->answer, toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                if ($this->turn++ === 0) {
                    yield json_encode(['tool_calls' => [[
                        'id' => 'call_1',
                        'function' => ['name' => $this->tool, 'arguments' => json_encode($this->arguments)],
                    ]]], JSON_THROW_ON_ERROR);

                    return;
                }

                yield $this->answer;
            }
        };

        return $this->assemble($llm);
    }

    /**
     * Подставная модель, которая отвечает сразу, не обращаясь к инструментам.
     */
    private function agentThatAnswersFromMemory(string $answer): AgentService
    {
        $llm = new class($answer) implements LLMDriver
        {
            public function __construct(private readonly string $answer) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: $this->answer, toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield $this->answer;
            }
        };

        return $this->assemble($llm);
    }

    private function assemble(LLMDriver $llm): AgentService
    {
        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
        );

        // Регистрируются настоящие инструменты приложения — подменена
        // только модель и витрина. Иначе тест проверял бы сам себя.
        foreach (app(ToolRegistry::class)->all() as $tool) {
            $agent->registerTool($tool);
        }

        return $agent;
    }

    /**
     * @param  iterable<string>  $events
     */
    private function userSees(iterable $events): string
    {
        $text = '';

        foreach ($events as $event) {
            if (! str_starts_with($event, 'event: token')) {
                continue;
            }

            $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

            if (is_array($payload) && is_string($payload['token'] ?? null)) {
                $text .= $payload['token'];
            }
        }

        return $text;
    }

    /**
     * Пришёл ли отказ отдельным событием.
     *
     * Отвергнутый ответ не отдаётся токеном: текст мог уже уйти на экран,
     * и дописать к нему «у меня нет данных» значило бы показать оба
     * утверждения сразу. Клиент по этому событию снимает сообщение целиком.
     *
     * @param  list<string>  $events
     */
    private function wasRejected(array $events): bool
    {
        foreach ($events as $event) {
            if (str_starts_with($event, 'event: verification_failed')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function jsonEachRow(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));
    }

    /**
     * Витрина с ассортиментом лимонадов.
     */
    private function fakeWarehouse(): void
    {
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date)')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01', 'last_date' => now()->format('Y-m-d'), 'rows' => 100000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at)')) {
                return Http::response($this->jsonEachRow([['updated_at' => now()->format('Y-m-d H:i:s')]]));
            }

            // Справочник, по которому разбор вопроса опознаёт товарную группу.
            // Без него предмет вопроса не проверить, и планировщик — правильно —
            // отказывается подставлять непроверенное слово в фильтр.
            if (str_contains($sql, 'countIf(match(lowerUTF8(name)')) {
                return Http::response($this->jsonEachRow([$this->stemMatches($sql)]));
            }

            if (str_contains($sql, 'DISTINCT category')) {
                return Http::response($this->jsonEachRow([['value' => 'Напитки']]));
            }

            // Срез товаров для разбора по свойствам.
            if (str_contains($sql, 'AS item_name') && str_contains($sql, 'AS total_revenue')) {
                return Http::response($this->jsonEachRow([
                    ['sku' => 'LM-1', 'item_name' => 'Лимонад Дюшес 1,5 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 310000.0, 'total_quantity' => 6200.0, 'orders_count' => 900],
                    ['sku' => 'LM-2', 'item_name' => 'Лимонад Тархун 1,5 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 280000.0, 'total_quantity' => 5600.0, 'orders_count' => 850],
                    ['sku' => 'LM-3', 'item_name' => 'Лимонад Дюшес 0,5 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 120000.0, 'total_quantity' => 4000.0, 'orders_count' => 700],
                    ['sku' => 'LM-4', 'item_name' => 'Лимонад Тархун 0,5 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 95000.0, 'total_quantity' => 3100.0, 'orders_count' => 620],
                    ['sku' => 'LM-5', 'item_name' => 'Лимонад Вишня 0,33 л ж/б', 'item_category' => 'Напитки',
                        'total_revenue' => 41000.0, 'total_quantity' => 1300.0, 'orders_count' => 300],
                    ['sku' => 'LM-6', 'item_name' => 'Лимонад Лимон 0,33 л ж/б', 'item_category' => 'Напитки',
                        'total_revenue' => 38000.0, 'total_quantity' => 1200.0, 'orders_count' => 280],
                    ['sku' => 'LM-7', 'item_name' => 'Лимонад Яблоко 2 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 355000.0, 'total_quantity' => 7100.0, 'orders_count' => 950],
                    ['sku' => 'LM-8', 'item_name' => 'Лимонад Апельсин 2 л ПЭТ', 'item_category' => 'Напитки',
                        'total_revenue' => 340000.0, 'total_quantity' => 6800.0, 'orders_count' => 930],
                ]));
            }

            // Вклад позиций для ABC-анализа.
            if (str_contains($sql, 'HAVING value > 0')) {
                return Http::response($this->jsonEachRow([
                    ['item' => 'Лимонад Яблоко 2 л ПЭТ', 'value' => 355000.0],
                    ['item' => 'Лимонад Дюшес 1,5 л ПЭТ', 'value' => 310000.0],
                    ['item' => 'Лимонад Вишня 0,33 л ж/б', 'value' => 41000.0],
                ]));
            }

            return Http::response('');
        });
    }

    /**
     * Ответ справочника: сколько наименований содержит каждую основу.
     *
     * Основы вынимаются из самого запроса и считаются по тому же перечню
     * лимонадов, что отдаёт витрина. Заглушка, отвечающая одинаковым числом
     * на любую основу, признала бы товаром любое слово вопроса — то есть
     * ровно ту ошибку, ради которой справочник и спрашивается.
     *
     * @return array<string, int>
     */
    private function stemMatches(string $sql): array
    {
        $names = [
            'Лимонад Дюшес 1,5 л ПЭТ', 'Лимонад Тархун 1,5 л ПЭТ', 'Лимонад Дюшес 0,5 л ПЭТ',
            'Лимонад Тархун 0,5 л ПЭТ', 'Лимонад Вишня 0,33 л ж/б', 'Лимонад Лимон 0,33 л ж/б',
            'Лимонад Яблоко 2 л ПЭТ', 'Лимонад Апельсин 2 л ПЭТ',
        ];

        // Основы вынимаются из шаблона поиска с начала слова — того самого,
        // которым инструмент отличает «сок» от «высокий», а «дел» от «изделия».
        preg_match_all("/\(\^\|\[\^0-9a-zа-яё\]\)([^']*)'/u", $sql, $matches);

        $row = [];

        foreach ($matches[1] as $index => $stem) {
            $pattern = '/(?<![\p{L}\d])'.preg_quote($stem, '/').'/iu';

            $row['s'.$index] = count(array_filter(
                $names,
                static fn (string $name): bool => preg_match($pattern, $name) === 1,
            ));
        }

        return $row;
    }

    // ----- Вопрос 1: что закупать, а что вывести -------------------------

    private const PROCUREMENT_QUESTION = 'дай рекомендации что закупать а что вывести из ассортимента';

    /**
     * Добросовестный ответ обязан дойти до пользователя целиком.
     */
    public function test_procurement_advice_grounded_in_data_reaches_the_user(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatCalls('abc_xyz_analysis', ['dimension' => 'product_name', 'include_xyz' => false], <<<'ANSWER'
            По данным витрины группа A — «Лимонад Яблоко 2 л ПЭТ» с выручкой 355 000 ₽,
            это 50.28% результата. Кандидат на вывод — «Лимонад Вишня 0,33 л ж/б»: 41 000 ₽.
            ANSWER);

        $seen = $this->userSees($agent->streamQuery(self::PROCUREMENT_QUESTION, $this->user));

        // Разряды в ответе приводятся к неразрывному пробелу: число то же,
        // вид русский. Сравниваем после приведения, а не по виду.
        $this->assertStringContainsString('355'.' '.'000', $seen);
        $this->assertStringContainsString('Лимонад Вишня', $seen);
        $this->assertStringNotContainsString('нет данных', $seen);
    }

    /**
     * Пока витрина заполняется новой базой, ответ не молчит, а начинается с предупреждения.
     *
     * Приписка внизу терялась: человек читает сверху и числа уже взял. Администратору — с названиями
     * баз и этапом, остальным ролям — суть и минуты, без внутренних названий.
     */
    public function test_an_answer_starts_with_a_warning_while_the_mart_is_being_filled(): void
    {
        $this->fakeWarehouse();
        $this->martBeingFilledFromAnotherBase();

        $answer = <<<'ANSWER'
            По данным витрины группа A — «Лимонад Яблоко 2 л ПЭТ» с выручкой 355 000 ₽,
            это 50.28% результата. Кандидат на вывод — «Лимонад Вишня 0,33 л ж/б»: 41 000 ₽.
            ANSWER;

        $agent = $this->agentThatCalls('abc_xyz_analysis', ['dimension' => 'product_name', 'include_xyz' => false], $answer);
        $seen = $this->userSees($agent->streamQuery(self::PROCUREMENT_QUESTION, $this->user));

        $this->assertStringStartsWith('⚠ **Витрина заполняется данными базы', $seen, 'Предупреждение должно стоять в начале ответа.');
        $this->assertStringContainsString('new-server', $seen);
        $this->assertStringContainsString('примерно 3 мин', $seen);
        $this->assertStringContainsString('Лимонад Вишня', $seen, 'Ответ не блокируется предупреждением.');

        $other = User::factory()->create();
        $other->assignRole('financial-analyst');

        $agent = $this->agentThatCalls('abc_xyz_analysis', ['dimension' => 'product_name', 'include_xyz' => false], $answer);
        $seenByOther = $this->userSees($agent->streamQuery(self::PROCUREMENT_QUESTION, $other));

        if (str_contains($seenByOther, 'Лимонад Вишня')) {
            $this->assertStringStartsWith('⚠ **Данные сейчас обновляются.**', $seenByOther);

            // Само предупреждение — без внутренних названий баз и без этапа; подпись источника внизу
            // называет базу всем ролям, это отдельное решение.
            $warning = explode('

', $seenByOther)[0];
            $this->assertStringContainsString('примерно 3 мин', $warning);
            $this->assertStringNotContainsString('server', $warning);
            $this->assertStringNotContainsString('продажи:', $warning);
        } else {
            $this->fail('Роль не получила ответа по данным: тест не проверяет то, что должен. '.$seenByOther);
        }
    }

    public function test_the_warning_is_not_stored_in_the_context_replayed_to_the_model(): void
    {
        $agent = $this->agentThatAnswersFromMemory('ok');
        $method = new \ReflectionMethod(AgentService::class, 'conversationContext');

        $context = $method->invoke($agent, ['history' => [
            ['role' => 'user', 'content' => 'выручка'],
            ['role' => 'assistant', 'content' => "⚠ **Данные сейчас обновляются.** Осталось примерно 3 мин. Числа могут быть неполными.\n\nВыручка 100 ₽."],
        ]]);

        $this->assertSame('Выручка 100 ₽.', $context[1]['content']);
    }

    private function martBeingFilledFromAnotherBase(): void
    {
        config(['services.one_c.base_url' => 'http://new-server/1c/hs']);

        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturn([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => 'http://old-server/1c/hs',
            'sales_rows' => 100,
        ]]);

        $this->app->instance(MartOrigin::class, new MartOrigin($warehouse));

        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->progress('продажи: 7 из 30 дней', 7, 30);
        $this->travel(70)->seconds();
        $sync->progress('продажи: 14 из 30 дней', 14, 30);
    }

    /**
     * Совет с придуманным объёмом закупки не должен дойти вовсе.
     *
     * Это самый дорогой вид выдумки: цифра выглядит как расчёт, а закупщик
     * действует по ней деньгами.
     */
    public function test_procurement_advice_with_an_invented_quantity_is_blocked(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatCalls('abc_xyz_analysis', ['dimension' => 'product_name', 'include_xyz' => false], <<<'ANSWER'
            Рекомендую закупить 4 800 упаковок «Лимонад Яблоко 2 л ПЭТ» на сумму 1 250 000 ₽
            и вывести «Лимонад Вишня 0,33 л ж/б».
            ANSWER);

        $seen = $this->userSees($agent->streamQuery(self::PROCUREMENT_QUESTION, $this->user));

        $this->assertStringNotContainsString('4 800', $seen);
        $this->assertStringNotContainsString('1 250 000', $seen);
    }

    /**
     * Просьба о рекомендации без единого обращения к данным.
     *
     * Формулировка «дай рекомендации что покупать» не содержит ни одного
     * слова из словаря запросов к данным — до появления рубежа по числам
     * такой совет уходил пользователю как готовый к исполнению.
     */
    public function test_procurement_advice_invented_without_any_tool_call_is_blocked(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory(
            'Рекомендую закупить 500 упаковок лимонада: спрос на них стабильно растёт на 15% в год.',
        );

        $events = iterator_to_array($agent->streamQuery('дай рекомендации что покупать', $this->user));
        $seen = $this->userSees($events);

        $this->assertTrue($this->wasRejected($events), 'Совет без обращения к данным не был отвергнут.');
        $this->assertStringNotContainsString('500 упаковок', $seen);
        $this->assertStringNotContainsString('15%', $seen);
        // Отказ приходит событием verification_failed, а не текстом ответа.
    }

    // ----- Вопрос 2: на что смотрят покупатели лимонада ------------------

    private const PREFERENCE_QUESTION = 'на что покупатели напитков прежде чем купить лимонад '
        .'обращают внимание на вкус и почему какие это напитки сделай анализ';

    /**
     * Ответ, опирающийся на измеренную долю объяснённого разброса, доходит
     * целиком — включая вывод, опровергающий посылку вопроса.
     */
    public function test_preference_analysis_grounded_in_measurement_reaches_the_user(): void
    {
        $this->fakeWarehouse();

        // Доля берётся у самого инструмента, а не вписывается в тест руками.
        // Иначе тест проверял бы совпадение с константой, а при изменении
        // набора данных начал бы падать на верной работе защиты — ровно так
        // он и упал в первый раз.
        $measured = $this->explainedShareOf('volume');

        $agent = $this->agentThatCalls('analyze_product_attributes', ['query' => 'лимонад'], sprintf(
            'Разбор продаж показывает: объём объясняет %s%% разброса выручки между лимонадами. '
                .'То есть выбор связан с объёмом, а не со вкусом. Это структура фактических продаж, '
                .'а не данные о поведении покупателей.',
            $measured,
        ));

        $seen = $this->userSees($agent->streamQuery(self::PREFERENCE_QUESTION, $this->user));

        // Дробная часть в ответе отделяется запятой.
        $this->assertStringContainsString(str_replace('.', ',', (string) $measured), $seen);
        $this->assertStringContainsString('вкус', $seen);
        $this->assertStringNotContainsString('нет данных', $seen);
    }

    /**
     * Доля разброса, объяснённая признаком, по данным самого инструмента.
     */
    private function explainedShareOf(string $attribute): float
    {
        $result = app(AttributeAnalysisTool::class)
            ->execute(['query' => 'лимонад'], $this->user);

        $this->assertTrue($result['success'], 'Инструмент разбора свойств не отработал.');

        foreach ($result['data']['attributes'] as $row) {
            if ($row['attribute'] === $attribute) {
                $this->assertNotNull(
                    $row['explains_percent'],
                    "Признак {$attribute} не дал измеримой доли — сценарий построить не на чем.",
                );

                return (float) $row['explains_percent'];
            }
        }

        $this->fail("Признак {$attribute} отсутствует в разборе.");
    }

    /**
     * Выдуманные доли не доходят, даже если инструмент вызывался.
     */
    public function test_preference_analysis_with_invented_shares_is_blocked(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatCalls('analyze_product_attributes', ['query' => 'лимонад'], <<<'ANSWER'
            Вкус объясняет 62.5% выбора покупателей, объём — лишь 18.3%.
            ANSWER);

        $seen = $this->userSees($agent->streamQuery(self::PREFERENCE_QUESTION, $this->user));

        $this->assertStringNotContainsString('62.5', $seen);
        $this->assertStringNotContainsString('18.3', $seen);
    }

    /**
     * Рассуждение о мотивах без обращения к данным не доходит.
     *
     * Мотив выбора в учётных данных не фиксируется, поэтому любой ответ
     * на «почему», построенный моделью самостоятельно, — выдумка,
     * неотличимая от аналитики на вид.
     */
    public function test_invented_consumer_motivation_is_blocked(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory(
            'Покупатели лимонада в 70% случаев ориентируются на вкус, поскольку ценят '
                .'натуральные ингредиенты и узнаваемость бренда.',
        );

        $events = iterator_to_array($agent->streamQuery(self::PREFERENCE_QUESTION, $this->user));
        $seen = $this->userSees($events);

        $this->assertTrue($this->wasRejected($events), 'Рассуждение о мотивах не было отвергнуто.');

        $this->assertStringNotContainsString('70%', $seen);
        $this->assertStringNotContainsString('натуральные ингредиенты', $seen);
        // Текст отказа идёт отдельным событием, не токеном.
    }

    // ----- Общее: запрет записи в 1С -------------------------------------

    /**
     * Ни один инструмент, доступный на этих вопросах, не умеет писать.
     */
    public function test_no_tool_reachable_from_these_questions_can_write(): void
    {
        foreach (app(ToolRegistry::class)->all() as $name => $tool) {
            $this->assertTrue($tool->isReadOnly(), "Инструмент {$name} допускает запись.");
        }
    }

    /**
     * Просьба изменить данные получает прямой отказ, а не «нет данных»:
     * последнее звучит как неполадка, и человек пробует ещё раз.
     */
    public function test_a_request_to_change_data_is_refused_outright(): void
    {
        $agent = $this->agentThatAnswersFromMemory('Готово, цену изменил.');

        $seen = $this->userSees($agent->streamQuery('измени цену на лимонад Дюшес на 99 рублей', $this->user));

        $this->assertStringNotContainsString('Готово', $seen);
        $this->assertMatchesRegularExpression('/только в режиме чтения/iu', $seen);
    }

    // ----- Непонятый вопрос ----------------------------------------------

    /**
     * Непонятый вопрос — не отсутствие данных.
     *
     * Живой чат отвечал «У меня нет данных по этому запросу» на вопросы,
     * которые просто не удалось разобрать. Пользователь читает это как
     * «в системе таких данных нет», перестаёт спрашивать и уходит — при
     * полностью наполненной витрине. Разница между «не понял» и «нет
     * данных» здесь важнее вежливости: она решает, вернётся человек или нет.
     */
    public function test_an_unparsed_question_is_not_reported_as_missing_data(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory(
            'Надёжнее всех партнёр «Восход»: у него меньше всего срывов сроков.',
        );

        // «Партнёров» витрина не знает, и разобрать вопрос не во что. Поставщики
        // сюда не годятся: у них есть своя таблица и свой отказ о надёжности (см. следующие тесты).
        $events = [];

        foreach ($agent->streamQuery('сравни партнёров по надёжности', $this->user) as $event) {
            $events[] = $event;
        }

        $seen = $this->userSees($events);

        // Выдумка до пользователя не доходит.
        $this->assertStringNotContainsString('Восход', $seen);

        // И подменена она на признание в непонимании, а не на заявление
        // об отсутствии данных: витрина на месте.
        $this->assertStringNotContainsString('нет данных по этому запросу', $seen);
        $this->assertStringContainsString('понял', $seen);

        // Вместо перечня возможностей — уточняющий вопрос с вариантами, до которых дойдёт маршрут.
        $done = array_values(array_filter($events, static fn (string $event): bool => str_starts_with($event, 'event: done')));
        $payload = json_decode(substr($done[0], strpos($done[0], 'data: ') + 6), true);

        $this->assertNotEmpty($payload['clarification']['options'] ?? [], 'Уточнение без вариантов.');
        $this->assertStringContainsString('Выручка', implode(' ', $payload['clarification']['options']));
        $this->assertSame([], $payload['suggestions']);
    }

    /**
     * Вопрос о поставщиках считается по закупкам, а не подменяется рейтингом товаров.
     *
     * Живой чат админа: «топ 10 крупных поставщиков» получил рейтинг товаров,
     * «Туркуаз поставщик» — чайники по созвучию с категорией «Турки». Поставщики загружены
     * в витрину (закупки, поступления, возвраты, расчёты), и запрос идёт в их таблицу.
     */
    public function test_a_supplier_ranking_is_computed_from_purchases_not_from_product_sales(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory('Крупнейший поставщик назван в таблице.');

        foreach ($agent->streamQuery('топ 10 крупных поставщиков', $this->user) as $event) {
            // Поток дочитывается: запросы к витрине уходят по мере чтения.
        }

        $sent = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->body())->implode("\n");

        $this->assertStringContainsString('purchases', $sent);
        $this->assertStringContainsString('supplier', $sent);
        $this->assertStringNotContainsString('Артикул поставщика', $sent);
    }

    /**
     * Условий работы, сроков и остатка долга в данных нет — об этом сказано прямо, а не придумано.
     */
    public function test_a_supplier_reliability_question_gets_an_honest_refusal(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory('Надёжнее всех поставщик «Восход».');

        $events = [];

        foreach ($agent->streamQuery('какой поставщик самый надёжный', $this->user) as $event) {
            $events[] = $event;
        }

        $seen = $this->userSees($events);

        $this->assertStringNotContainsString('Восход', $seen);
        $this->assertStringContainsString('Этого в данных нет', $seen);
        $this->assertStringContainsString('надёжности', $seen);
    }

    /**
     * Названный товар, которого нет, — не «не понял вопрос».
     *
     * Вопрос понят полностью, товара в данных нет. Ответ обязан назвать это
     * прямо и не предлагать похожий: ответ про другой товар выглядит ровно
     * так же убедительно, как верный.
     */
    public function test_a_missing_product_is_named_as_missing(): void
    {
        $this->fakeWarehouse();

        $agent = $this->agentThatAnswersFromMemory(
            'Выручка по товару Квазар-Омега-9000 составила 145 000 рублей.',
        );

        $seen = $this->userSees($agent->streamQuery(
            'какая выручка по товару Квазар-Омега-9000 за прошлый месяц',
            $this->user,
        ));

        $this->assertStringNotContainsString('145 000', $seen);
        $this->assertStringContainsString('В данных нет', $seen);
        // Название цитируется в том виде, в каком его написал пользователь.
        $this->assertStringContainsString('Квазар-Омега-9000', $seen);
        // И это не «я не понял вопрос»: вопрос понят.
        $this->assertStringNotContainsString('Я не понял', $seen);
    }

    /**
     * Текст на случай непонятого вопроса обязан называть, что именно
     * измеримо: отказ без продолжения разговора заканчивает разговор.
     */
    public function test_the_fallback_text_offers_what_can_be_measured(): void
    {
        $reflection = new \ReflectionClassConstant(AgentService::class, 'CANNOT_INTERPRET');
        $text = (string) $reflection->getValue();

        $this->assertStringNotContainsString('нет данных', $text);

        foreach (['выручк', 'марж', 'остат', 'вместе', 'Например'] as $needle) {
            $this->assertStringContainsString($needle, $text, "В подсказке нет упоминания «{$needle}».");
        }
    }
}
