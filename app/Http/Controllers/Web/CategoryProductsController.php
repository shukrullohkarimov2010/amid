<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Http\Controllers\Controller;
use App\Services\Analytics\CategoryProducts;
use App\Services\Authorization\AccessScope;
use App\Services\Charts\DrilldownAccess;
use App\Services\Tools\DataDictionaryTool;
use App\Services\Uploads\ActiveSourceResolver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

final class CategoryProductsController extends Controller
{
    public function __invoke(Request $request, CategoryProducts $products, DataDictionaryTool $directory, ActiveSourceResolver $activeSource): JsonResponse
    {
        $user = $request->user();
        abort_unless($directory->authorized($user), 403);
        $input = $request->validate([
            'category' => ['required', 'string', 'max:500'],
            'source' => ['required', 'in:nomenclature,sales,stock'],
            'start' => ['nullable', 'prohibited_unless:source,sales', 'required_with:end', 'date_format:Y-m-d'],
            'end' => ['nullable', 'prohibited_unless:source,sales', 'required_with:start', 'date_format:Y-m-d', 'after_or_equal:start'],
            'page' => ['integer', 'min:1', 'max:100000'],
            'search' => ['nullable', 'string', 'max:100'],
            'selection' => ['nullable', 'string', 'max:65535'],
        ]);
        $scope = DrilldownAccess::scope($user);
        abort_if($scope->stores === [] || ($scope->categories !== null && ! in_array($input['category'], $scope->categories, true)), 403, 'Категория недоступна.');
        if ($activeSource->hasActiveDataset($user)) {
            return response()->json(['message' => 'Выбран файл. Для просмотра товаров вернитесь к витрине.'], 409);
        }

        try {
            $filters = [];
            if (isset($input['selection'])) {
                $payload = json_decode(Crypt::decryptString($input['selection']), true, 512, JSON_THROW_ON_ERROR);
                abort_unless(($payload['category_source'] ?? null) === $input['source'] && is_array($payload['filters'] ?? null), 422);
                $filters = $payload['filters'];
            }
            $result = AccessScope::run($scope, fn (): array => $products->page($input, $filters));
        } catch (DataSourceUnavailableException) {
            return response()->json(['message' => 'Витрина не ответила. Повторите запрос позже.'], 503);
        } catch (DecryptException|\JsonException|\InvalidArgumentException|InvalidAnalyticsQueryException) {
            return response()->json(['message' => 'Уточните отбор или обновите список.'], 422);
        }

        return response()->json($result + ['scope' => DrilldownAccess::describe($scope)])->header('Cache-Control', 'private, no-store');
    }
}
