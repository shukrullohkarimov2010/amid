<?php

use App\Models\ChatRequestLog;
use App\Models\Department;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function department(string $externalId, string $name): Department
{
    return Department::query()->create(['external_1c_id' => $externalId, 'name' => $name]);
}

function chatResponses(array $records = []): void
{
    Http::fake([
        '*' => function (Request $request) use ($records) {
            if (str_ends_with($request->url(), '/api/chat')) {
                return Http::response(['message' => ['content' => 'Данных недостаточно.'], 'done_reason' => 'stop']);
            }

            return Http::response(['value' => $records]);
        },
    ]);
}

test('an unauthenticated chat request receives 401', function () {
    $this->postJson('/api/v1/chat/department/ask', ['query' => 'Остатки', 'entity' => 'stock'])
        ->assertUnauthorized();
});

test('a user can only retrieve data for their department', function () {
    $sales = department('sales-1c', 'Sales');
    $finance = department('finance-1c', 'Finance');
    $user = User::factory()->create(['department_id' => $sales->id]);
    $user->assignRole('client');
    chatResponses([['Item' => 'Widget', 'Quantity' => 12]]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Остатки', 'entity' => 'stock'])
        ->assertOk()
        ->assertJsonPath('department_id', $sales->id);

    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request->data()['$filter'] ?? ''), "guid'sales-1c'"));
    expect(ChatRequestLog::query()->count())->toBe(1);

    Http::fake();
    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Остатки', 'entity' => 'stock', 'department_id' => $finance->id])
        ->assertForbidden();

    Http::assertNothingSent();
});

test('an administrator can retrieve data for any department', function () {
    $department = department('operations-1c', 'Operations');
    $admin = User::factory()->create(['department_id' => null]);
    $admin->assignRole('admin');
    chatResponses([['Document' => 'INV-1']]);

    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Документы', 'entity' => 'documents', 'department_id' => $department->id])
        ->assertOk()
        ->assertJsonPath('department_id', $department->id);
});

test('empty 1C data short-circuits without ever calling the LLM', function () {
    $department = department('support-1c', 'Support');
    $user = User::factory()->create(['department_id' => $department->id]);
    $user->assignRole('client');
    chatResponses();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Кто дежурит?', 'entity' => 'employees'])
        ->assertOk()
        ->assertJsonPath('answer', 'По запросу данные отсутствуют.')
        ->assertJsonPath('records_count', 0);

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/chat'));
});

test('the strict prompt and the 1C context are sent when data exists', function () {
    $department = department('support-1c', 'Support');
    $user = User::factory()->create(['department_id' => $department->id]);
    $user->assignRole('client');
    chatResponses([['Employee' => 'Иванов', 'Shift' => 'Ночная']]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Кто дежурит?', 'entity' => 'employees'])
        ->assertOk()
        ->assertJsonPath('answer', 'Данных недостаточно.');

    Http::assertSent(function (Request $request): bool {
        $messages = $request->data()['messages'] ?? [];
        $systemPrompt = $messages[0]['content'] ?? '';

        return str_ends_with($request->url(), '/api/chat')
            && str_contains($systemPrompt, 'Отвечай ТОЛЬКО на основе переданного контекста.')
            && str_contains($systemPrompt, 'ЗАПРЕЩЕНО: выдумывать числа')
            && str_contains($messages[1]['content'] ?? '', 'Иванов')
            && ($request->data()['options']['temperature'] ?? null) === 0.0;
    });
});

test('1C failure prevents an Ollama call and returns a clear error', function () {
    $department = department('warehouse-1c', 'Warehouse');
    $user = User::factory()->create(['department_id' => $department->id]);
    $user->assignRole('client');
    Http::fake(['*' => Http::response([], 503)]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Остатки', 'entity' => 'stock'])
        ->assertStatus(503)
        ->assertJsonPath('error', 'Данные 1С временно недоступны, попробуйте позже.');

    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/chat'));
    $this->assertDatabaseHas('chat_request_logs', ['user_id' => $user->id, 'department_id' => $department->id, 'entity' => 'stock']);
});

test('a category limited user cannot read unfiltered department stock or sales', function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $department = department('buyers-1c', 'Buyers');
    $user = User::factory()->create(['department_id' => $department->id]);
    $user->assignRole('category-manager');
    $user->assignedCategories()->create(['category' => 'Напитки']);
    chatResponses([['Item' => 'Widget', 'Quantity' => 12]]);

    foreach (['ask', 'stream'] as $route) {
        foreach (['stock', 'sales'] as $entity) {
            $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/chat/department/{$route}", ['query' => 'Покажи', 'entity' => $entity])
                ->assertForbidden();
        }

        // Сущность, угаданная по вопросу, проверяется так же, как названная явно.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/chat/department/{$route}", ['query' => 'Остатки'])
            ->assertForbidden();
    }

    Http::assertNothingSent();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/chat/department/ask', ['query' => 'Документы', 'entity' => 'documents'])
        ->assertOk();
});
