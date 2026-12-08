<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Llm\LlmRouter;
use Illuminate\Http\JsonResponse;

/**
 * Модели, из которых пользователь выбирает в шапке чата.
 *
 * Отдаются только вид (локальная / облачная) и название модели — ключи и адреса сюда не попадают.
 * Облачная модель в списке есть, лишь когда для неё задан ключ.
 */
final class LlmChoicesController extends Controller
{
    public function __invoke(LlmRouter $llm): JsonResponse
    {
        return response()->json([
            'default' => $llm->defaultId(),
            'choices' => $llm->choices(),
        ]);
    }
}
