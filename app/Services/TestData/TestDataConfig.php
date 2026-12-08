<?php

declare(strict_types=1);

namespace App\Services\TestData;

/**
 * Параметры тестового набора данных, общие для всех потребителей.
 *
 * Mock-сервер 1С и загрузчик в ClickHouse обязаны собирать генератор
 * одинаково: разойдись у них seed или границы периода — и витрина перестанет
 * совпадать с «источником», а расследование этого расхождения съест больше
 * времени, чем сама интеграция.
 *
 * Файл .env читается напрямую, а не через env() Laravel: mock-сервер живёт
 * отдельным процессом и фреймворк не поднимает.
 */
final class TestDataConfig
{
    /**
     * Конец периода по умолчанию.
     *
     * Дата зафиксирована, а не взята как «сегодня», намеренно. Границы периода
     * задают смещения дней, от которых зависят и заложенные аномалии, и
     * инфляция цен. Съезжай конец периода каждые сутки — данные, загруженные
     * вчера в ClickHouse, переставали бы совпадать с тем, что сегодня отдаёт
     * 1С, хотя seed не менялся.
     *
     * Чтобы подвинуть период вперёд, задайте MOCK_1C_DATE_TO в .env
     * и перезалейте витрину.
     */
    public const DEFAULT_DATE_TO = '2026-08-13';

    public const DEFAULT_SKUS = 10000;

    public const DEFAULT_TARGET_ROWS = 5000000;

    public const DEFAULT_YEARS = 3;

    public const DEFAULT_ORDERS_PER_DAY = 140;

    /** @var array<string, string>|null */
    private static ?array $envCache = null;

    /**
     * Собрать генератор по .env и переопределениям.
     *
     * @param  array<string, string|int|null>  $overrides
     */
    public static function generator(string $projectRoot, array $overrides = []): StoreDataGenerator
    {
        $value = static function (string $key, string|int|null $default) use ($projectRoot, $overrides): string|int|null {
            if (isset($overrides[$key]) && $overrides[$key] !== null && $overrides[$key] !== '') {
                return $overrides[$key];
            }

            $fromEnv = self::env($projectRoot, $key);

            return $fromEnv !== null && $fromEnv !== '' ? $fromEnv : $default;
        };

        $dateTo = (string) $value('MOCK_1C_DATE_TO', self::DEFAULT_DATE_TO);
        $years = (int) $value('MOCK_1C_YEARS', self::DEFAULT_YEARS);
        $dateFrom = (string) $value(
            'MOCK_1C_DATE_FROM',
            (new \DateTimeImmutable($dateTo))->modify("-{$years} years +1 day")->format('Y-m-d'),
        );

        return new StoreDataGenerator(
            skuCount: (int) $value('MOCK_1C_SKUS', self::DEFAULT_SKUS),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            targetSalesRows: (int) $value('MOCK_1C_TARGET_ROWS', self::DEFAULT_TARGET_ROWS),
            seed: (int) $value('MOCK_1C_SEED', StoreDataGenerator::DEFAULT_SEED),
            ordersPerDay: (int) $value('MOCK_1C_ORDERS_PER_DAY', self::DEFAULT_ORDERS_PER_DAY),
        );
    }

    /**
     * Значение переменной: сначала окружение процесса, затем файл .env.
     */
    public static function env(string $projectRoot, string $key): ?string
    {
        $fromProcess = getenv($key);

        if (is_string($fromProcess) && $fromProcess !== '') {
            return $fromProcess;
        }

        return self::envFile($projectRoot)[$key] ?? null;
    }

    /**
     * Минимальный разбор .env: только KEY=VALUE, без интерполяции.
     *
     * @return array<string, string>
     */
    private static function envFile(string $projectRoot): array
    {
        if (self::$envCache !== null) {
            return self::$envCache;
        }

        $path = rtrim($projectRoot, '/\\').DIRECTORY_SEPARATOR.'.env';

        if (! is_readable($path)) {
            return self::$envCache = [];
        }

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value, " \t\"'");
        }

        return self::$envCache = $values;
    }
}
