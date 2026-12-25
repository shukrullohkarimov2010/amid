<?php

declare(strict_types=1);

use App\Contracts\LLMDriver;
use App\Enums\AnswerStatus;
use App\Enums\WorkspaceRole;
use App\Models\RolePermissionCategory;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlChatEngine;
use App\Services\SqlChat\SqlOutcome;
use App\Services\SqlChat\SqlQuestion;
use App\Services\SqlChat\ViewAccess;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;

/**
 * Страница «Роли и права» и то, что после неё может спросить в чате каждая роль.
 */
beforeEach(function (): void {
    $this->seed(RoleAndPermissionSeeder::class);
    // Витрина: ответ на чтение списка категорий и на любой запрос чата.
    Http::fake(fn (Request $request) => str_contains($request->body(), 'in_directory')
        ? Http::response('{"name":"Книга","products":1506}'."\n".'{"name":"Молочка","products":300}'."\n".'{"name":"Яйца сюрприз","products":0}'."\n")
        : Http::response(['meta' => [['name' => 'total', 'type' => 'Float64']], 'data' => [['total' => 5]]]));
});

afterEach(fn () => ViewAccess::actingAs(null));

function person(string $role, string ...$pinned): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    foreach ($pinned as $category) {
        UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
    }

    return $user;
}

/**
 * Что отвечает исполнитель на запрос к представлению: «да», если запрос ушёл в витрину, иначе текст отказа.
 */
function reads(User $user, string $sql): string
{
    test()->actingAs($user);

    try {
        app(SqlExecutor::class)->run(app(SqlValidator::class)->validate($sql), null);
    } catch (SqlAccessDeniedException $e) {
        return $e->getMessage();
    }

    return 'да';
}

const SALES = 'SELECT sum(revenue) AS total FROM sales';
const STOCK = 'SELECT sum(value_at_cost) AS total FROM stock';
const WRITEOFFS = 'SELECT sum(amount) AS total FROM writeoffs';

function form(array $change = []): array
{
    $form = [];

    foreach (WorkspaceRole::cases() as $role) {
        if ($role !== WorkspaceRole::Admin) {
            $form[$role->value] = $change[$role->value] ?? Role::findByName($role->value, 'web')->permissions->pluck('name')->all();
        }
    }

    return ['permissions' => $form];
}

it('opens data to every role exactly as the default permissions say', function (string $role, bool $sales, bool $stock, bool $directory): void {
    $user = person($role, 'Книга');

    expect(reads($user, SALES) === 'да')->toBe($sales)
        ->and(reads($user, STOCK) === 'да')->toBe($stock)
        ->and(reads($user, WRITEOFFS) === 'да')->toBe($stock)
        ->and(ViewAccess::allows($user, ['products']))->toBe($directory);
})->with([
    'администратор' => ['admin', true, true, true],
    'категорийный менеджер' => ['category-manager', true, true, true],
    'заказчик' => ['client', false, false, false],
    'маркетолог' => ['marketer', true, false, false],
    'финансовый аналитик' => ['financial-analyst', true, false, false],
]);

it('follows each switch of the page for every configurable role', function (string $role): void {
    $admin = person('admin');
    $user = person($role, 'Книга');

    foreach (['module.analytics' => SALES, 'module.warehouse' => STOCK] as $permission => $sql) {
        foreach (['module.analytics', 'module.warehouse'] as $only) {
            test()->actingAs($admin)->put(route('admin.roles.update'), form([$role => [$only, 'view_all_categories']]))->assertRedirect(route('admin.roles.index'));
            expect(reads($user->fresh(), $sql) === 'да')->toBe($permission === $only, "{$role}: включено только {$only}, запрос по {$permission}");
        }
    }

    test()->actingAs($admin)->put(route('admin.roles.update'), form([$role => []]));
    expect(reads($user->fresh(), SALES))->toContain('нет права на аналитику')
        ->and(reads($user->fresh(), STOCK))->toContain('нет права на аналитику');

    // Возврат к исходному набору тоже действует сразу.
    test()->actingAs($admin)->post(route('admin.roles.reset', $role))->assertRedirect(route('admin.roles.index'));
    expect(Role::findByName($role)->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(RoleAndPermissionSeeder::defaults()[$role])->sort()->values()->all());
})->with(['category-manager', 'client', 'marketer', 'financial-analyst']);

it('names the switched off section in the refusal', function (): void {
    $marketer = person('marketer');

    expect(reads($marketer, STOCK))->toContain('нет права «Остатки и склады»')
        ->and(fn () => ViewAccess::assert($marketer, ['products'], true))->toThrow(SqlAccessDeniedException::class, '«Номенклатура»');

    // Служебная проверка названий по справочнику и справочник рядом с продажами отдельного права не требуют.
    ViewAccess::assert($marketer, ['products']);
    ViewAccess::assert($marketer, ['sales', 'products'], true);
});

