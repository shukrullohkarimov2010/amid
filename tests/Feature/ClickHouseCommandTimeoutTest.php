<?php

declare(strict_types=1);

use App\Services\Data\ClickHouseService;

/**
 * Сборка таблиц витрины — один INSERT … SELECT на минуту и больше. Команда записи не должна обрываться
 * за 30 секунд, как обычный запрос чтения: сервер при этом доделывает работу, а загрузчик считает её сорванной.
 */
test('a write command waits far longer than a read query', function () {
    $constant = new ReflectionClassConstant(ClickHouseService::class, 'COMMAND_TIMEOUT_SECONDS');

    expect($constant->getValue())->toBeGreaterThanOrEqual(600);
});

test('the write command sends its request with that timeout', function () {
    $source = file_get_contents(app_path('Services/Data/ClickHouseService.php'));

    expect($source)->toMatch('/->timeout\(self::COMMAND_TIMEOUT_SECONDS\)\s+->withBody\(\$query/')
        ->and($source)->not->toContain('->timeout(30)');
});
