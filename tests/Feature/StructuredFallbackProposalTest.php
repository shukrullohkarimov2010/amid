<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Agent\StructuredQueryFallback;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Closure;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Запасной путь «структурный запрос»: модель предлагает, код проверяет.
 *
 * Здесь проверяется только предложение — что из него принимается, а что нет. Исполнение и ответ — в
 * `StructuredFallbackFlowTest`.
 */
final class StructuredFallbackProposalTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'покажи оборот по сметане в разрезе категорий';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        // Окна периодов подгоняются под загруженные данные: тест не должен обращаться к настоящей витрине.
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 503)]);
        Carbon::setTestNow('2026-12-04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Модель, которая отвечает заготовленной строкой и запоминает, что ей показали.
     */
    private function model(string|Closure $reply): object
    {
        return new class($reply) implements LLMDriver
        {
            public int $calls = 0;

            /** @var list<array{role: string, content: string}> */
            public array $messages = [];

            public function __construct(private readonly string|Closure $reply) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->calls++;
                $this->messages = $messages;

                if ($this->reply instanceof Closure) {
                    return ($this->reply)();
                }

                return new LLMResponse(content: $this->reply);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                return [];
            }
        };
    }

    /**
     * @param  array<string, list<string>>  $known  вид => названия, которые «нашлись в данных»
     */
    private function fallback(LLMDriver $llm, array $known = ['product' => ['сметан'], 'category' => ['Молочные продукты'], 'warehouse' => ['Гипермаркет Север']]): StructuredQueryFallback
    {
        return new StructuredQueryFallback(
            $llm,
            new AnalyticsSchema,
            new PeriodResolver,
            static fn (string $kind, string $phrase, string $table): array => $known[$kind] ?? [],
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function proposal(array $overrides = []): string
    {
        return (string) json_encode($overrides + [
            'understood' => true,
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'period' => null,
            'filters' => [['column' => 'product_name', 'value' => 'сметане', 'exclude' => false]],
            'order_by' => null,
            'order_direction' => null,
            'limit' => null,
        ], JSON_UNESCAPED_UNICODE);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_a_valid_proposal_becomes_the_arguments_of_the_ready_tool(): void
    {
        $llm = $this->model($this->proposal());

        $result = $this->fallback($llm)->propose(self::QUESTION, $this->admin());

        $this->assertSame(1, $llm->calls, 'модель вызывается ровно один раз');
        $this->assertSame([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['category'],
            'filters' => [['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'сметан']],
        ], $result['arguments']);
        $this->assertContains('показатель: «Выручка»', $result['summary']);
        $this->assertContains('отбор: товар «сметане»', $result['summary']);
    }

    public function test_the_model_sees_the_catalog_and_the_question_but_no_customers(): void
    {
        $llm = $this->model($this->proposal());

        $this->fallback($llm)->propose(self::QUESTION, $this->admin());

        $system = $llm->messages[0]['content'];

        $this->assertSame('system', $llm->messages[0]['role']);
        $this->assertStringContainsString('revenue (Выручка)', $system);
        $this->assertStringContainsString('category (Категория)', $system);
        $this->assertStringNotContainsString('customer_name', $system);
        $this->assertSame(['user'], [$llm->messages[1]['role']]);
        $this->assertSame(self::QUESTION, $llm->messages[1]['content']);
        $this->assertCount(2, $llm->messages, 'ни истории, ни данных модели не отправляется');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedProposals(): array
    {
        $base = [
            'understood' => true, 'table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['category'], 'period' => null,
            'filters' => [], 'order_by' => null, 'order_direction' => null, 'limit' => null,
        ];

        return [
            'показателя нет в схеме' => [json_encode(['measures' => ['net_profit']] + $base)],
            'таблицы нет в схеме' => [json_encode(['table' => 'secret_table'] + $base)],
            'таблица не из показанных' => [json_encode(['table' => 'ledger'] + $base)],
            'разреза нет в схеме' => [json_encode(['dimensions' => ['password']] + $base)],
            'имена покупателей как разрез' => [json_encode(['table' => 'orders', 'measures' => ['orders_count'], 'dimensions' => ['customer_name']] + $base)],
            'SQL вместо структуры' => [json_encode(['sql' => 'SELECT * FROM sales'] + $base)],
            'лишний ключ с кодом' => [json_encode(['code' => 'system("ls")'] + $base)],
            'идентификатор с SQL' => [json_encode(['measures' => ['revenue; DROP TABLE sales']] + $base)],
            'вопрос не понят моделью' => [json_encode(['understood' => false])],
            'не JSON' => ['Я думаю, что вам нужна выручка.'],
            'показателей нет' => [json_encode(['measures' => []] + $base)],
            'слишком много разрезов' => [json_encode(['dimensions' => ['category', 'warehouse', 'month']] + $base)],
            'название товара, которого нет в вопросе' => [json_encode(['filters' => [['column' => 'product_name', 'value' => 'творог', 'exclude' => false]]] + $base)],
            'колонка отбора вне разрешённых' => [json_encode(['filters' => [['column' => 'document_id', 'value' => 'оборот', 'exclude' => false]]] + $base)],
            'лишний ключ в отборе' => [json_encode(['filters' => [['column' => 'product_name', 'value' => 'сметане', 'exclude' => false, 'raw' => '1=1']]] + $base)],
            'число строк, которого нет в вопросе' => [json_encode(['limit' => 10] + $base)],
            'порядок «по возрастанию» без слов вопроса' => [json_encode(['order_direction' => 'asc'] + $base)],
            'период, которого вопрос не называет' => [json_encode(['period' => 'last_month'] + $base)],
            'даты, которых нет в вопросе' => [json_encode(['period' => ['from' => '2026-01-01', 'to' => '2026-01-31']] + $base)],
        ];
    }

    #[DataProvider('rejectedProposals')]
    public function test_a_proposal_that_fails_any_check_is_rejected(string $reply): void
    {
        $llm = $this->model($reply);

        $this->assertNull($this->fallback($llm)->propose(self::QUESTION, $this->admin()));
        $this->assertSame(1, $llm->calls);
    }

    public function test_a_name_that_is_not_in_the_data_rejects_the_proposal(): void
    {
        $llm = $this->model($this->proposal());

        $this->assertNull($this->fallback($llm, known: [])->propose(self::QUESTION, $this->admin()));
    }

    public function test_categories_and_stores_come_back_in_the_spelling_of_the_data(): void
    {
        $llm = $this->model($this->proposal(['filters' => [
            ['column' => 'category', 'value' => 'молочные продукты', 'exclude' => false],
            ['column' => 'warehouse', 'value' => 'север', 'exclude' => true],
        ]]));

        $result = $this->fallback($llm)->propose('оборот по сметане в категории молочные продукты кроме магазина север', $this->admin());

        $this->assertSame([
            ['column' => 'category', 'operator' => 'eq', 'value' => 'Молочные продукты'],
            ['column' => 'warehouse', 'operator' => 'ne', 'value' => 'Гипермаркет Север'],
        ], $result['arguments']['filters']);
    }

    public function test_a_named_month_is_resolved_by_the_period_resolver_not_by_the_model(): void
    {
        $llm = $this->model($this->proposal(['filters' => [], 'period' => ['from' => '2026-01-01', 'to' => '2026-01-31']]));

        $result = $this->fallback($llm)->propose('покажи оборот по категориям за октябрь 2026', $this->admin());

        $this->assertSame('2026-10-01', $result['arguments']['period_start']);
        $this->assertSame('2026-10-31', $result['arguments']['period_end']);
        $this->assertArrayNotHasKey('period', $result['arguments']);
    }

    public function test_a_relative_period_is_accepted_only_when_the_question_names_it(): void
    {
        $named = $this->fallback($this->model($this->proposal(['filters' => [], 'period' => 'last_month'])))
            ->propose('покажи оборот по категориям за прошлый месяц', $this->admin());

        $this->assertSame('last_month', $named['arguments']['period']);

        $unnamed = $this->fallback($this->model($this->proposal(['filters' => [], 'period' => 'last_year'])))
            ->propose('покажи оборот по категориям за прошлый месяц', $this->admin());

        $this->assertNull($unnamed);
    }

    public function test_the_size_and_the_direction_are_accepted_when_the_question_names_them(): void
    {
        $llm = $this->model($this->proposal(['filters' => [], 'order_by' => 'revenue', 'order_direction' => 'asc', 'limit' => 5]));

        $result = $this->fallback($llm)->propose('покажи 5 категорий с наименьшим оборотом', $this->admin());

        $this->assertSame(5, $result['arguments']['limit']);
        $this->assertSame('asc', $result['arguments']['order_direction']);
        $this->assertSame('revenue', $result['arguments']['order_by']);
    }

    public function test_a_compared_pair_of_periods_is_left_to_the_rules(): void
    {
        $llm = $this->model($this->proposal(['filters' => []]));

        $this->assertNull($this->fallback($llm)->propose('покажи оборот по категориям за октябрь 2026 и ноябрь 2026', $this->admin()));
    }

    public function test_an_unavailable_model_gives_nothing_and_is_not_retried(): void
    {
        $unavailable = $this->model(static fn (): LLMResponse => new LLMResponse(content: '', finishReason: FinishReason::Error));
        $throwing = $this->model(static function (): LLMResponse {
            throw LlmConnectionException::embeddingFailed('нет связи');
        });

        $this->assertNull($this->fallback($unavailable)->propose(self::QUESTION, $this->admin()));
        $this->assertNull($this->fallback($throwing)->propose(self::QUESTION, $this->admin()));
        $this->assertSame(1, $unavailable->calls);
        $this->assertSame(1, $throwing->calls);
    }

    public function test_a_question_that_is_too_short_does_not_reach_the_model(): void
    {
        $llm = $this->model($this->proposal());

        $this->assertNull($this->fallback($llm)->propose('что?', $this->admin()));
        $this->assertSame(0, $llm->calls);
    }

    public function test_tables_without_a_category_column_are_not_shown_to_a_role_limited_by_categories(): void
    {
        $admin = $this->model($this->proposal());
        $this->fallback($admin)->propose('покажи кассовые смены и оборот по категориям', $this->admin());

        $this->assertStringContainsString('cash_shifts', $admin->messages[0]['content']);

        $manager = User::factory()->create();
        $manager->assignRole('category-manager');
        UserCategory::factory()->create(['user_id' => $manager->id, 'category' => 'Молочные продукты']);

        $limited = $this->model($this->proposal());
        $this->fallback($limited)->propose('покажи кассовые смены и оборот по категориям', $manager);

        $this->assertStringNotContainsString('cash_shifts', $limited->messages[0]['content']);
        $this->assertStringContainsString('revenue (Выручка)', $limited->messages[0]['content']);
    }

    public function test_a_role_without_pinned_categories_gets_no_model_call_at_all(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole('category-manager');

        $llm = $this->model($this->proposal());

        $this->assertNull($this->fallback($llm)->propose(self::QUESTION, $manager));
        $this->assertSame(0, $llm->calls);
    }
}
