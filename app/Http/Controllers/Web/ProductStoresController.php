<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\ProductStoreBreakdown;
use App\Services\Authorization\AccessScope;
use App\Services\Charts\DrilldownAccess;
use App\Services\Uploads\ActiveSourceResolver;
use App\Support\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Окно «по магазинам» для строки товара в таблице показателей.
 *
 * Клиент присылает точное наименование товара и период панели; цифры считает витрина запросом, а не языковая
 * модель, поэтому окно не расходится ни с базой, ни с таблицей, из которой открыто. Только чтение.
 *
 * Права: окно открыто ролям без `module.analytics` по решению пользователя (D-012, Q9 = Б) и этой проверки не делает;
 * зато область пользователя по категориям и магазинам (`AccessScope`, контракт C2) ставится на расчёт явно: чужой
 * товар и чужие магазины окно не показывает.
 */
final class ProductStoresController extends Controller
{
    public function __invoke(
        Request $request,
        ProductStoreBreakdown $breakdown,
        ActiveSourceResolver $activeSource,
        DataFreshnessProbe $freshness,
    ): JsonResponse {
        $validated = $request->validate([
            'product' => ['required', 'string', 'max:500'],
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ], [
            'product.required' => 'Не указан товар.',
            'product.max' => 'Название товара слишком длинное.',
            'start.required' => 'Не указано начало периода.',
            'start.date_format' => 'Начало периода указано неверно.',
            'end.required' => 'Не указан конец периода.',
            'end.date_format' => 'Конец периода указан неверно.',
            'end.after_or_equal' => 'Конец периода раньше его начала.',
        ]);

        // Загруженный файл — другой источник: продаж по магазинам в нём нет, и подставлять витрину нельзя.
        $user = $request->user();
        $scope = DrilldownAccess::scope($user);

        if ($user !== null && $activeSource->hasActiveDataset($user)) {
            return response()->json([
                'message' => 'Сейчас выбран загруженный файл: продажи по магазинам доступны только для данных подключённой базы.',
            ], 409);
        }

        try {
            // Менеджер видит продажи только по закреплённым за ним категориям и только по магазинам своей области:
            // товар чужой категории окно показывает пустым, как несуществующий, а чужие магазины в перечень не попадают.
            $result = AccessScope::run(
                $scope,
                fn (): array => $breakdown->for($validated['product'], $validated['start'], $validated['end']),
            );
        } catch (DataSourceUnavailableException) {
            return response()->json([
                'message' => 'Источник данных временно недоступен. Повторите попытку позже.',
            ], 503);
        }

        $first = null;
        $last = null;

        try {
            $bounds = $freshness->probe();
            $first = is_string($bounds['sales_first_date'] ?? null) ? substr($bounds['sales_first_date'], 0, 10) : null;
            $last = is_string($bounds['sales_last_date'] ?? null) ? substr($bounds['sales_last_date'], 0, 10) : null;
        } catch (\Throwable) {
            // Границ витрины нет — окно покажет период без пометок о покрытии данными.
        }

        return response()->json([
            ...$result,
            'scope' => DrilldownAccess::describe($scope),
            'currency' => Currency::connectedSymbol(),
            'data_first' => $first,
            'data_last' => $last,
            'method' => 'Как получено: суммы по строкам продаж витрины подключённой базы; товар отобран по точному наименованию; '
                .'«Чеков» — число различных документов продажи; доля — выручка магазина по этому товару, делённая на выручку товара по всем магазинам. '
                .'Маржа — по строкам с известной себестоимостью. Звёздочка у маржи: у части продаж магазина себестоимости в данных нет (или она ничтожна), эти строки в маржу не вошли.',
        ]);
    }
}
