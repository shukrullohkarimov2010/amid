<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Document;
use App\Models\QueryLog;
use App\Models\User;
use App\Services\Chat\ConversationService;
use App\Support\QuerySources;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Страницы «Рабочее место» и «Аналитика» показывают то, что лежит в журнале запросов, и ничего сверх этого.
 *
 * Цифры, графики, кольцо источников и таблица обращений собираются из `query_logs` и `documents`. Пустая база даёт честные
 * «нет данных», выбранный период меняет окно, а доли источников всегда дают в сумме ровно сто процентов.
 */
class OverviewPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Carbon::setTestNow('2026-12-17 14:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['name' => 'Фарид']);
        $user->assignRole('admin');

        return $user;
    }

    private function log(User $user, string $source, int $ms, string $at, string $query = 'Продажи за ноябрь'): void
    {
        $log = new QueryLog(['user_id' => $user->id, 'query' => $query, 'response' => 'ответ', 'source' => $source, 'execution_time_ms' => $ms]);
        $log->created_at = Carbon::parse($at);
        $log->save();
    }

    public function test_an_empty_journal_gives_honest_empty_pages(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('analytics'))
            ->assertOk()
            ->assertSee('Пока нечего показывать')
            ->assertDontSee('Источники ответов');

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Добрый вечер, Фарид!')
            ->assertSee('Диалогов пока нет');
    }

    public function test_the_dashboard_counts_the_week_from_the_journal(): void
    {
        $admin = $this->admin();
        $this->log($admin, 'llm', 2000, '2026-12-17 09:00:00');
        $this->log($admin, 'cache', 1000, '2026-12-16 10:00:00');
        $this->log($admin, 'cache', 3000, '2026-12-15 10:00:00');
        $this->log($admin, 'llm', 9999, '2026-12-01 10:00:00');

        $response = $this->actingAs($admin)->get(route('dashboard'))->assertOk();

        $response->assertViewHas('week', fn (array $week): bool => $week['total'] === 3
            && $week['average_time'] === 2000
            && $week['cache_rate'] === 67
            && $week['queries'] === [0, 0, 0, 0, 1, 1, 1]
            && $week['time'][3] === null);
        $response->assertSee('Запросов за неделю');
        // На телефоне показатели стоят по два в ряд: за это отвечают классы из resources/css/app.css.
        $response->assertSee('h-home', false)->assertSee('h-kpis', false);
    }

    public function test_the_analytics_period_is_chosen_in_the_link_and_unknown_values_fall_back(): void
    {
        $admin = $this->admin();
        $this->log($admin, 'llm', 1000, '2026-12-17 09:00:00');
        $this->log($admin, 'llm', 1000, '2026-12-08 09:00:00');

        $this->actingAs($admin)->get(route('analytics'))->assertViewHas('days', 7)
            ->assertViewHas('dailyQueries', fn ($days): bool => $days->count() === 7 && $days->sum('total') === 1);
        $this->actingAs($admin)->get(route('analytics', ['days' => 14]))->assertViewHas('days', 14)
            ->assertViewHas('dailyQueries', fn ($days): bool => $days->count() === 14 && $days->sum('total') === 2);
        $this->actingAs($admin)->get(route('analytics', ['days' => 30]))->assertViewHas('days', 30);
        $this->actingAs($admin)->get(route('analytics', ['days' => 5]))->assertViewHas('days', 7);
        $this->actingAs($admin)->get(route('analytics', ['days' => 'всё']))->assertViewHas('days', 7);
    }

    public function test_sources_are_counted_over_the_whole_period_and_the_table_names_the_author(): void
    {
        $admin = $this->admin();
        $other = User::factory()->create(['name' => 'Алина Сафина']);
        $other->assignRole('marketer');

        foreach (range(1, 6) as $i) {
            $this->log($admin, 'llm', 1500, '2026-12-1'.(($i % 3) + 4).' 10:00:00');
        }
        foreach (range(1, 3) as $i) {
            $this->log($other, 'cache', 900, '2026-12-16 11:0'.$i.':00', 'Остатки бытовой химии');
        }
        $this->log($other, 'clarification', 800, '2026-12-17 12:00:00');

        $response = $this->actingAs($admin)->get(route('analytics'))->assertOk();

        $response->assertViewHas('sources', fn ($sources): bool => $sources->all() === ['llm' => 6, 'cache' => 3, 'clarification' => 1]);
        $response->assertSee('Алина Сафина')->assertSee('Фарид')->assertSee('Остатки бытовой химии');
        $response->assertSee('Из кэша')->assertSee('Ответ модели');
        $response->assertSee('<option value="14"', false)->assertSee('<option value="30"', false);
    }

    public function test_source_shares_always_add_up_to_one_hundred_percent(): void
    {
        $html = view('components.page.donut', ['items' => [
            ['label' => 'А', 'value' => 1, 'color' => '#111111'],
            ['label' => 'Б', 'value' => 1, 'color' => '#222222'],
            ['label' => 'В', 'value' => 1, 'color' => '#333333'],
        ]])->render();

        preg_match_all('/donut-share">(\d+)%/', $html, $found);

        $this->assertSame(100, array_sum(array_map('intval', $found[1])));
        $this->assertStringContainsString('>3<', $html);
        $this->assertStringContainsString('ответа', $html);
    }

    public function test_a_known_source_has_a_label_and_an_unknown_code_is_never_shown(): void
    {
        $this->assertSame('Из кэша', QuerySources::label('cache'));
        $this->assertSame('Другое', QuerySources::label('brand_new_source'));
        $this->assertSame('#9aa59a', QuerySources::color('brand_new_source'));
    }

    public function test_documents_are_counted_in_the_kpi(): void
    {
        $admin = $this->admin();
        foreach ([1, 2] as $i) {
            Document::query()->create(['title' => 'Документ '.$i, 'content' => 'Текст', 'category' => 'Общее']);
        }

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('Документов');
        $this->actingAs($admin)->get(route('analytics'))->assertOk()->assertViewHas('metrics', fn (array $m): bool => $m['indexed_documents'] === 2);
    }

    public function test_the_pages_show_the_history_of_the_ordinary_chat(): void
    {
        $admin = $this->admin();
        $conversation = Conversation::factory()->create(['user_id' => $admin->id]);
        $service = app(ConversationService::class);
        $service->append($conversation, $admin, 'user', 'Какие остатки по магазинам?');
        $service->append($conversation, $admin, 'assistant', 'Ответ', ['source' => 'llm', 'execution_time_ms' => 4200]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('Какие остатки по магазинам?')
            ->assertViewHas('week', fn (array $week): bool => $week['total'] === 1 && $week['average_time'] === 4200);

        $this->actingAs($admin)->get(route('analytics'))->assertOk()
            ->assertSee('Какие остатки по магазинам?')
            ->assertSee('Источники ответов')
            ->assertSee('4,2 с');
    }

    /**
     * Сервер живёт по Гринвичу, а люди — по Душанбе (на пять часов позже): приветствие и дата берутся по их часам.
     */
    public function test_the_greeting_and_the_date_follow_the_company_clock(): void
    {
        $this->actingAs($this->admin());

        // 16:40 по Гринвичу — в Душанбе уже 21:40.
        Carbon::setTestNow('2026-12-22 16:40:00');
        $this->get(route('dashboard'))->assertSee('Добрый вечер, Фарид!')->assertSee('22 декабря 2026');

        // 20:30 по Гринвичу — в Душанбе 01:30 следующих суток.
        Carbon::setTestNow('2026-12-22 20:30:00');
        $this->get(route('dashboard'))->assertSee('Доброй ночи, Фарид!')->assertSee('23 декабря 2026');
    }

    public function test_a_question_asked_after_local_midnight_counts_as_today(): void
    {
        $admin = $this->admin();
        Carbon::setTestNow('2026-12-22 21:00:00'); // в Душанбе 23 декабря, 02:00
        $this->log($admin, 'llm', 1000, '2026-12-22 19:30:00', 'Ночной вопрос'); // 00:30 23-го
        $this->log($admin, 'llm', 1000, '2026-12-22 18:00:00', 'Вечерний вопрос'); // 23:00 22-го

        $this->actingAs($admin)->get(route('analytics'))
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['total_queries'] === 1);

        $this->get(route('dashboard'))
            ->assertViewHas('stats', fn (array $stats): bool => $stats['total_queries_today'] === 1)
            ->assertSee('Сегодня, 00:30')
            ->assertSee('Вчера, 23:00');
    }
}
