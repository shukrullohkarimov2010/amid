<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresDataSource;
use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Data\OneCService;
use Illuminate\Support\Facades\Log;

/**
 * Продажи из 1С: выручка, себестоимость и прибыль за период.
 *
 * Вся арифметика живёт здесь, а не в модели. Это не стилистическое
 * предпочтение: число, посчитанное моделью, отсутствует в результатах
 * инструментов и отклоняется проверкой происхождения — ответ пропадает
 * целиком. Поэтому инструмент отдаёт итоги уже посчитанными, отсортированными
 * и урезанными, чтобы модели осталось только пересказать готовое.
 *
 * Прибыль считается как выручка минус себестоимость. Если 1С не прислала
 * себестоимость, прибыль не выводится вовсе — ноль в этом месте читался бы
 * как «работали в ноль», что неправда.
 */
class SalesTool extends BaseTool implements RequiresDataSource, RequiresGroundedText
{
    /**
     * Товар, отдел и магазин обязаны происходить из разговора: продажи
     * по товару, о котором не спрашивали, — это ответ на другой вопрос.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['sku', 'department', 'warehouse'];
    }

    private const AVAILABILITY_CACHE_KEY = 'one-c:sales-service:available';

    private const AVAILABILITY_TTL_SECONDS = 30;

    protected string $permission = 'module.analytics';

    /**
     * Проверка доступности обязана отвечать, а не падать.
     *
     * Оборванное соединение с 1С поднималось исключением наружу — а этот
     * метод вызывается при составлении списка инструментов для модели
     * и в отчёте о состоянии источников. Один недоступный сервис ронял
     * таким образом весь ответ, включая объяснение, почему он недоступен.
     */
    public function dataSourceAvailable(): bool
    {
        return $this->rememberAvailability(
            self::AVAILABILITY_CACHE_KEY,
            self::AVAILABILITY_TTL_SECONDS,
            function (): bool {
                try {
                    return app(OneCService::class)->salesServiceAvailable();
                } catch (\Throwable $e) {
                    Log::warning('1C sales service availability check failed', [
                        'error' => $e->getMessage(),
                    ]);

                    return false;
                }
            },
        );
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'get_sales',
            description: 'Продажи из 1С за период: количество, выручка, себестоимость и прибыль. '
                .'Отвечает на вопросы «какую выручку и прибыль получил отдел X за дату», '
                .'«какой отдел получил самую большую выручку», «сколько товара X продали за дату». '
                .'Итоги уже посчитаны и отсортированы — ничего не складывай и не сравнивай сам, '
                .'просто перескажи то, что вернул инструмент. '
                .'Для одного дня передавай одинаковые date_from и date_to. '
                .'Для вопроса «какой отдел больше всех» передавай group_by=department, '
                .'sort_by=revenue_desc и limit=1 — сравнение сделает инструмент.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'date_from' => [
                        'type' => 'string',
                        'description' => 'Начало периода в формате YYYY-MM-DD.',
                    ],
                    'date_to' => [
                        'type' => 'string',
                        'description' => 'Конец периода в формате YYYY-MM-DD. Для одного дня равен date_from.',
                    ],
                    'group_by' => [
                        'type' => 'string',
                        'description' => 'Разрез итогов. total — одна строка за весь период.',
                        'enum' => ['department', 'product', 'warehouse', 'date', 'total'],
                    ],
                    'department' => [
                        'type' => 'string',
                        'description' => 'Код отдела, например CHEM. Не угадывай: при несовпадении '
                            .'инструмент вернёт список существующих кодов.',
                    ],
                    'sku' => [
                        'type' => 'string',
                        'description' => 'Артикул товара, например CHEM001.',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Код магазина, например S01.',
                    ],
                    'sort_by' => [
                        'type' => 'string',
                        'description' => 'Порядок строк. Для превосходной степени сочетай с limit=1.',
                        'enum' => ['revenue_desc', 'revenue_asc', 'profit_desc', 'profit_asc', 'quantity_desc'],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько строк вернуть (по умолчанию 50, максимум '.self::MODEL_ROW_CEILING.').',
                        'minimum' => 1,
                        'maximum' => self::MODEL_ROW_CEILING,
                    ],
                ],
                'required' => ['date_from', 'date_to'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        $dateFrom = $this->normalizeDate($arguments['date_from'] ?? null);
        $dateTo = $this->normalizeDate($arguments['date_to'] ?? $arguments['date_from'] ?? null);

        if ($dateFrom === null || $dateTo === null) {
            return $this->error(
                'Нужен период в формате YYYY-MM-DD: date_from и date_to. Для одного дня они совпадают.',
                'invalid_query',
            );
        }

        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        try {
            $response = app(OneCService::class)->getSalesFacts($dateFrom, $dateTo);
        } catch (\Throwable $e) {
            Log::warning('1C sales fetch failed', ['error' => $e->getMessage()]);

            return $this->error('Источник данных 1С недоступен. Повторите попытку позже.', 'data_source_unavailable');
        }

        if (($response['success'] ?? false) !== true) {
            return $this->error(
                'Сервис продаж 1С недоступен — выручку и прибыль получить нельзя.',
                'data_source_unavailable',
            );
        }

        $facts = $response['facts'];

        // Фильтр по отделу проверяется до всего остального: несовпавший код
        // дал бы пустую выдачу, неотличимую от «продаж не было», и модель
        // уверенно сообщила бы об отсутствии продаж.
        if (($department = trim((string) ($arguments['department'] ?? ''))) !== '') {
            $known = $this->distinctValues($facts, 'department');
            $matched = $this->matchIgnoringCase($department, $known);

            if ($matched === null) {
                return $this->error(
                    "Отдел «{$department}» в продажах за период не встречается. "
                    .'Отделы с продажами: '.(implode(', ', $known) ?: 'ни одного').'.',
                    'invalid_query',
                );
            }

            $facts = array_filter($facts, static fn (array $f): bool => ($f['department'] ?? '') === $matched);
        }

        foreach (['sku' => 'sku', 'warehouse' => 'warehouse'] as $argument => $field) {
            if (($value = trim((string) ($arguments[$argument] ?? ''))) === '') {
                continue;
            }

            $matched = $this->matchIgnoringCase($value, $this->distinctValues($facts, $field));

            if ($matched === null) {
                return $this->success([
                    'period' => ['from' => $dateFrom, 'to' => $dateTo],
                    'rows' => [],
                    'data_source' => 'one-c',
                ], "За период продаж по «{$value}» не найдено.");
            }

            $facts = array_filter($facts, static fn (array $f) => ($f[$field] ?? '') === $matched);
        }

        $rows = $this->aggregate($facts, $arguments['group_by'] ?? 'total');
        $rows = $this->sort($rows, $arguments['sort_by'] ?? null);
        $returned = $rows;

        // Потолок действует и для роли без ограничений: строки уходят в
        // контекст модели, и разрез на тысячи значений она не пересказывает,
        // а тонет в нём. Итоги при этом считаются по всем строкам.
        //
        // PHP_INT_MAX здесь переворачивал правило: rowLimit берёт этот предел
        // только для роли БЕЗ права data.unlimited, поэтому обычный
        // пользователь получал потолком то, что попросила модель, — на
        // limit=500000 ровно полмиллиона строк, — а привилегированный
        // оставался при двухстах. Предел один для обеих ролей.
        $returned = array_slice($rows, 0, $this->rowLimit(
            $user,
            $arguments['limit'] ?? null,
            default: 50,
            max: self::MODEL_ROW_CEILING,
        ));

        return $this->success([
            'period' => ['from' => $dateFrom, 'to' => $dateTo],
            'group_by' => $arguments['group_by'] ?? 'total',
            'total_rows' => count($rows),
            'returned' => count($returned),
            'rows' => $returned,
            'data_source' => 'one-c',
        ], $rows === [] ? 'За указанный период продаж не найдено.' : null);
    }

    /**
     * Свести факты в итоги по выбранному разрезу.
     *
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<int, array<string, mixed>>
     */
    private function aggregate(array $facts, string $groupBy): array
    {
        $keyField = match ($groupBy) {
            'department' => 'department',
            'product' => 'sku',
            'warehouse' => 'warehouse',
            'date' => 'date',
            default => null,
        };

        $groups = [];

        foreach ($facts as $fact) {
            $key = $keyField === null ? 'total' : (string) ($fact[$keyField] ?? '');

            if (! isset($groups[$key])) {
                // Опознавательные поля идут первыми, и это не косметика:
                // модель строит колонки в порядке полей и, когда артикул
                // стоял после чисел, обрезала его — таблица «73 / 2808.96»
                // не сообщала, о каком товаре речь. Текстовым правилом это
                // не лечится, порядком полей — лечится.
                $group = [];

                if ($keyField !== null) {
                    $group[$keyField] = $key;
                }

                if ($groupBy === 'product') {
                    $group['name'] = $fact['name'] ?? null;
                }

                $groups[$key] = $group + [
                    'quantity' => 0.0,
                    'revenue' => 0.0,
                    'cost' => 0.0,
                    'has_cost' => false,
                ];
            }

            $groups[$key]['quantity'] += (float) ($fact['quantity'] ?? 0);
            $groups[$key]['revenue'] += (float) ($fact['revenue'] ?? 0);

            if (array_key_exists('cost', $fact)) {
                $groups[$key]['cost'] += (float) $fact['cost'];
                $groups[$key]['has_cost'] = true;
            }
        }

        return array_values(array_map(static function (array $group): array {
            $hasCost = $group['has_cost'];
            unset($group['has_cost']);

            $group['quantity'] = round($group['quantity'], 3);
            $group['revenue'] = round($group['revenue'], 2);

            // Без себестоимости прибыль не выводится: ноль здесь читался бы
            // как «сработали в ноль», а это не то же самое, что «неизвестно».
            if ($hasCost) {
                $group['cost'] = round($group['cost'], 2);
                $group['profit'] = round($group['revenue'] - $group['cost'], 2);
            } else {
                unset($group['cost']);
            }

            return $group;
        }, $groups));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function sort(array $rows, ?string $sortBy): array
    {
        $sorters = [
            'revenue_desc' => static fn (array $a, array $b): int => ($b['revenue'] ?? 0) <=> ($a['revenue'] ?? 0),
            'revenue_asc' => static fn (array $a, array $b): int => ($a['revenue'] ?? 0) <=> ($b['revenue'] ?? 0),
            'profit_desc' => static fn (array $a, array $b): int => ($b['profit'] ?? 0) <=> ($a['profit'] ?? 0),
            'profit_asc' => static fn (array $a, array $b): int => ($a['profit'] ?? 0) <=> ($b['profit'] ?? 0),
            'quantity_desc' => static fn (array $a, array $b): int => ($b['quantity'] ?? 0) <=> ($a['quantity'] ?? 0),
        ];

        if ($sortBy !== null && isset($sorters[$sortBy])) {
            usort($rows, $sorters[$sortBy]);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<int, string>
     */
    private function distinctValues(array $facts, string $field): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (array $f): string => (string) ($f[$field] ?? ''), $facts),
            static fn (string $value): bool => $value !== '',
        )));
    }

    /**
     * @param  array<int, string>  $known
     */
    private function matchIgnoringCase(string $needle, array $known): ?string
    {
        foreach ($known as $value) {
            if (mb_strtolower($value) === mb_strtolower(trim($needle))) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeDate(?string $date): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date)) === 1 ? trim($date) : null;
    }
}