it('keeps the accounting entries for the administrator only', function (): void {
    $sql = 'SELECT sum(expense_net) AS total FROM ledger';

    expect(reads(person('admin'), $sql))->toBe('да');

    foreach (['category-manager', 'client', 'marketer', 'financial-analyst'] as $role) {
        Role::findByName($role)->givePermissionTo(['module.analytics', 'module.warehouse', 'view_all_categories']);
        $user = person($role);

        expect(reads($user, $sql))->toContain('только администратору')
            ->and(ViewAccess::allows($user, ['ledger']))->toBeFalse()
            ->and(ViewAccess::allows($user, ['sales', 'ledger']))->toBeFalse();
    }
});

it('asks for both sections where purchases and transfers are in one table', function (): void {
    $supplies = 'SELECT sum(quantity_pcs) AS total FROM store_supplies';

    expect(reads(person('marketer'), $supplies))->toContain('нет права «Остатки и склады»')
        ->and(reads(person('category-manager', 'Книга'), $supplies))->toBe('да')
        ->and(reads(person('marketer'), 'SELECT sum(shortage_amount) AS total FROM recounts'))->toContain('нет права «Остатки и склады»')
        ->and(reads(person('marketer'), 'SELECT sum(ordered_pcs) AS total FROM supplier_orders'))->toBe('да');
});

it('limits each section by the categories chosen for it', function (): void {
    $user = person('category-manager', 'Книга', 'Молочка');
    RoleCategoryAccess::sync('category-manager', 'module.warehouse', ['Молочка']);

    reads($user, STOCK);
    reads($user, SALES);

    $bodies = Http::recorded()->map(fn (array $pair): string => $pair[0]->body())->values();
    expect($bodies->first(fn (string $body): bool => str_contains($body, 'FROM stock')))->toContain("t.category IN ('Молочка')")->not->toContain('Книга')
        ->and($bodies->first(fn (string $body): bool => str_contains($body, 'FROM sales')))->toContain("t.category IN ('Книга', 'Молочка')");
});

it('says that nothing is opened instead of answering that there is no data', function (): void {
    $manager = person('category-manager');

    expect(fn () => ViewAccess::assert($manager, ['sales'], true, AccessScope::forUser($manager)))
        ->toThrow(SqlAccessDeniedException::class, 'не открыта ни одна категория');
});

/**
 * Ответ движка на вопрос, для которого модель написала запрос к указанному представлению.
 */
function ask(User $user, string $sql): SqlOutcome
{
    $plan = ['interpretation' => 'Всего по данным.', 'sql' => $sql,
        'result_columns' => [['name' => 'total', 'kind' => 'quantity', 'title' => 'Всего', 'source' => null]]];
    app()->instance(LLMDriver::class, new ScriptedLlm([json_encode($plan), json_encode($plan), 'Всего 5.']));
    app()->instance(SemanticCatalog::class, new FakeSqlCatalog);
    app()->instance(SqlExecutor::class, $executor = new FakeSqlExecutor([FakeSqlExecutor::result(['total'], ['Float64'], [['total' => 5]])]));

    $answer = app(SqlChatEngine::class)->answer(new SqlQuestion('Сколько всего на остатках?', $user));
    iterator_to_array($answer);

    return $answer->getReturn();
}

it('answers a stock question only to a role with the stock section', function (): void {
    $refused = ask(person('marketer'), 'SELECT uniqExact(sku) AS total FROM stock');

    expect($refused->status)->toBe(AnswerStatus::Forbidden)
        ->and($refused->content)->toContain('нет права «Остатки и склады»');

    expect(ask(person('category-manager', 'Книга'), 'SELECT uniqExact(sku) AS total FROM stock')->isAnswer())->toBeTrue();
});

it('saves role categories only when they are in the mart', function (): void {
    $admin = person('admin');
    $url = route('admin.roles.categories.update', 'module.warehouse');
    $choose = static fn (string ...$names): array => ['scope' => ['category-manager' => 'selected'], 'categories' => ['category-manager' => $names]];

    $this->actingAs($admin)->put($url, $choose('Книга', 'Выдуманная'))->assertSessionHasErrors('categories');
    expect(RolePermissionCategory::count())->toBe(0);

    // Категория, которая есть в продажах, но не в справочнике товаров, тоже из витрины.
    $this->actingAs($admin)->put($url, $choose('Книга', 'Яйца сюрприз'))->assertRedirect(route('admin.roles.categories', 'module.warehouse'));
    expect(RoleCategoryAccess::forRole('category-manager', 'module.warehouse'))->toEqualCanonicalizing(['Книга', 'Яйца сюрприз']);

    $this->actingAs($admin)->put($url, ['scope' => ['category-manager' => 'all']])->assertRedirect();
    expect(RoleCategoryAccess::forRole('category-manager', 'module.warehouse'))->toBeNull();
});

