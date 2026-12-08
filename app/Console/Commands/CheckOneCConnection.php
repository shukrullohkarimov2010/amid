<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use Illuminate\Console\Command;

/**
 * Проверка подключения к 1С и ClickHouse.
 *
 * Использование:
 *   php artisan check:1c-connection
 */
final class CheckOneCConnection extends Command
{
    protected $signature = 'check:1c-connection';

    protected $description = 'Проверить подключение к 1С и ClickHouse';

    public function handle(OneCService $oneC, ClickHouseService $clickHouse): int
    {
        $this->info('🔌 Проверка подключений...');
        $this->newLine();

        // 1С
        $this->info('📡 1С:');
        $settings = OneCSetting::getActive();
        $oneCResponse = $oneC->read(
            rtrim($settings?->base_url ?? config('services.one_c.base_url'), '/').($settings?->test_path ?? config('services.one_c.test_path', '')),
            strtolower($settings?->test_method ?? 'GET'),
        );
        if ($oneCResponse->successful()) {
            $this->info('   ✅ Соединение установлено');
        } else {
            $this->error('   ❌ Не удалось подключиться к серверу 1С. Проверьте настройки.');
        }

        // ClickHouse
        $this->info('📊 ClickHouse:');
        $chStatus = $clickHouse->checkConnection();
        if ($chStatus['connected']) {
            $this->info("   ✅ {$chStatus['message']}");
        } else {
            $this->error("   ❌ {$chStatus['message']}");
        }

        $this->newLine();
        $this->table(['Параметр', 'Значение'], [
            ['1C HTTP URL', config('services.one_c.base_url')],
            ['1C OData URL', config('services.one_c.odata_url')],
            ['1C Логин', config('services.one_c.username')],
            ['ClickHouse Host', config('services.clickhouse.host')],
            ['ClickHouse Port', config('services.clickhouse.port')],
            ['ClickHouse DB', config('services.clickhouse.database')],
        ]);

        return self::SUCCESS;
    }
}
