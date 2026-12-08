<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Services\Data\ReadOnlyQueryGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Подключённая база 1С бывает MySQL, PostgreSQL и MS SQL. Сторож писался под ClickHouse
 * и пропускал «читающие» по виду запросы, которые читают не данные, а файлы, блокировки
 * и служебные схемы СУБД. Первая линия — права учётной записи; сторож не должен её заменять.
 */
class ReadOnlyGuardForSqlSourcesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'read a file (mysql)' => ["SELECT LOAD_FILE('/etc/passwd')"],
            'burn cpu (mysql)' => ["SELECT BENCHMARK(100000000, MD5('a'))"],
            'sleep (mysql)' => ['SELECT SLEEP(10)'],
            'advisory lock (mysql)' => ["SELECT GET_LOCK('x', 60)"],
            'password hashes (mysql.user)' => ['SELECT user, authentication_string FROM mysql.user'],
            'quoted system schema' => ['SELECT * FROM `mysql`.`user`'],
            'union to system schema' => ['SELECT Code FROM Catalog_Nomenclature UNION SELECT user FROM mysql.user'],
            'performance_schema' => ['SELECT * FROM performance_schema.threads'],
            'sys schema' => ['SELECT * FROM sys.session'],
            'who am i' => ['SELECT current_user()'],
            'which database' => ['SELECT database()'],
            'file read (pgsql)' => ["SELECT pg_read_file('/etc/passwd')"],
            'sleep (pgsql)' => ['SELECT pg_sleep(30)'],
            'row generator (pgsql)' => ['SELECT * FROM generate_series(1, 1000000000)'],
            'shell (mssql)' => ["EXEC xp_cmdshell 'dir'"],
            'openrowset (mssql)' => ["SELECT * FROM OPENROWSET('SQLNCLI', 'x', 'select 1')"],
            'row lock' => ['SELECT * FROM Catalog_Nomenclature FOR UPDATE'],
            'share lock' => ['SELECT * FROM Catalog_Nomenclature LOCK IN SHARE MODE'],
            'stacked statement' => ['SELECT 1; DROP TABLE Catalog_Nomenclature'],
            'dump to file' => ["SELECT * FROM Catalog_Nomenclature INTO OUTFILE '/tmp/x'"],
        ];
    }

    #[DataProvider('refused')]
    public function test_it_refuses_non_data_reads(string $sql): void
    {
        $this->assertFalse((new ReadOnlyQueryGuard)->isReadOnly($sql), $sql);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowed(): array
    {
        return [
            'plain read' => ['SELECT Code, Description FROM Catalog_Nomenclature WHERE Code = \'MILK-00001\''],
            'aggregate' => ['SELECT Warehouse, SUM(Amount) AS revenue FROM Document_SalesLines GROUP BY Warehouse ORDER BY revenue DESC LIMIT 10'],
            'text containing a keyword' => ['SELECT * FROM Catalog_Nomenclature WHERE Description = \'DROP TABLE и mysql.user\''],
            'a column named like a function' => ['SELECT Description AS user_name FROM Catalog_Nomenclature'],
            'escaped quote in value' => ['SELECT * FROM Catalog_Stores WHERE Description = \'Магазин О\'\'Брайен\''],
            'cte' => ['WITH s AS (SELECT Code FROM Catalog_Nomenclature) SELECT count(*) FROM s'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_it_still_lets_ordinary_analytics_through(string $sql): void
    {
        $this->assertTrue((new ReadOnlyQueryGuard)->isReadOnly($sql), $sql);
    }
}
