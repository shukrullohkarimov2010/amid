<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Exceptions\UnsafeQueryException;
use App\Services\Data\ReadOnlyQueryGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Второй рубеж защиты от записи. Проверяем и то, что запрещённое
 * отклоняется, и то, что разрешённое проходит: сторож, блокирующий
 * обычные аналитические запросы, был бы отключён при первой же жалобе.
 */
class ReadOnlyQueryGuardTest extends TestCase
{
    private ReadOnlyQueryGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = new ReadOnlyQueryGuard;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writeQueries(): array
    {
        return [
            'insert' => ['INSERT INTO analytics.sales VALUES (1)'],
            'update' => ['UPDATE analytics.sales SET revenue = 0 WHERE 1'],
            'delete' => ['DELETE FROM analytics.sales WHERE 1'],
            'alter delete' => ['ALTER TABLE analytics.sales DELETE WHERE 1'],
            'drop' => ['DROP TABLE analytics.sales'],
            'truncate' => ['TRUNCATE TABLE analytics.sales'],
            'create' => ['CREATE TABLE analytics.evil (a String) ENGINE = Memory'],
            'rename' => ['RENAME TABLE analytics.sales TO analytics.gone'],
            'grant' => ['GRANT ALL ON *.* TO agent'],
            'system command' => ['SYSTEM RELOAD CONFIG'],
        ];
    }

    #[DataProvider('writeQueries')]
    public function test_it_rejects_any_write_operation(string $sql): void
    {
        $this->expectException(UnsafeQueryException::class);

        $this->guard->assertReadOnly($sql);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dangerousReadQueries(): array
    {
        return [
            'second statement' => ['SELECT 1; DROP TABLE analytics.sales'],
            'url table function' => ["SELECT * FROM url('http://attacker.example/x', JSON)"],
            'file table function' => ["SELECT * FROM file('/etc/passwd')"],
            'remote table function' => ["SELECT * FROM remote('other-host', system.users)"],
            'system schema' => ['SELECT * FROM system.users'],
            'information schema' => ['SELECT * FROM information_schema.tables'],
            'into outfile' => ["SELECT * FROM analytics.sales INTO OUTFILE '/tmp/dump.csv'"],
            'line comment' => ['SELECT 1 -- ничего не значащий хвост'],
            'block comment' => ['SELECT /* прячем */ 1'],
            'format override' => ['SELECT 1 FORMAT CSV'],
            'settings override' => ['SELECT 1 SETTINGS readonly = 0'],
            'unterminated literal' => ["SELECT * FROM analytics.sales WHERE category = 'сломано"],
            // Имя в кавычках — идентификатор, а не строка: раньше маскировка делала
            // из «`system`.users» безобидное «@.users», и защита не срабатывала.
            'system schema in backticks' => ['SELECT * FROM `system`.users'],
            'system schema in double quotes' => ['SELECT * FROM "system".users'],
            'table function in backticks' => ["SELECT * FROM `mysql`('h', 'd', 't', 'u', 'p')"],
            'table function with a space' => ["SELECT * FROM mysql ('h', 'd', 't', 'u', 'p')"],
            'row generator' => ['SELECT * FROM numbers(1000000000000)'],
            'random generator' => ["SELECT * FROM generateRandom('a UInt64') LIMIT 100000000000"],
            'sleep' => ['SELECT sleep(3)'],
            'server details' => ['SELECT hostName(), currentUser(), version()'],
            'subquery table function' => ['SELECT * FROM view(SELECT 1)'],
        ];
    }

    #[DataProvider('dangerousReadQueries')]
    public function test_it_rejects_dangerous_read_constructs(string $sql): void
    {
        $this->expectException(UnsafeQueryException::class);

        $this->guard->assertReadOnly($sql);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function legitimateQueries(): array
    {
        return [
            'simple select' => ['SELECT 1'],
            'aggregate' => ['SELECT sum(revenue) AS m_revenue FROM analytics.sales WHERE date >= \'2026-01-01\''],
            'with clause' => ['WITH base AS (SELECT 1 AS x) SELECT x FROM base'],
            'describe' => ['DESCRIBE TABLE analytics.sales'],
            'join' => [
                'SELECT a.sku FROM (SELECT sku FROM analytics.stock) AS a '
                    .'LEFT JOIN (SELECT sku FROM analytics.sales) AS b USING (sku)',
            ],
            'trailing semicolon' => ['SELECT 1;'],
            // Столбец с именем-ключевым словом берут в обратные кавычки — так
            // и пишет справочник магазинов: слово format стоит в списке запрещённых.
            'quoted column named like a keyword' => ['SELECT code, `format` FROM analytics.stores'],
            'quoted analytics schema' => ['SELECT `sku` FROM `analytics`.`sales` LIMIT 1'],
        ];
    }

    #[DataProvider('legitimateQueries')]
    public function test_it_allows_legitimate_read_queries(string $sql): void
    {
        $this->assertTrue($this->guard->isReadOnly($sql));
    }

    /**
     * Ключевое свойство: ключевые слова внутри строковых литералов —
     * это данные. Товар с названием «Набор DROP» обязан проходить,
     * иначе проверку отключат ради работоспособности.
     */
    public function test_it_allows_forbidden_keywords_inside_string_literals(): void
    {
        $sql = "SELECT sum(revenue) FROM analytics.sales WHERE product_name = 'Набор DROP TABLE ; DELETE'";

        $this->assertTrue($this->guard->isReadOnly($sql));
    }

    public function test_it_allows_escaped_quotes_inside_literals(): void
    {
        $sql = "SELECT 1 FROM analytics.sales WHERE product_name = 'шам\\'пунь'";

        $this->assertTrue($this->guard->isReadOnly($sql));
    }

    /**
     * Регрессия: последовательности, похожие на комментарии, встречаются
     * в реальных названиях товаров и категорий. Проверка комментариев
     * обязана работать после маскирования литералов, иначе обычный отчёт
     * по такой категории падает — и защиту отключают.
     *
     * @return array<string, array{string}>
     */
    public static function literalsThatLookLikeComments(): array
    {
        return [
            'двойной дефис' => ["SELECT 1 FROM analytics.sales WHERE category = 'Скидка -- финал'"],
            'решётка' => ["SELECT 1 FROM analytics.sales WHERE sku = 'ART#123'"],
            'слэш-звёздочка' => ["SELECT 1 FROM analytics.sales WHERE product_name = 'Клей 3/*'"],
            'точка с запятой' => ["SELECT 1 FROM analytics.sales WHERE category = 'Химия; бытовая'"],
        ];
    }

    #[DataProvider('literalsThatLookLikeComments')]
    public function test_it_allows_comment_like_sequences_inside_literals(string $sql): void
    {
        $this->assertTrue($this->guard->isReadOnly($sql));
    }

    public function test_it_strips_the_trailing_semicolon(): void
    {
        $this->assertSame('SELECT 1', $this->guard->assertReadOnly('SELECT 1;  '));
    }

    public function test_it_rejects_an_empty_query(): void
    {
        $this->expectException(UnsafeQueryException::class);

        $this->guard->assertReadOnly('   ');
    }

    public function test_it_rejects_an_oversized_query(): void
    {
        $this->expectException(UnsafeQueryException::class);

        $this->guard->assertReadOnly('SELECT '.str_repeat('1, ', 10000).'1');
    }
}
