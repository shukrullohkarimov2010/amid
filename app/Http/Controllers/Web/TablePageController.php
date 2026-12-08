<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\Charts\TablePager;
use App\Services\Uploads\ActiveSourceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Страница таблицы «Все показатели».
 *
 * Клиент присылает ключ таблицы (запрос описан в нём, подписан приложением) и номер страницы; строки и итог
 * страницы считает витрина, без языковой модели. Только чтение.
 */
final class TablePageController extends Controller
{
    public function __invoke(Request $request, TablePager $pager, ActiveSourceResolver $activeSource): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:20000'],
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'token.required' => 'Не указан ключ таблицы.',
            'page.required' => 'Не указана страница.',
            'page.integer' => 'Номер страницы должен быть целым числом.',
            'page.min' => 'Такой страницы нет.',
            'page.max' => 'Такой страницы нет.',
        ]);

        $user = $request->user();

        // Загруженный файл — другой источник: страницы рейтинга витрины к нему не относятся.
        if ($user !== null && $activeSource->hasActiveDataset($user)) {
            return response()->json([
                'message' => 'Сейчас выбран загруженный файл: листать можно только таблицы по данным подключённой базы.',
            ], 409);
        }

        try {
            return response()->json($pager->page($validated['token'], (int) $validated['page'], $user));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (DataSourceUnavailableException) {
            return response()->json([
                'message' => 'Источник данных временно недоступен. Повторите попытку позже.',
            ], 503);
        }
    }
}
