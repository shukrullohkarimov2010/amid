<?php

declare(strict_types=1);

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use Illuminate\Support\Facades\Crypt;

beforeEach(function (): void {
    $this->warehouse = Mockery::mock(ClickHouseService::class);
    app()->instance(ClickHouseService::class, $this->warehouse);
    $this->selection = ['category' => 'Кофе', 'source' => 'nomenclature'];
    $this->endpoint = route('chat.category-products');
});

it('returns distinct items on the requested page, including their precise codes', function (): void {
    $this->warehouse->shouldReceive('readQuery')->once()->andReturnUsing(function (string $sql): array {
        app(ReadOnlyQueryGuard::class)->assertReadOnly($sql);
        expect($sql)->toContain("category = 'Кофе'", 'GROUP BY sku', 'LIMIT 50 OFFSET 50', 'positionCaseInsensitiveUTF8');

        return [['product_count' => '51', 'sku' => '000002', 'item_name' => 'Зёрна', 'item_article' => 'A42', 'item_unit' => 'кг']];
    });
    $user = User::factory()->create()->assignRole('admin');
    $this->actingAs($user)->postJson($this->endpoint, $this->selection + ['page' => 2, 'search' => 'Зёрна'])
        ->assertOk()->assertJsonPath('total', 51)->assertJsonPath('items.0.sku', '000002')
        ->assertJsonPath('items.0.quantity', null)->assertJsonPath('items.0.name', 'Зёрна');
});

it('keeps period, store selection, role and units when drilling into sales', function (): void {
    $user = User::factory()->create()->assignRole('category-manager');
    UserCategory::factory()->create(['user_id' => $user->id, 'category' => 'Кофе']);
    $this->warehouse->shouldReceive('readQuery')->once()->andReturnUsing(function (string $sql): array {
        app(ReadOnlyQueryGuard::class)->assertReadOnly($sql);
        AccessScope::assertScoped($sql);
        expect($sql)->toContain('2026-02-01', '2026-02-28', 'Север', "category IN ('Кофе')", 'sum(quantity)');

        return [['product_count' => 1, 'sku' => '001', 'item_name' => 'Кофе 1', 'item_article' => '', 'item_unit' => 'кг', 'item_quantity' => 0]];
    });
    $token = Crypt::encryptString(json_encode(['category_source' => 'sales', 'filters' => [
        ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Север'],
    ]], JSON_THROW_ON_ERROR));
    $this->actingAs($user)->postJson($this->endpoint, ['category' => 'Кофе', 'source' => 'sales',
        'start' => '2026-02-01', 'end' => '2026-02-28', 'selection' => $token])
        ->assertOk()->assertJsonPath('items.0.quantity', 0)->assertJsonPath('items.0.unit', 'кг');
});

it('refuses inaccessible categories and invalid selections before the query', function (): void {
    $this->warehouse->shouldNotReceive('readQuery');
    $this->postJson($this->endpoint, $this->selection)->assertUnauthorized();
    $user = User::factory()->create()->assignRole('category-manager');
    UserCategory::factory()->create(['user_id' => $user->id, 'category' => 'Чай']);
    $this->actingAs($user)->postJson($this->endpoint, $this->selection)->assertForbidden();
    $this->actingAs(User::factory()->create()->assignRole('client'))->postJson($this->endpoint, $this->selection)->assertForbidden();
    $this->actingAs(User::factory()->create()->assignRole('admin'));
    $this->postJson($this->endpoint, $this->selection + ['page' => 0])->assertUnprocessable();
    $this->postJson($this->endpoint, $this->selection + ['selection' => 'not-signed'])->assertUnprocessable();
    $this->postJson($this->endpoint, ['category' => 'Кофе', 'source' => 'users'])->assertUnprocessable();
});

it('does not present a warehouse outage as a category without products', function (): void {
    $this->warehouse->shouldReceive('readQuery')->once()->andThrow(new DataSourceUnavailableException('offline'));
    $this->actingAs(User::factory()->create()->assignRole('admin'))->postJson($this->endpoint, $this->selection)->assertStatus(503);
});

it('retains catalogue filters in addition to the category on page requests', function (): void {
    $this->warehouse->shouldReceive('readQuery')->once()->andReturnUsing(function (string $sql): array {
        expect($sql)->toContain("category = 'Кофе'", 'is_active = 1');

        return [];
    });
    $selection = Crypt::encryptString(json_encode(['category_source' => 'nomenclature', 'filters' => [
        ['column' => 'is_active', 'operator' => 'eq', 'value' => 1],
    ]], JSON_THROW_ON_ERROR));
    $this->actingAs(User::factory()->create()->assignRole('admin'))
        ->postJson($this->endpoint, $this->selection + ['selection' => $selection])
        ->assertOk()->assertJsonPath('total', 0);
});
