<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\Analytics\MartCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Поиск категорий витрины для закрепления за пользователем (страница правки пользователя).
 */
final class CategorySearchController extends Controller
{
    public function __invoke(Request $request, MartCategories $categories): JsonResponse
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        try {
            return response()->json(['categories' => $categories->search((string) ($validated['q'] ?? ''))]);
        } catch (DataSourceUnavailableException) {
            return response()->json(['message' => 'Витрина сейчас недоступна, список категорий получить нельзя.'], 503);
        }
    }
}
