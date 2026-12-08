<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Data\ClickHouseHealthCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Инструменты работают по живой витрине.
 *
 * Этот тест — единственный во всём наборе, который не подменяет источник.
 * Причина в находке, которую подставная витрина скрывала: при 563 зелёных
 * тестах три инструмента не работали вовсе и на любой вопрос отвечали
 * «витрина данных временно недоступна». Псевдоним агрегата был назван
 * именем колонки, ClickHouse отвечал ILLEGAL_AGGREGATION, а Http::fake
 * отвечает на любой SQL и потому такую ошибку не воспроизводит.
 *
 * Тест пропускается, когда витрина не поднята: набор обязан оставаться
 * зелёным на машине без ClickHouse. Пропуск виден в отчёте, и это честнее,
 * чем проверка, которая молча ничего не проверяет.
 */
class ToolsWorkAgainstLiveWarehouseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
            $this->markTestSkipped('Витрина не поднята — проверять инструменты не по чему.');
        }

        $user = User::factory()->create();
        $user->assignRole('admin');
    }

    public function test_every_tool_answers_the_real_warehouse(): void
    {
        $exitCode = Artisan::call('analytics:tools-selftest');

        $this->assertSame(
            0,
            $exitCode,
            "Инструменты не работают по живой витрине:\n".Artisan::output(),
        );
    }
}
