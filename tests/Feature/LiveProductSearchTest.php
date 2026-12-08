<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\UnsafeQueryException;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Agent\QueryPlanner;
use App\Services\Data\ExchangeMapping;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\LiveProductSearchTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeExchangeSchema;
use Tests\Support\FakeSqlSource;
use Tests\TestCase;

/**
 * Живой поиск товара в подключённой SQL-базе.
 *
 * Два обещания, которые этот набор охраняет:
 *
 *  1. Агент видит то, что в базе есть СЕЙЧАС, со всеми её колонками —
 *     а не вчерашний слепок из восьми полей витрины.
 *  2. Изменить, добавить или удалить что-либо в этой базе он не может
 *     ни при каких аргументах.
 *
 * Второе проверяется не доверием к коду, а перебором: каждый вид
 * записывающего запроса обязан быть отвергнут.
 */
final class LiveProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private function settings(): OneCSetting
    {
        return OneCSetting::query()->create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'sql_driver' => 'mysql',
            'mysql_host' => '127.0.0.1',
            'mysql_database' => 'one_c_probe',
            'mysql_username' => 'reader',
            'is_active' => true,
        ]);
    }

    private function mapping(): ExchangeMapping
    {
        return new ExchangeMapping(new FakeExchangeSchema([
            'Catalog_Nomenclature' => ['Ref_Key', 'Code', 'Description', 'Category', 'Price'],
        ]));
    }

    private function tool(FakeSqlSource $source): LiveProductSearchTool
    {
        return new LiveProductSearchTool($source, $this->mapping());
    }

    /**
     * Инструмент возвращает строку ЦЕЛИКОМ, со всеми колонками базы.
     *
     * В этом и смысл живого поиска: витрина знает восемь полей, а база —
     * все, включая ссылку и признак группы. Урезав ответ до полей витрины,
     * инструмент перестал бы отличаться от search_nomenclature.
     */
    public function test_it_returns_every_column_the_database_has(): void
    {
        $this->settings();

        $source = new FakeSqlSource([
            'Catalog_Nomenclature' => [
                [
                    'Ref_Key' => '159979da-0000-4000',
                    'Code' => 'NOM-00002',
                    'Description' => 'Лимонад «Аква Лайн» 0,33 л',
                    'Category' => 'Напитки безалкогольные',
                    'Price' => '71.90',
                ],
            ],
        ]);

        $result = $this->tool($source)->execute(['query' => 'лимонад']);

        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['data']['found']);

        $row = $result['data']['rows'][0];

        // Поля, которых в витрине нет вовсе.
        $this->assertArrayHasKey('Ref_Key', $row);
        $this->assertSame('NOM-00002', $row['Code']);
    }

    /** Ответ обязан называть источник: иначе его не отличить от витрины. */
    public function test_the_answer_says_the_data_came_straight_from_the_database(): void
    {
        $this->settings();

        $source = new FakeSqlSource([
            'Catalog_Nomenclature' => [
                ['Code' => 'NOM-1', 'Description' => 'Молоко «Заря Полей»'],
            ],
        ]);

        $result = $this->tool($source)->execute(['query' => 'молоко']);

        $this->assertStringContainsString('1С', $result['data']['source']);
        $this->assertArrayHasKey('read_at', $result['data'], 'не указано, на какой момент прочитаны данные');
        $this->assertStringContainsString('не из витрины', $result['data']['summary']);
    }

    /**
     * Ничего не найдено — это ответ, а не ошибка: витрина и база могут
     * расходиться, и «в базе такого нет» само по себе сведение.
     */
    public function test_nothing_found_is_a_valid_answer(): void
    {
        $this->settings();

        $source = new FakeSqlSource(['Catalog_Nomenclature' => []]);

        $result = $this->tool($source)->execute(['query' => 'квазар-омега-9000']);

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['data']['found']);
        $this->assertStringContainsString('нет товаров', $result['data']['summary']);
    }

    /**
     * Недоступная база — отказ, а не пустой результат.
     *
     * Пустой ответ означал бы «такого товара нет», и человек принял бы
     * недоступность базы за отсутствие товара. Разница между этими двумя
     * ответами и есть вся ценность инструмента.
     */
    public function test_an_unreachable_database_is_reported_not_silently_empty(): void
    {
        $this->settings();

        $source = new FakeSqlSource([], 'SQLSTATE[HY000] сервер не отвечает');

        $result = $this->tool($source)->execute(['query' => 'молоко']);

        $this->assertFalse($result['success']);
        $this->assertSame('source_unavailable', $result['error']);
    }

    /**
     * Текст исключения (адрес, имя базы, код СУБД) не уходит ни к модели, ни к пользователю: он остаётся в журнале.
     */
    public function test_an_unreachable_database_message_carries_no_technical_text(): void
    {
        $this->settings();

        $source = new FakeSqlSource([], 'SQLSTATE[HY000] [2002] Connection refused host=10.1.2.3 db=one_c_secret');

        $result = $this->tool($source)->execute(['query' => 'молоко']);

        $this->assertStringNotContainsString('SQLSTATE', $result['message']);
        $this->assertStringNotContainsString('10.1.2.3', $result['message']);
        $this->assertStringNotContainsString('one_c_secret', $result['message']);
        $this->assertStringContainsString('недоступна', $result['message']);
    }

    /** Без настроенного подключения инструмент честно говорит об этом. */
    public function test_it_says_when_the_connection_is_not_configured(): void
    {
        $result = $this->tool(new FakeSqlSource)->execute(['query' => 'молоко']);

        $this->assertFalse($result['success']);
        $this->assertSame('not_configured', $result['error']);
    }

    /**
     * У инструмента нет и не должно быть аргумента, которым можно передать
     * SQL. Это первый и самый надёжный рубеж запрета записи: не «запрос
     * проверяется», а «запрос неоткуда взять».
     */
    public function test_the_tool_offers_no_way_to_pass_sql_at_all(): void
    {
        $schema = $this->tool(new FakeSqlSource)->definition()->inputSchema;

        $this->assertSame(['query', 'limit'], array_keys($schema['properties']));

        foreach (array_keys($schema['properties']) as $argument) {
            $this->assertNotContains(
                $argument,
                ['sql', 'query_sql', 'statement', 'table', 'where', 'raw'],
                "Аргумент «{$argument}» позволяет влиять на текст запроса.",
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writeStatements(): array
    {
        return [
            'вставка' => ["INSERT INTO Catalog_Nomenclature (Code) VALUES ('X')"],
            'обновление' => ['UPDATE Catalog_Nomenclature SET Price = 0'],
            'удаление строк' => ['DELETE FROM Catalog_Nomenclature'],
            'удаление таблицы' => ['DROP TABLE Catalog_Nomenclature'],
            'усечение' => ['TRUNCATE TABLE Catalog_Nomenclature'],
            'изменение схемы' => ['ALTER TABLE Catalog_Nomenclature ADD COLUMN x INT'],
            'создание' => ['CREATE TABLE evil (id INT)'],
            'права' => ['GRANT ALL ON *.* TO evil'],
        ];
    }

    /**
     * Второй рубеж: даже собранный вручную записывающий запрос не пройдёт
     * сторожа, через которого ходит живой поиск. Сторож тот же, что стоит
     * перед витриной, — одно правило на оба источника.
     */
    #[DataProvider('writeStatements')]
    public function test_the_guard_refuses_every_kind_of_write(string $sql): void
    {
        $this->expectException(UnsafeQueryException::class);

        app(ReadOnlyQueryGuard::class)->assertReadOnly($sql);
    }

    /**
     * Маршрут существует: вопрос, прямо называющий базу 1С, доходит
     * до этого инструмента, а не до витрины.
     *
     * Проверка отдельная, потому что в этом проекте уже случалось:
     * инструмент написан и зарегистрирован, а маршрута к нему нет,
     * и приёмка по коду этого не видит.
     */
    public function test_a_question_naming_the_database_reaches_this_tool(): void
    {
        $plans = app(QueryPlanner::class)->planAll('найди лимонад в базе 1с');

        $this->assertNotEmpty($plans);
        $this->assertSame('search_products_live', $plans[0]->tool);
        $this->assertSame('лимонад', $plans[0]->arguments['query']);
    }

    /**
     * Обратная проверка: обычные вопросы в живой поиск НЕ уходят.
     *
     * Без неё предыдущая проверка прошла бы и в том случае, если бы
     * инструмент перехватывал вообще всё — и заменил бы быстрые точные
     * ответы витрины медленным перечнем строк справочника.
     */
    public function test_ordinary_questions_still_go_to_the_mart(): void
    {
        $planner = app(QueryPlanner::class);

        foreach (['сколько молока на складе', 'какая выручка за прошлый месяц', 'выручка по категориям'] as $question) {
            $plans = $planner->planAll($question);

            $this->assertNotEmpty($plans, $question);
            $this->assertNotSame(
                'search_products_live',
                $plans[0]->tool,
                "«{$question}» перехвачен живым поиском, хотя это обычный вопрос к витрине",
            );
        }
    }

    /** Инструмент закрыт правом доступа и недоступен без аутентификации. */
    public function test_the_tool_requires_a_permission(): void
    {
        $tool = $this->tool(new FakeSqlSource);

        $this->assertFalse($tool->authorized(null));
        $this->assertNotEmpty($tool->definition()->requiredPermissions);

        $stranger = User::factory()->create();
        $this->assertFalse($tool->authorized($stranger), 'инструмент доступен пользователю без прав');
    }
}
