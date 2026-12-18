<?php

declare(strict_types=1);

namespace Tests\Support;

use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Tools\BaseTool;
use App\Services\Tools\ToolRegistry;

/**
 * Подставной сводный запрос для тестов дашбордов и оповещений: отвечает заготовленным результатом и записывает,
 * под чьими правами и с какой областью его вызвали.
 *
 * Права настоящие: `authorized()` берётся у BaseTool (право `module.analytics`), область по категориям и магазинам
 * читается из того же AccessScope, что и у настоящего инструмента, — поэтому ответчик видит категории смотрящего,
 * а не владельца. К витрине тест не обращается вовсе.
 */
final class ScriptedPivotTool extends BaseTool
{
    protected string $permission = 'module.analytics';

    /** @var list<array{arguments: array<string, mixed>, user_id: int|null, categories: list<string>|null, stores: list<string>|null}> */
    public array $calls = [];

    /** @var callable(array<string, mixed>, list<string>|null, ?User): array<string, mixed> */
    private $responder;

    /**
     * @param  callable(array<string, mixed>, list<string>|null, ?User): array<string, mixed>  $responder
     */
    public function __construct(callable $responder)
    {
        $this->responder = $responder;
    }

    /**
     * Реестр с одним этим инструментом: подставляется в контейнер до первого обращения к нему.
     */
    public static function registry(self $tool): ToolRegistry
    {
        $registry = new ToolRegistry;
        $registry->register($tool);

        return $registry;
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'run_pivot_query',
            description: 'Подставной сводный запрос для тестов.',
            inputSchema: ['type' => 'object', 'properties' => []],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    public function enforcesStoreScope(): bool
    {
        return true;
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $access = AccessScope::active();
        $this->calls[] = ['arguments' => $arguments, 'user_id' => $user?->getKey(), 'categories' => $access->categories, 'stores' => $access->stores];

        return ($this->responder)($arguments, $access->categories, $user);
    }

    /**
     * Успешный результат: выручка по категориям за период с границами витрины.
     *
     * @param  list<array<string, mixed>>|null  $rows
     * @param  array<string, mixed>  $data  поля, которые заменяют или дополняют `data`
     * @return array<string, mixed>
     */
    public static function byCategory(?array $rows = null, array $data = []): array
    {
        $rows ??= [
            ['category' => 'Молочка', 'revenue' => 1000.0, 'share_percent' => 62.5],
            ['category' => 'Хлеб', 'revenue' => 600.0, 'share_percent' => 37.5],
        ];

        return [
            'success' => true,
            'data' => $data + [
                'table' => 'sales',
                'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => 'TJS', 'additive' => true]],
                'dimensions' => ['category'],
                'order_by' => 'revenue',
                'order_direction' => 'desc',
                'row_count' => count($rows),
                'rows_in_selection' => count($rows),
                'rows' => $rows,
                'totals' => ['revenue' => array_sum(array_column($rows, 'revenue'))],
                'truncated' => false,
                'conclusion' => 'Тестовый результат.',
                'period' => ['start' => '2026-12-11', 'end' => '2026-12-17', 'label' => 'последние 7 дней', 'days' => 7, 'shifted' => false],
                'data_last_available_date' => '2026-12-17',
                'data_lag_days' => 1,
            ],
            'message' => null,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * Успешный результат без разреза: одно число показателя.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function scalar(float $value, string $measure = 'revenue', array $data = []): array
    {
        return self::byCategory([[$measure => $value]], $data + [
            'measures' => [$measure => ['label' => 'Выручка', 'unit' => 'TJS', 'additive' => true]],
            'dimensions' => [],
            'totals' => [$measure => $value],
            'period' => ['start' => '2026-12-17', 'end' => '2026-12-17', 'label' => 'вчера', 'days' => 1, 'shifted' => false],
        ]);
    }

    /**
     * Отказ инструмента с кодом.
     *
     * @return array<string, mixed>
     */
    public static function failure(string $code, string $message = 'Ошибка инструмента.'): array
    {
        return ['success' => false, 'error' => $message, 'code' => $code, 'timestamp' => now()->toIso8601String()];
    }

    /**
     * Сбой источника в том виде, в каком его отдаёт инструмент: исключение недоступности.
     */
    public static function outage(): never
    {
        throw new DataSourceUnavailableException('Тестовый сбой: витрина не отвечает.');
    }
}
