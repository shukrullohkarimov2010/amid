<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\OneCUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Services\Authorization\CategoryScope;
use App\Services\Chat\DepartmentChatService;
use App\Services\Data\OneCEntityResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ChatController extends Controller
{
    public function __construct(
        private readonly DepartmentChatService $chat,
        private readonly OneCEntityResolver $entities,
    ) {}

    public function ask(Request $request): JsonResponse
    {
        $validated = $this->validateRequest($request);
        $user = $request->user();
        $department = $this->departmentFor($user, $validated['department_id'] ?? null);
        $entity = $this->entityFor($user, $validated);

        try {
            return response()->json($this->chat->answer($user, $department, $validated['query'], $entity));
        } catch (OneCUnavailableException $exception) {
            Log::error('1C chat retrieval failed', [
                'user_id' => $user->id,
                'department_id' => $department->id,
                'entity' => $entity,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json(['error' => 'Данные 1С временно недоступны, попробуйте позже.'], 503);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['error' => 'Не удалось обработать запрос чата.'], 502);
        }
    }

    public function stream(Request $request): StreamedResponse
    {
        $validated = $this->validateRequest($request);
        $user = $request->user();
        $department = $this->departmentFor($user, $validated['department_id'] ?? null);
        $entity = $this->entityFor($user, $validated);

        return response()->stream(function () use ($user, $department, $validated, $entity): void {
            try {
                echo 'data: '.json_encode($this->chat->answer($user, $department, $validated['query'], $entity))."\n\n";
            } catch (OneCUnavailableException $exception) {
                Log::error('1C chat retrieval failed', ['user_id' => $user->id, 'exception' => $exception->getMessage()]);
                echo "event: error\ndata: ".json_encode(['error' => 'Данные 1С временно недоступны, попробуйте позже.'])."\n\n";
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @return array{query: string, entity?: string, department_id?: int}
     */
    private function validateRequest(Request $request): array
    {
        return $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:4000'],
            'entity' => ['sometimes', 'string', 'in:stock,sales,documents,employees'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
    }

    /**
     * Остатки и продажи 1С отдаёт по подразделению целиком: отобрать из них закреплённые категории нечем.
     * Пользователю, чьи товарные данные ограничены категориями, они закрыты, как и в основном чате.
     *
     * @param  array{query: string, entity?: string}  $validated
     */
    private function entityFor(User $user, array $validated): string
    {
        $entity = $validated['entity'] ?? $this->entities->detectEntity($validated['query']);

        abort_if(
            in_array($entity, ['stock', 'sales'], true)
                && $user->canAny(['module.analytics', 'module.warehouse', 'module.nomenclature'])
                && CategoryScope::restricts($user),
            403,
            'Остатки и продажи отдела нельзя отобрать по категориям, поэтому при ограничении по категориям они закрыты.',
        );

        return $entity;
    }

    private function departmentFor(mixed $user, ?int $requestedDepartmentId): Department
    {
        $departmentId = $requestedDepartmentId ?? $user->department_id;
        abort_if($departmentId === null, 422, 'Для пользователя не назначен отдел.');

        $department = Department::query()->findOrFail($departmentId);
        Gate::forUser($user)->authorize('view', $department);

        return $department;
    }
}
