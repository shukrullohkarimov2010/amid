<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PDO;
use Tests\Support\PartitionResetHost;
use Tests\TestCase;

/**
 * Повторный прогон выгрузки из MySQL не должен удваивать продажи.
 *
 * Выгрузка из 1С (EtlOneCToClickHouse) уже один раз наступала на эти
 * грабли: продажи просто дописывались, второй прогон за тот же период
 * удваивал выручку, и заметить это было нечем — числа честно приходили
 * из источника. Выгрузка из обменной базы MySQL (EtlMysqlToClickHouse)
 * написана отдельно и повторила ту же ошибку заново. Этот тест проверяет
 * ровно тот сценарий, который раньше ломался: два прогона подряд за один
 * период обязаны дать одну и ту же сумму, а не удвоенную.
 *
 * Выгрузка идёт во ВРЕМЕННУЮ базу ClickHouse, созданную для этого теста и удаляемую после него. Прежде тест писал
 * строки за 2099 год прямо в настоящую витрину и убирал их потом: пока он шёл, соседний тест и даже чат видели
 * «продажи будущего», а последняя дата данных становилась 2099-08-01 (параллельный прогон падал на «периоде в 27 335
 * дней»). Настоящая витрина теперь не затрагивается вовсе.
 *
 * Тест пропускается, когда обменная база MySQL (one_c_probe) или витрина
 * ClickHouse недоступны — по тому же принципу, что и
 * ToolsWorkAgainstLiveWarehouseTest: набор обязан оставаться зелёным
 * на машине без этих служб, а пропуск виден в отчёте честно, а не молчит.
 */
final class EtlMysqlToClickHouseNoDuplicationTest extends TestCase
{
    use RefreshDatabase;

    private const DATE_FROM = '2099-08-01';

    private const DATE_TO = '2099-08-02';

    private const TABLE = 'Document_SalesLines';

    private const REVENUE_DAY_1 = 100.50;

    private const REVENUE_DAY_2 = 200.25;

    private ?PDO $exchange = null;

    /** Временная база ClickHouse этого теста. */
    private string $database = '';

    private string $realDatabase = '';

    /** Момент начала теста — граница для зачистки записей о выгрузках. */
    private string $startedAt = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->startedAt = now()->format('Y-m-d H:i:s');

