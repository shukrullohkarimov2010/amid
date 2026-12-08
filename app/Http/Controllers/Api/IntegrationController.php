<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use Illuminate\Http\JsonResponse;

/**
 * Контроллер для проверки интеграций.
 * Позволяет проверить подключение к 1С и ClickHouse через API.
 */
final class IntegrationController extends Controller
{
    public function __construct(
        private readonly OneCService $oneC,
        private readonly ClickHouseService $clickHouse,
    ) {}

    /**
     * Проверить подключение к 1С.
     */
    public function checkOneC(): JsonResponse
    {
        $settings = OneCSetting::getActive();
        $response = $this->oneC->read(
            rtrim($settings?->base_url ?? config('services.one_c.base_url'), '/').($settings?->test_path ?? ''),
            strtolower($settings?->test_method ?? 'GET'),
        );

        return response()->json([
            'service' => '1C',
            'connected' => $response->successful(),
            'message' => $response->successful() ? 'Соединение установлено' : 'Не удалось подключиться к серверу 1С. Проверьте настройки.',
            'config' => [
                'base_url' => config('services.one_c.base_url'),
                'odata_url' => config('services.one_c.odata_url'),
                'username' => config('services.one_c.username'),
            ],
        ]);
    }

    /**
     * Проверить подключение к ClickHouse.
     */
    public function checkClickHouse(): JsonResponse
    {
        $status = $this->clickHouse->checkConnection();

        return response()->json([
            'service' => 'ClickHouse',
            'connected' => $status['connected'],
            'message' => $status['message'],
            'config' => [
                'host' => config('services.clickhouse.host'),
                'port' => config('services.clickhouse.port'),
                'database' => config('services.clickhouse.database'),
            ],
        ]);
    }

    /**
     * Проверить все подключения.
     */
    public function checkAll(): JsonResponse
    {
        $settings = OneCSetting::getActive();
        $oneCResponse = $this->oneC->read(
            rtrim($settings?->base_url ?? config('services.one_c.base_url'), '/').($settings?->test_path ?? ''),
            strtolower($settings?->test_method ?? 'GET'),
        );
        $clickHouse = $this->clickHouse->checkConnection();

        $oneC = [
            'service' => '1C',
            'connected' => $oneCResponse->successful(),
            'message' => $oneCResponse->successful() ? 'Соединение установлено' : 'Не удалось подключиться к серверу 1С. Проверьте настройки.',
        ];
        $allConnected = $oneC['connected'] && $clickHouse['connected'];

        return response()->json([
            'status' => $allConnected ? 'all_connected' : 'partial_failure',
            'checks' => [
                '1c' => $oneC,
                'clickhouse' => $clickHouse,
                'ollama' => [
                    'service' => 'Ollama',
                    'connected' => true,
                    'message' => 'Service configured (check connection at /api/v1/health)',
                ],
            ],
        ]);
    }
}