it('keeps a category that left the mart, marks it and lets the rest be saved', function (): void {
    $admin = person('admin');
    RoleCategoryAccess::sync('category-manager', 'module.analytics', ['Старое название']);

    $this->actingAs($admin)->get(route('admin.roles.index'))->assertOk()->assertSee('в витрине больше нет')->assertSee('Старое название');
    $this->actingAs($admin)->get(route('admin.roles.categories', 'module.analytics'))->assertOk()->assertSee('в витрине больше нет');

    $this->actingAs($admin)->put(route('admin.roles.categories.update', 'module.analytics'), [
        'scope' => ['category-manager' => 'selected'],
        'categories' => ['category-manager' => ['Старое название', 'Книга']],
    ])->assertSessionHasNoErrors();

    expect(RoleCategoryAccess::forRole('category-manager', 'module.analytics'))->toEqualCanonicalizing(['Старое название', 'Книга']);
});

it('does not cut spaces out of a category name', function (): void {
    Cache::put('mart.categories', [['name' => ' Чай  в пакетиках ', 'products' => 1]], 60);

    $this->actingAs(person('admin'))->put(route('admin.roles.categories.update', 'module.analytics'), [
        'scope' => ['marketer' => 'selected'],
        'categories' => ['marketer' => [' Чай  в пакетиках ']],
    ])->assertSessionHasNoErrors();

    expect(RoleCategoryAccess::forRole('marketer', 'module.analytics'))->toBe([' Чай  в пакетиках ']);
});

it('lists every category of the mart, not the largest thirty', function (): void {
    Cache::put('mart.categories', array_map(static fn (int $number): array => ['name' => 'Группа '.$number, 'products' => 1], range(1, 40)), 60);
    $admin = person('admin');

    expect($this->actingAs($admin)->getJson(route('admin.categories.search'))->assertOk()->json('categories'))->toHaveCount(40)
        ->and($this->actingAs($admin)->getJson(route('admin.categories.search', ['q' => 'группа 3']))->json('categories'))->toHaveCount(11);
});

it('opens and closes the other sections with their switches', function (string $role): void {
    $admin = person('admin');
    $user = person($role);
    // Запрос API переключает защиту по умолчанию; в приложении каждый запрос начинается заново.
    $upload = static function () use ($user): int {
        $status = test()->actingAs($user->fresh())->postJson('/api/v1/documents', [])->status();
        auth()->shouldUse('web');

        return $status;
    };

    test()->actingAs($admin)->put(route('admin.roles.update'), form([$role => []]));
    test()->actingAs($user->fresh())->get(route('analytics'))->assertForbidden();
    test()->actingAs($user->fresh())->get(route('db-access.create'))->assertForbidden();
    expect($upload())->toBe(403);

    test()->actingAs($admin)->put(route('admin.roles.update'), form([$role => ['view_analytics', 'request_db_access', 'manage_documents', 'module.knowledge_base']]));
    test()->actingAs($user->fresh())->get(route('analytics'))->assertOk();
    test()->actingAs($user->fresh())->get(route('db-access.create'))->assertOk();
    // Доступ есть: до проверки полей формы запрос доходит.
    expect($upload())->toBe(422);
})->with(['category-manager', 'client', 'marketer', 'financial-analyst']);

it('shows the roles page and the category pages only to the administrator', function (string $role): void {
    $user = person($role);

    foreach (['module.analytics', 'module.nomenclature', 'module.warehouse'] as $permission) {
        $this->actingAs($user)->get(route('admin.roles.categories', $permission))->assertForbidden();
        $this->actingAs($user)->put(route('admin.roles.categories.update', $permission), [])->assertForbidden();
        $this->actingAs(person('admin'))->get(route('admin.roles.categories', $permission))->assertOk()->assertSee('Только выбранные');
    }
})->with(['category-manager', 'client', 'marketer', 'financial-analyst']);

it('offers on the chat start screen only the questions the role may ask', function (string $role, bool $sales, bool $stock): void {
    $page = $this->actingAs(person($role))->get(route('chat'))->assertOk();

    $sales ? $page->assertSee('Какие продажи были за прошлую неделю?') : $page->assertDontSee('Какие продажи были за прошлую неделю?');
    $stock ? $page->assertSee('Какие остатки по товару?') : $page->assertDontSee('Какие остатки по товару?');
})->with([
    ['admin', true, true], ['category-manager', true, true], ['client', false, false], ['marketer', true, false], ['financial-analyst', true, false],
]);