        if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
            $this->markTestSkipped('Витрина ClickHouse не поднята — проверять нечем.');
        }

        $this->isolateWarehouse();

        try {
            $this->exchange = $this->connectToExchangeDatabase();
        } catch (\Throwable $exception) {
            $this->markTestSkipped(
                'Обменная база MySQL (one_c_probe) недоступна: '.$exception->getMessage(),
            );
        }

        // Зачистка перед тестом — на случай, если прошлый прогон упал
        // и не добрался до своей собственной зачистки.
        $this->cleanUp();

        $this->seedExchangeTable();
        $this->seedOneCSetting();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->dropIsolatedWarehouse();

        parent::tearDown();
    }

    /**
     * Создать временную базу и направить на неё приложение: и выгрузка, и проверка суммы читают её, а не витрину.
     */
    private function isolateWarehouse(): void
    {
        $this->realDatabase = (string) config('services.clickhouse.database', 'analytics');
        $this->database = 'analytics_etl_test_'.bin2hex(random_bytes(4));

        app(ClickHouseService::class)->command('CREATE DATABASE '.$this->database);

        config(['services.clickhouse.database' => $this->database]);
        $this->app->forgetInstance(ClickHouseService::class);

        app(ClickHouseService::class)->ensureTables();
    }

    private function dropIsolatedWarehouse(): void
    {
        if ($this->database === '') {
            return;
        }

        config(['services.clickhouse.database' => $this->realDatabase]);
        $this->app->forgetInstance(ClickHouseService::class);

        app(ClickHouseService::class)->command('DROP DATABASE IF EXISTS '.$this->database);
        $this->database = '';
    }

    public function test_running_the_etl_twice_does_not_double_the_revenue(): void
    {
        $expectedRevenue = self::REVENUE_DAY_1 + self::REVENUE_DAY_2;

        $exitCode = Artisan::call('etl:mysql-to-clickhouse', [
            '--only' => 'sales',
            '--date-from' => self::DATE_FROM,
            '--date-to' => self::DATE_TO,
        ]);

        $this->assertSame(0, $exitCode, "Первый прогон выгрузки завершился ошибкой:\n".Artisan::output());

        [$revenue, $rows] = $this->clickHouseTotals();

        $this->assertEqualsWithDelta(
            $expectedRevenue,
            $revenue,
            0.001,
            'после первого прогона сумма выручки не сошлась с заведёнными строками — дальше сравнивать не с чем',
        );
        $this->assertSame(2, $rows, 'после первого прогона число строк не совпало с заведёнными');

        // Второй прогон за тот же период — сценарий, который раньше
        // удваивал выручку: без сброса партиций вторая вставка ложится
        // поверх первой, а не заменяет её.
        $exitCode = Artisan::call('etl:mysql-to-clickhouse', [
            '--only' => 'sales',
            '--date-from' => self::DATE_FROM,
            '--date-to' => self::DATE_TO,
        ]);

        $this->assertSame(0, $exitCode, "Второй прогон выгрузки завершился ошибкой:\n".Artisan::output());

        [$revenue, $rows] = $this->clickHouseTotals();

        $this->assertEqualsWithDelta(
            $expectedRevenue,
            $revenue,
            0.001,
            'второй прогон за тот же период изменил сумму выручки — партиции не были сброшены перед повторной вставкой',
        );
        $this->assertSame(
            2,
            $rows,
            'второй прогон за тот же период изменил число строк — партиции не были сброшены перед повторной вставкой',
        );
    }

    /**
     * @return array{0: float, 1: int}
     */
    private function clickHouseTotals(): array
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        $rows = app(ClickHouseService::class)->query(sprintf(
            "SELECT sum(revenue) AS rev, count() AS n FROM %s.sales WHERE date BETWEEN '%s' AND '%s'",
            $database,
            self::DATE_FROM,
            self::DATE_TO,
        ));

        return [(float) ($rows[0]['rev'] ?? 0.0), (int) ($rows[0]['n'] ?? 0)];
    }

    private function connectToExchangeDatabase(): PDO
    {
        $host = (string) config('database.connections.mysql.host');
        $port = (int) config('database.connections.mysql.port');
        $username = (string) config('database.connections.mysql.username');
        $password = (string) config('database.connections.mysql.password');

        return new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=one_c_probe;charset=utf8mb4', $host, $port),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
        );
    }

    /**
     * Завести обменную таблицу продаж с двумя строками на два разных дня.
     *
     * Схема и имена колонок — ровно те, что описаны умолчаниями
     * в config/one-c-exchange.php: тест проверяет команду в том виде,
     * в каком её настраивает человек по документации, а не подогнанную
     * под тест схему.
     */
    private function seedExchangeTable(): void
    {
        $this->exchange->exec(sprintf(
            'CREATE TABLE `%s` ('
                .'Period DATE NOT NULL, '
                .'Code VARCHAR(32) NOT NULL, '
                .'Description VARCHAR(255) NOT NULL, '
                .'Category VARCHAR(128) NOT NULL, '
                .'Warehouse VARCHAR(128) NOT NULL, '
                .'Document_Number VARCHAR(64) NOT NULL, '
                .'Quantity DECIMAL(12,3) NOT NULL, '
                .'Amount DECIMAL(12,2) NOT NULL, '
                .'Cost DECIMAL(12,2) NOT NULL'
                .')',
            self::TABLE,
        ));

        $insert = $this->exchange->prepare(sprintf(
            'INSERT INTO `%s` '
                .'(Period, Code, Description, Category, Warehouse, Document_Number, Quantity, Amount, Cost) '
                .'VALUES (:period, :code, :description, :category, :warehouse, :document, :quantity, :amount, :cost)',
            self::TABLE,
        ));

        $insert->execute([
            'period' => self::DATE_FROM,
            'code' => 'TEST-NO-DUP-1',
            'description' => 'Тестовая строка для проверки сброса партиций',
            'category' => 'Тест',
            'warehouse' => 'Тестовый склад',
            'document' => 'TEST-DOC-1',
            'quantity' => 1,
            'amount' => self::REVENUE_DAY_1,
            'cost' => 60.00,
        ]);

        $insert->execute([
            'period' => self::DATE_TO,
            'code' => 'TEST-NO-DUP-2',
            'description' => 'Тестовая строка для проверки сброса партиций',
            'category' => 'Тест',
            'warehouse' => 'Тестовый склад',
            'document' => 'TEST-DOC-2',
            'quantity' => 2,
            'amount' => self::REVENUE_DAY_2,
            'cost' => 120.00,
        ]);
    }

    private function seedOneCSetting(): void
    {
        OneCSetting::create([
            'base_url' => 'http://localhost/1c/hs',
            'test_method' => 'GET',
            'verify_ssl' => true,
            'mysql_host' => (string) config('database.connections.mysql.host'),
            'mysql_port' => (int) config('database.connections.mysql.port'),
            'mysql_database' => 'one_c_probe',
            'mysql_username' => (string) config('database.connections.mysql.username'),
            'mysql_password' => (string) config('database.connections.mysql.password'),
            'is_active' => true,
        ]);
    }

    /**
     * Убрать тестовую таблицу из обменной базы и тестовые партиции
     * из ClickHouse — до теста (если прошлый прогон упал) и после.
     *
     * Сброс партиций делает трейт ResetsSalesPartitions — тот же код,
     * который проверяет сама выгрузка: если он не может убедиться,
     * что строк не осталось, он бросает исключение, и это здесь уместно —
     * тест обязан громко сказать, если не смог убрать за собой тестовые
     * данные из общей витрины, а не промолчать.
     */
    private function cleanUp(): void
    {
        if ($this->exchange !== null) {
            $this->exchange->exec(sprintf('DROP TABLE IF EXISTS `%s`', self::TABLE));
        }

        if (app(ClickHouseHealthCheck::class)->isAvailable()) {
            $host = new PartitionResetHost(app(ClickHouseService::class));
            $host->reset(
                new \DateTimeImmutable(self::DATE_FROM),
                new \DateTimeImmutable(self::DATE_TO),
            );

            $this->removeOriginRecords();
        }
    }

    /**
     * Убрать записи «витрина наполнена из …», оставленные выгрузками теста.
     *
     * Выгрузка пишет их в общую etl_runs, а агент берёт из неё последнюю:
     * запись о песочнице one_c_probe становилась «источником» настоящих
     * ответов, и под каждым числом появлялась ложная сноска о том, из какой
     * 1С оно выгружено. Удаляются только записи этого теста — по времени
     * начала и по адресу песочницы.
     */
    private function removeOriginRecords(): void
    {
        if ($this->startedAt === '') {
            return;
        }

        app(ClickHouseService::class)->command(sprintf(
            "ALTER TABLE %s.etl_runs DELETE WHERE finished_at >= toDateTime('%s') "
                ."AND source_base_url LIKE 'mysql://%%/one_c_probe' SETTINGS mutations_sync = 1",
            config('services.clickhouse.database', 'analytics'),
            $this->startedAt,
        ));
    }
}
