<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Генератор тестовых данных пишет выдуманные продажи в витрину. В продакшене витрина наполняется только
 * из подключённой базы, поэтому команда там отказывается работать до всякого обращения к ClickHouse.
 */
final class TestDataIsNeverLoadedInProductionTest extends TestCase
{
    public function test_the_command_refuses_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('testdata:load', ['--fresh' => true])
            ->expectsOutputToContain('Тестовые данные в продакшене не загружаются')
            ->assertFailed();
    }

    public function test_even_a_dry_run_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('testdata:load', ['--dry-run' => true])->assertFailed();
    }

    public function test_the_command_refuses_to_overwrite_a_mart_filled_from_a_connected_base(): void
    {
        $this->recordLoadFromConnectedBase();

        $this->artisan('testdata:load', ['--fresh' => true])
            ->expectsOutputToContain('Витрина наполнена из подключённой базы')
            ->assertFailed();
    }

    public function test_a_dry_run_is_allowed_on_such_a_mart_because_it_writes_nothing(): void
    {
        $this->recordLoadFromConnectedBase();

        $this->artisan('testdata:load', ['--dry-run' => true])->expectsOutputToContain('ничего не записано')->assertSuccessful();
    }

    /** Запись «витрина наполнена из …» читается из кэша: класс MartOrigin финальный, подменить его нельзя. */
    private function recordLoadFromConnectedBase(): void
    {
        Cache::put('analytics:mart-origin', ['finished_at' => '2026-10-01 08:32:15', 'base_url' => 'mysql://127.0.0.1/one_c_supermarkets', 'sales_rows' => 18859148], 60);
    }
}
