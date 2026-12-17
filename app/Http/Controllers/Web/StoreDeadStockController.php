<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\StoreDeadStockBreakdown;
use App\Services\Analytics\VirtualStockRule;
use App\Services\Authorization\AccessScope;
use App\Services\Charts\DrilldownAccess;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Uploads\ActiveSourceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Окно «что залежалось» для строки магазина или склада в таблице залежавшегося.
 *
 * Клиент присылает точное название магазина и период панели; перечень считает витрина запросом, а не языковая модель,
 * поэтому окно не расходится ни с базой, ни с таблицей, из которой открыто. Только чтение. Доступ — тот же, что у
 * инструмента аналитики запасов: право «Остатки и склады» и его ограничение по категориям; сверх того — область
 * пользователя по магазинам (`AccessScope`, контракт C2): магазин вне области не открывается совсем (403), а не
 * показывается пустым.
 */
final class StoreDeadStockController extends Controller
{
    /**
     * Ответ пользователю без закреплённых категорий; та же формулировка, что у отказа чата (AgentService).
     */
    private const NO_CATEGORIES_MESSAGE = 'За вами не закреплено ни одной категории, поэтому данные магазина вам не доступны. '
        .'Это не значит, что продаж нет. Попросите администратора закрепить за вами категории.';

    public function __invoke(
        Request $request,
        StoreDeadStockBreakdown $breakdown,
        InventoryAnalyticsTool $inventory,
        ActiveSourceResolver $activeSource,
        DataFreshnessProbe $freshness,
        VirtualStockRule $virtualStock,
    ): JsonResponse {
        $validated = $request->validate([
            'store' => ['required', 'string', 'max:500'],
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ], [
            'store.required' => 'Не указан магазин.',
            'store.max' => 'Название магазина слишком длинное.',
            'start.required' => 'Не указано начало периода.',
            'start.date_format' => 'Начало периода указано неверно.',
            'end.required' => 'Не указан конец периода.',
            'end.date_format' => 'Конец периода указан неверно.',
            'end.after_or_equal' => 'Конец периода раньше его начала.',
        ]);

        $user = $request->user();

        if (! $inventory->authorized($user)) {
            return response()->json(['message' => 'Нет доступа к остаткам и складам.'], 403);
        }

        // Менеджер категорий видит остатки и продажи магазина только по закреплённым за ним категориям. Без
        // закреплённых категорий окно не открывается: пустой перечень читался бы как «залежавшегося нет».
        $categories = $inventory->allowedCategories($user);

        if ($categories === []) {
            return response()->json(['message' => self::NO_CATEGORIES_MESSAGE], 403);
        }

        $scope = DrilldownAccess::scope($user, $categories);

        if (! DrilldownAccess::storeAllowed($scope, $validated['store'])) {
            return response()->json(['message' => DrilldownAccess::OUTSIDE_STORES_MESSAGE], 403);
        }

        // Загруженный файл — другой источник: остатков по магазинам в нём нет, и подставлять витрину нельзя.
        if ($user !== null && $activeSource->hasActiveDataset($user)) {
            return response()->json([
                'message' => 'Сейчас выбран загруженный файл: остатки по магазинам доступны только для данных подключённой базы.',
            ], 409);
        }

        try {
            $result = AccessScope::run(
                $scope,
                fn (): array => $breakdown->for($validated['store'], $validated['start'], $validated['end']),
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
            'data_first' => $first,
            'data_last' => $last,
            'method' => 'Как получено: остаток — на текущий момент (в витрине нет истории остатков), доступный остаток — остаток минус резерв. '
                .'В список попадают товары, которые за выбранный период не продавались НИ В ОДНОМ магазине сети, а здесь лежат. '
                .'Стоимость — по учётной себестоимости 1С на сегодня (у ни разу не продававшегося товара цены продажи нет); где себестоимости в источнике нет, показано «нет себестоимости». '
                .'Сверху — то, что стоит дороже, затем по остатку. Количество — в штуках и килограммах вместе: весовой и штучный товар несопоставимы. '
                .'Условный остаток 1С по собственному производству в список не входит: '.$virtualStock->ruleText().'; сколько его исключено в этом магазине, указано в итогах окна.',
        ]);
    }
}
