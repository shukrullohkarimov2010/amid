<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartSync;
use App\Services\Data\ClickHouseService;
use App\Services\Verification\NumericProvenanceChecker;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Витрина обязана называть 1С, из которой она наполнена.
 *
 * Подпись «Источник данных: 1С» стоит под каждым ответом и верна по форме
 * всегда — но не говорит, из КАКОЙ 1С эти числа. Подключение меняется
 * на странице /one-c, выгрузка после этого может не выполниться ни разу,
 * и тогда ответ состоит из настоящих чисел прежней базы. Ни один числовой
 * рубеж этого не ловит: числа происходят из витрины, названия совпадают,
 * арифметика сходится.
 */
final class MartOriginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * Три исхода, и смешивать их нельзя: «сказать нечего», «всё сходится»
     * и «витрина от другой базы».
     */
    public function test_an_unstamped_mart_asserts_nothing(): void
    {
        $origin = new MartOrigin($this->clickHouseReturning([]));

        $this->assertNull($origin->recorded());
        $this->assertFalse(
            $origin->mismatched(),
            'витрина без отметки объявлена расходящейся — утверждать об этом нечем',
        );
        $this->assertNull($origin->note());
    }

    public function test_a_matching_connection_is_not_mentioned(): void
    {
        config(['services.one_c.base_url' => 'http://server/1c/hs']);

        $origin = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-08-20 03:00:00',
            'source_base_url' => 'http://server/1c/hs',
            'sales_rows' => 100,
        ]]));

        $this->assertFalse($origin->mismatched());
        $this->assertNull(
            $origin->note(),
            'оговорка в каждом ответе приучает пропускать её глазами',
        );
    }

    public function test_a_different_base_is_named_in_the_answer(): void
    {
        config(['services.one_c.base_url' => 'http://new-server/1c/hs']);

        $origin = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-08-20 03:00:00',
            'source_base_url' => 'http://old-server/1c/hs',
            'sales_rows' => 100,
        ]]));

        $this->assertTrue($origin->mismatched());

        $note = (string) $origin->note(true);

        // Названы обе базы: без прежней непонятно, чьи это числа, без нынешней — с чем они разошлись.
        $this->assertStringContainsString('old-server', $note);
        $this->assertStringContainsString('new-server', $note);

        // Остальным ролям внутренние названия баз ни к чему.
        $simple = (string) $origin->note(false);
        $this->assertStringNotContainsString('old-server', $simple);
        $this->assertStringNotContainsString('new-server', $simple);
    }

    /**
     * Хвостовой слэш и регистр адресом не являются: иначе агент оговаривал бы
     * совпадающие адреса в каждом ответе.
     */
    #[DataProvider('sameAddressWrittenDifferently')]
    public function test_cosmetic_differences_are_not_a_mismatch(string $recorded, string $active): void
    {
        config(['services.one_c.base_url' => $active]);

        $origin = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-08-20 03:00:00',
            'source_base_url' => $recorded,
            'sales_rows' => 100,
        ]]));

        $this->assertFalse($origin->mismatched());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sameAddressWrittenDifferently(): array
    {
        return [
            'хвостовой слэш' => ['http://server/1c/hs/', 'http://server/1c/hs'],
            'регистр' => ['http://Server/1C/hs', 'http://server/1c/hs'],
            'пробелы по краям' => ['  http://server/1c/hs  ', 'http://server/1c/hs'],
        ];
    }

    /**
     * Недоступная витрина не должна ронять ответ: происхождение — оговорка,
     * а не решение о том, отвечать ли вообще.
     */
    public function test_an_unavailable_warehouse_is_silent_not_fatal(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('readQuery')->willThrowException(new \RuntimeException('витрина лежит'));

        $origin = new MartOrigin($clickHouse);

        $this->assertNull($origin->recorded());
        $this->assertFalse($origin->mismatched());
    }

    /**
     * Подпись под ответом называет базу так же, как шапка страницы: «MySQL / MariaDB · база».
     * Слово «1С» не отличало HTTP-сервис от прямого чтения SQL-базы.
     *
     * @return array<string, array{string, string}>
     */
    public static function recordedBases(): array
    {
        return [
            'прямое чтение MySQL' => ['mysql://127.0.0.1:3300/one_c_supermarkets', 'MySQL / MariaDB · one_c_supermarkets'],
            'PostgreSQL' => ['pgsql://db.local:5432/trade', 'PostgreSQL · trade'],
            'HTTP-сервис 1С' => ['http://192.168.137.1:8314/storeai/hs', '1С · 192.168.137.1'],
            'база без имени' => ['mysql://127.0.0.1:3300', 'MySQL / MariaDB'],
        ];
    }

    #[DataProvider('recordedBases')]
    public function test_the_source_label_names_the_base_the_mart_was_loaded_from(string $recorded, string $expected): void
    {
        $origin = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => $recorded,
            'sales_rows' => 100,
        ]]));

        $this->assertSame($expected, $origin->sourceLabel());
    }

    public function test_the_source_label_follows_the_loaded_base_not_the_connected_one(): void
    {
        config(['services.one_c.base_url' => 'http://other/1c/hs']);

        $origin = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => 'mysql://127.0.0.1:3300/one_c_probe',
            'sales_rows' => 100,
        ]]));

        $this->assertSame('MySQL / MariaDB · one_c_probe', $origin->sourceLabel(), 'Числа принадлежат той базе, из которой выгружена витрина.');
    }

    public function test_without_a_stamp_the_connected_base_is_named(): void
    {
        config(['services.one_c.base_url' => 'http://server/1c/hs']);

        $origin = new MartOrigin($this->clickHouseReturning([]));

        $this->assertStringContainsString('server', $origin->sourceLabel());
    }

    private function originWith(string $recordedBase, string $activeBase): MartOrigin
    {
        config(['services.one_c.base_url' => $activeBase]);

        return new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => $recordedBase,
            'sales_rows' => 100,
        ]]));
    }

    public function test_a_filled_mart_has_nothing_to_warn_about(): void
    {
        $origin = $this->originWith('http://server/1c/hs', 'http://server/1c/hs');

        $this->assertSame('ready', $origin->loadState()['state']);
        $this->assertNull($origin->warning(true));
        $this->assertNull($origin->note(false));
    }

    public function test_a_running_load_warns_with_the_stage_and_says_how_long_to_wait(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        $sync = app(MartSync::class);

        $this->assertTrue($sync->begin('test'));
        $sync->progress('продажи: 7 из 30 дней', 7, 30);

        $this->travel(70)->seconds();
        $sync->progress('продажи: 14 из 30 дней', 14, 30);

        $load = $origin->loadState();

        $this->assertSame('loading', $load['state']);
        $this->assertSame(3, $load['minutes'], 'Семь дней за 70 секунд, осталось шестнадцать: около трёх минут.');

        $admin = (string) $origin->note(true);
        $this->assertStringContainsString('Витрина заполняется данными базы', $admin);
        $this->assertStringContainsString('new-server', $admin);
        $this->assertStringContainsString('продажи: 14 из 30 дней', $admin);
        $this->assertStringContainsString('примерно 3 мин', $admin);

        $simple = (string) $origin->note(false);
        $this->assertStringContainsString('Данные сейчас обновляются', $simple);
        $this->assertStringContainsString('примерно 3 мин', $simple);
        $this->assertStringNotContainsString('продажи:', $simple);
        $this->assertStringNotContainsString('server', $simple);

        $sync->finish(100);
    }

    public function test_chat_keeps_the_warning_without_mixing_load_counts_with_sql_results(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        app()->instance(MartOrigin::class, $origin);
        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->progress('чеки 2026-08-31 — 2026-09-06: 1 447 599 строк');
        $this->assertStringContainsString('1 447 599', $origin->warning(true)['detail']);

        $calls = [new ToolCall('sql', 'sql_query', [], ['data' => ['rows' => [['amount' => 12345]]]])];
        $method = new \ReflectionMethod(AgentService::class, 'martOriginNote');
        $note = $method->invoke(app(AgentService::class), $calls, true);
        $this->assertStringContainsString('числа могут быть неполными', $note);
        $this->assertStringContainsString('old-server', $note);
        $checker = app(NumericProvenanceChecker::class);
        $this->assertSame([], $checker->findUnsourced($note."\n\nПоступило 12 345 сомони.", $calls));
        $this->assertSame(['1 447 599'], $checker->findUnsourced($note."\n\nПоступило 1 447 599 сомони.", $calls));
        $sync->finish(100);
    }

    public function test_without_a_measured_pace_the_time_is_not_invented(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        $sync = app(MartSync::class);

        $sync->begin('test');
        $sync->progress('справочники');

        $this->assertNull($origin->loadState()['minutes']);
        $this->assertStringContainsString('Время окончания назову', (string) $origin->note(true));
        $this->assertStringNotContainsString('мин', (string) $origin->note(true));

        // Одна точка замера — тоже мало: темпа ещё нет.
        $sync->progress('продажи: 7 из 30 дней', 7, 30);
        $this->assertNull($origin->loadState()['minutes']);

        $sync->finish(100);
    }

    public function test_the_last_minute_is_called_less_than_a_minute(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        $sync = app(MartSync::class);

        $sync->begin('test');
        $sync->progress('продажи: 10 из 30 дней', 10, 30);
        $this->travel(10)->seconds();
        $sync->progress('продажи: 28 из 30 дней', 28, 30);

        $this->assertSame(0, $origin->loadState()['minutes']);
        $this->assertStringContainsString('меньше минуты', (string) $origin->note(true));

        $sync->finish(100);
    }

    public function test_a_load_that_went_silent_is_reported_as_stalled(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        $sync = app(MartSync::class);

        $sync->begin('test');
        $this->travel(MartSync::STALE_SECONDS + 60)->seconds();

        $this->assertSame('stalled', $origin->loadState()['state']);
        $this->assertStringContainsString('остановилась', (string) $origin->note(true));
        $this->assertStringContainsString('Обратитесь к администратору', (string) $origin->note(false));
    }

    public function test_a_failed_load_and_a_load_never_started_are_told_apart(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');

        $this->assertSame('not_started', $origin->loadState()['state']);
        $this->assertStringContainsString('Загрузка не запущена', (string) $origin->note(true));

        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->fail('нет связи с базой');

        $this->assertSame('failed', $origin->loadState()['state']);
        // Сырой текст ошибки (сообщение исключения) в чат не идёт ни у кого: он в журнале и на странице «1С».
        // Администратору в чате — указание, где смотреть подробности.
        $this->assertSame('нет связи с базой', $origin->loadState()['message']);
        $this->assertStringContainsString('страниц', (string) $origin->note(true));
        $this->assertStringContainsString('«1С»', (string) $origin->note(true));
        $this->assertStringNotContainsString('нет связи', (string) $origin->note(true), 'Текст ошибки — не для чата.');
        $this->assertStringNotContainsString('нет связи', (string) $origin->note(false), 'Текст ошибки — не для чата.');
    }

    public function test_finishing_a_load_clears_the_cached_origin_so_the_warning_goes_away(): void
    {
        $origin = $this->originWith('http://old-server/1c/hs', 'http://new-server/1c/hs');
        $sync = app(MartSync::class);

        $sync->begin('test');
        $this->assertSame('http://old-server/1c/hs', $origin->recorded()['base_url'], 'Отметка закэширована.');

        // После загрузки витрина несёт отметку новой базы; кэш прежней обязан быть сброшен окончанием загрузки.
        $sync->finish(200);

        $fresh = new MartOrigin($this->clickHouseReturning([[
            'finished_at' => '2026-10-03 15:00:00',
            'source_base_url' => 'http://new-server/1c/hs',
            'sales_rows' => 200,
        ]]));

        $this->assertSame('ready', $fresh->loadState()['state']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function clickHouseReturning(array $rows): ClickHouseService
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('readQuery')->willReturn($rows);

        return $clickHouse;
    }
}
