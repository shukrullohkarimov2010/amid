<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Блок «Группы данных» на странице подключения к 1С: показывает снимок из кэша и не ходит в витрину, пока она не отвечала.
 */
class OneCGroupsBlockTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));

        return $user;
    }

    public function test_without_a_snapshot_the_block_says_the_check_has_not_run(): void
    {
        Cache::flush();

        $this->actingAs($this->admin())->get(route('one-c.index'))
            ->assertOk()
            ->assertSee('Группы данных')
            ->assertSee('Проверка ещё не выполнялась');
    }

    public function test_a_cached_snapshot_is_shown_with_states_and_missing_tables(): void
    {
        Cache::put('semantic.table_groups', [
            'checked_at' => '2026-12-18 10:30:00',
            'groups' => [
                ['id' => 'sales', 'label' => 'Продажи и покупатели', 'description' => 'Чеки и строки продаж.', 'state' => 'partial', 'present' => 1, 'total' => 2, 'tables' => [
                    ['name' => 'sales', 'label' => 'Продажи', 'state' => 'present', 'rows' => 10, 'last_date' => '2026-12-10'],
                    ['name' => 'cash_shifts', 'label' => 'Кассовые смены', 'state' => 'absent', 'rows' => null, 'last_date' => null],
                ]],
                ['id' => 'accounting', 'label' => 'Бухгалтерия', 'description' => 'Проводки.', 'state' => 'unknown', 'present' => 0, 'total' => 1, 'tables' => [
                    ['name' => 'ledger', 'label' => 'Главная книга', 'state' => 'unknown', 'rows' => null, 'last_date' => null],
                ]],
            ],
        ]);

        $this->actingAs($this->admin())->get(route('one-c.index'))
            ->assertOk()
            ->assertSee('Продажи и покупатели')
            ->assertSee('Есть частично')
            ->assertSee('1 из 2 таблиц')
            ->assertSee('Нет в витрине: Кассовые смены.')
            ->assertSee('Не проверено')
            ->assertSee('таблиц не проверено: 1')
            // Отметка записана по Гринвичу, а показывается по часам компании (Душанбе, +5).
            ->assertSee('Проверено 18.12.2026 15:30');
    }

    public function test_a_non_admin_does_not_see_the_page_at_all(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('client'));

        $this->actingAs($user)->get(route('one-c.index'))->assertForbidden();
    }
}
