<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\MartCoverage;
use App\Services\Analytics\MartOrigin;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Uploads\ActiveSourceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Состояние наполнения витрины подключённой базой — для плашки вверху чата.
 *
 * Страница опрашивает его раз в несколько секунд, пока витрина заполняется, и показывает
 * оставшиеся минуты. Администратору приходят названия баз и этап, остальным ролям — только суть:
 * тот же текст, что и в начале ответа (MartOrigin::warning), чтобы плашка и ответ не расходились.
 *
 * Только чтение: запуск загрузки и её остановка здесь невозможны.
 */
final class SourceStatusController extends Controller
{
    public function __invoke(
        Request $request,
        MartOrigin $origin,
        ClickHouseHealthCheck $clickHouseHealth,
        ActiveSourceResolver $activeSource,
        DataFreshnessProbe $freshness,
        MartCoverage $coverage,
    ): JsonResponse {
        // Сообщать о ClickHouse нужно только если чат действительно использует
        // подключённую базу/витрину. Активный пользовательский файл — отдельный
        // источник, и недоступность ClickHouse на него не влияет.
        $user = $request->user();
        $usingUploadedDataset = $user !== null && $activeSource->hasActiveDataset($user);

        if ($user !== null && ! $usingUploadedDataset && ! $clickHouseHealth->isAvailable()) {
            return response()->json([
                'state' => 'unavailable',
                'title' => 'Аналитическая витрина недоступна.',
                'detail' => 'ClickHouse не отвечает. Вопросы по продажам и остаткам сейчас могут быть недоступны.',
            ]);
        }

        // Дата последней продажи — единственное, что о витрине видят все роли: без счётчиков и
        // технических деталей, чтобы чат и дашборд могли написать «данные до 15.11.2026».
        // Загруженный файл — другой источник: дата витрины к нему не относится.
        $dataUntil = $usingUploadedDataset ? null : $coverage->dataUntil();

        try {
            $warning = $origin->warning($user?->hasRole('admin') === true);
        } catch (\Throwable) {
            // Проверка происхождения — оговорка, а не условие работы чата: при сбое плашки просто нет.
            $warning = null;
        }

        // Происхождение/ход выгрузки имеет приоритет над общей свежестью:
        // так же называется состояние в ответе, и плашка не спорит с ним.
        if ($warning !== null) {
            return response()->json($this->withDataUntil([
                'state' => $warning['state'],
                'minutes' => $warning['minutes'],
                'title' => $warning['title'],
                'detail' => $warning['detail'],
            ], $dataUntil));
        }

        if (! $usingUploadedDataset) {
            try {
                $status = $freshness->probe();
            } catch (\Throwable) {
                // Плашка — информативная проверка, а не зависимость работы чата.
                $status = ['available' => false, 'sales_last_date' => null, 'lag_days' => null];
            }

            $lastDate = $status['sales_last_date'] ?? null;
            $lagDays = $status['lag_days'] ?? null;

            if (($status['available'] ?? false) && is_string($lastDate) && is_int($lagDays) && $lagDays > 1) {
                return response()->json($this->withDataUntil([
                    'state' => 'stale',
                    'title' => 'Данные витрины устарели.',
                    'detail' => "Продажи загружены по {$lastDate}; отставание — {$lagDays} дн.",
                ], $dataUntil));
            }
        }

        return response()->json($this->withDataUntil(['state' => 'ready'], $dataUntil));
    }

    /**
     * Ключ data_until есть, только если дата известна: нет данных или витрина недоступна — его нет.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withDataUntil(array $payload, ?string $dataUntil): array
    {
        return $dataUntil === null ? $payload : [...$payload, 'data_until' => $dataUntil];
    }
}
