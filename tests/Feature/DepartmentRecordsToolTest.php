<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Services\Tools\DepartmentRecordsTool;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Документы и сотрудники подразделений.
 *
 * Проверяется прежде всего разграничение: право manage_documents решает,
 * положены ли роли документы вообще, а политика подразделения — чьи именно.
 * Ошибка здесь означала бы, что кадровые данные чужого отдела попали
 * в контекст модели, а оттуда в ответ.
 */
class DepartmentRecordsToolTest extends TestCase
{
    use RefreshDatabase;

    private function tool(): DepartmentRecordsTool
    {
        $tool = app(ToolRegistry::class)->get('department_records');

        $this->assertInstanceOf(DepartmentRecordsTool::class, $tool);

        return $tool;
    }

    private function department(string $externalId, string $name): Department
    {
        return Department::query()->create(['external_1c_id' => $externalId, 'name' => $name]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function fakeOneC(array $records): void
    {
        Http::fake(fn () => Http::response(['value' => $records]));
    }

    public function test_a_role_without_the_permission_never_gets_the_tool(): void
    {
        $client = User::factory()->create();
        $client->assignRole('client');

        $this->assertFalse($this->tool()->authorized($client));
        $this->assertArrayNotHasKey(
            'department_records',
            app(ToolRegistry::class)->getAuthorizedTools($client),
        );
    }

    public function test_records_of_a_foreign_department_are_refused_without_touching_1c(): void
    {
        $own = $this->department('own-1c', 'Свежие продукты');
        $foreign = $this->department('foreign-1c', 'Бытовая химия');

        $manager = User::factory()->create(['department_id' => $own->id]);
        $manager->assignRole('category-manager');

        Http::fake();

        $result = $this->tool()->execute([
            'action' => 'records',
            'entity' => 'employees',
            'department' => $foreign->name,
        ], $manager);

        $this->assertFalse($result['success']);
        $this->assertSame('forbidden', $result['code']);

        // Отказ обязан наступать до запроса: иначе данные чужого отдела
        // уже получены, и утечка зависит от аккуратности кода ниже.
        Http::assertNothingSent();
    }

    public function test_it_returns_records_of_the_own_department(): void
    {
        $own = $this->department('own-1c', 'Свежие продукты');

        $manager = User::factory()->create(['department_id' => $own->id]);
        $manager->assignRole('category-manager');

        $this->fakeOneC([
            ['Number' => 'СЧ-001', 'Date' => '2026-07-14', 'Amount' => 15400.5],
            ['Number' => 'СЧ-002', 'Date' => '2026-07-15', 'Amount' => 2300.0],
        ]);

        $result = $this->tool()->execute([
            'action' => 'records',
            'entity' => 'documents',
            'department' => 'свежие продукты',
        ], $manager);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(2, $result['data']['returned']);
        $this->assertSame('СЧ-001', $result['data']['records'][0]['Number']);

        Http::assertSent(fn (Request $request): bool => str_contains(
            (string) ($request->data()['$filter'] ?? ''),
            "guid'own-1c'",
        ));
    }

    /**
     * Остатки и продажи закрыты намеренно: для них есть инструменты
     * с разобранными полями и посчитанными итогами.
     */
    public function test_only_documents_and_employees_are_available(): void
    {
        $own = $this->department('own-1c', 'Свежие продукты');

        $manager = User::factory()->create(['department_id' => $own->id]);
        $manager->assignRole('category-manager');

        Http::fake();

        $result = $this->tool()->execute([
            'action' => 'records',
            'entity' => 'stock',
            'department' => $own->name,
        ], $manager);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        Http::assertNothingSent();
    }

    public function test_an_unknown_department_is_reported_instead_of_guessed(): void
    {
        $own = $this->department('own-1c', 'Свежие продукты');

        $manager = User::factory()->create(['department_id' => $own->id]);
        $manager->assignRole('category-manager');

        Http::fake();

        $result = $this->tool()->execute([
            'action' => 'records',
            'entity' => 'documents',
            'department' => 'Отдел, которого нет',
        ], $manager);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        Http::assertNothingSent();
    }

    public function test_the_department_list_shows_only_accessible_departments(): void
    {
        $own = $this->department('own-1c', 'Свежие продукты');
        $this->department('foreign-1c', 'Бытовая химия');

        $manager = User::factory()->create(['department_id' => $own->id]);
        $manager->assignRole('category-manager');

        $result = $this->tool()->execute(['action' => 'departments'], $manager);

        $this->assertTrue($result['success']);
        $this->assertSame(['Свежие продукты'], array_column($result['data']['departments'], 'name'));
    }

    /**
     * Пустой справочник — это не отказ в доступе.
     *
     * Пока подразделения не выгружены из 1С, инструмент отвечал «ни одно
     * подразделение вам не доступно», и администратор шёл разбираться
     * с правами, которых ему хватало.
     */
    public function test_an_empty_directory_is_not_reported_as_a_permission_problem(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $result = $this->tool()->execute(['action' => 'departments'], $admin);

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['data']['count']);
        $this->assertStringContainsString('не выполнялась', $result['data']['conclusion']);
        $this->assertStringNotContainsString('не доступно', mb_strtolower($result['data']['conclusion']));
        $this->assertStringContainsString('не ограничение доступа', mb_strtolower($result['data']['conclusion']));
    }

    public function test_an_administrator_sees_every_department(): void
    {
        $this->department('own-1c', 'Свежие продукты');
        $this->department('foreign-1c', 'Бытовая химия');

        $admin = User::factory()->create(['department_id' => null]);
        $admin->assignRole('admin');

        $result = $this->tool()->execute(['action' => 'departments'], $admin);

        $this->assertSame(2, $result['data']['count']);
    }
}
