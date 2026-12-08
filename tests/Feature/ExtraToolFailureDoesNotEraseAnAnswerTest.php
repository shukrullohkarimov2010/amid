<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\OneCSetting;
use App\Services\Agent\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Модель, найдя товар прямым чтением SQL-базы, «на всякий случай» зовёт ещё и инструмент службы 1С по HTTP.
 * При подключённой SQL-базе такой службы нет, вызов отказывает — и найденный товар заменялся словами
 * «Источник данных временно недоступен». Найдено живым прогоном (вопрос «Найди товар MILK-00001»).
 */
class ExtraToolFailureDoesNotEraseAnAnswerTest extends TestCase
{
    use RefreshDatabase;

    private function verify(string $answer, array $calls): string
    {
        $method = new ReflectionMethod(AgentService::class, 'verifyFactualClaims');

        return $method->invoke(app(AgentService::class), $answer, $calls, null, 'Найди товар MILK-00001');
    }

    /** @return array{0: ToolCall, 1: ToolCall} */
    private function calls(): array
    {
        return [
            new ToolCall('1', 'search_nomenclature', ['query' => 'MILK-00001'], [
                'success' => false,
                'error' => 'Источник данных 1С временно недоступен. Повторите попытку позже.',
                'code' => null,
            ]),
            new ToolCall('2', 'search_products_live', ['query' => 'MILK-00001'], [
                'success' => true,
                'data' => ['rows' => [['Code' => 'MILK-00001', 'Description' => 'Простокваша «Сыроварня Вязьма» 930 мл', 'Price' => '88.90']]],
            ]),
        ];
    }

    private function connectSqlBase(): void
    {
        OneCSetting::query()->create([
            'base_url' => 'http://127.0.0.1:9/none', 'odata_url' => 'http://127.0.0.1:9/none', 'username' => 'x',
            'password' => '', 'test_path' => '', 'test_method' => 'GET', 'verify_ssl' => true,
            'departments_endpoint' => 'a', 'stock_endpoint' => 'b', 'sales_endpoint' => 'c', 'documents_endpoint' => 'd', 'employees_endpoint' => 'e',
            'sql_driver' => 'mysql', 'mysql_host' => '127.0.0.1', 'mysql_port' => 3306, 'mysql_database' => 'x',
            'mysql_username' => 'r', 'mysql_password' => 'p', 'is_active' => true,
        ]);
    }

    public function test_a_failed_http_1c_call_does_not_replace_an_answer_built_from_the_sql_base(): void
    {
        $this->connectSqlBase();

        $answer = $this->verify('Найден товар MILK-00001: Простокваша «Сыроварня Вязьма» 930 мл, цена 88,90.', $this->calls());

        $this->assertStringContainsString('Простокваша', $answer);
        $this->assertStringNotContainsString('недоступен', $answer);
    }

    public function test_without_a_sql_base_the_same_failure_still_blocks_the_answer(): void
    {
        $answer = $this->verify('Найден товар MILK-00001: Простокваша «Сыроварня Вязьма» 930 мл, цена 88,90.', $this->calls());

        $this->assertStringContainsString('недоступен', $answer);
    }

    public function test_when_nothing_carried_data_the_failure_still_wins(): void
    {
        $this->connectSqlBase();

        $answer = $this->verify('Найден товар MILK-00001.', [$this->calls()[0]]);

        $this->assertStringContainsString('недоступен', $answer);
    }
}
