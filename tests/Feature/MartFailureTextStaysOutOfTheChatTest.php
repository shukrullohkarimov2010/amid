<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartRefresher;
use App\Services\Analytics\MartSync;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Текст неудавшейся загрузки витрины — это сообщение исключения ClickHouse: пути сервера, коды, имена схем.
 * Живой случай: баннер в чате показывал пользователю «ClickHouse отклонил вставку (HTTP 500): …
 * filesystem error … ["/var/lib/clickhouse/store/49c/…"]». Обычному человеку он ни к чему и раскрывает
 * устройство сервера: в чат идёт короткая фраза, подробности — в журнал и на страницу «1С» администратора.
 */
final class MartFailureTextStaysOutOfTheChatTest extends TestCase
{
    use RefreshDatabase;

    private const RAW = 'ClickHouse отклонил вставку (HTTP 500): std::exception. Code: 1001, type: std::__1::__fs::filesystem::filesystem_error, '
        .'e.what() = filesystem error: in create_directories: Read-only file system ["/var/lib/clickhouse/store/49c/49c2410"]';

    /** @var list<string> */
    private const LEAKS = ['/var/lib', 'Code: 1001', 'filesystem', 'std::', 'create_directories', 'Read-only', 'HTTP 500', 'ClickHouse отклонил'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $health = $this->createMock(ClickHouseHealthCheck::class);
        $health->method('isAvailable')->willReturn(true);
        $this->app->instance(ClickHouseHealthCheck::class, $health);

        config(['services.one_c.base_url' => 'http://new-server/1c/hs']);

        $warehouse = $this->createMock(ClickHouseService::class);
        $warehouse->method('readQuery')->willReturn([[
            'finished_at' => '2026-10-03 14:15:09',
            'source_base_url' => 'http://old-server/1c/hs',
            'sales_rows' => 100,
        ]]);
        $this->app->instance(ClickHouseService::class, $warehouse);
        $this->app->instance(MartOrigin::class, new MartOrigin($warehouse));

        $sync = app(MartSync::class);
        $sync->begin('test');
        $sync->fail(self::RAW);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function assertNoLeaks(string $body, string $who): void
    {
        foreach (self::LEAKS as $leak) {
            $this->assertStringNotContainsString($leak, $body, "{$who} увидел технический текст: {$leak}");
        }
    }

    public function test_the_chat_banner_never_carries_the_raw_error_text(): void
    {
        foreach (['admin', 'client', 'marketer', 'financial-analyst', 'category-manager'] as $role) {
            $response = $this->actingAs($this->user($role))->getJson(route('chat.source-status'))->assertOk();

            $response->assertJsonPath('state', 'failed');
            $this->assertNoLeaks((string) $response->getContent(), $role);
        }
    }

    public function test_an_ordinary_user_gets_a_short_russian_message(): void
    {
        $response = $this->actingAs($this->user('client'))->getJson(route('chat.source-status'))->assertOk();

        $response->assertJsonPath('title', 'Данные могут быть неактуальны.');
        $response->assertJsonPath('detail', 'Обновление не удалось. Обратитесь к администратору.');
    }

    public function test_the_admin_banner_points_to_the_one_c_page_instead_of_quoting_the_error(): void
    {
        $response = $this->actingAs($this->user('admin'))->getJson(route('chat.source-status'))->assertOk();

        $this->assertStringContainsString('страниц', (string) $response->json('detail'));
        $this->assertStringContainsString('«1С»', (string) $response->json('detail'));
    }

    public function test_the_answer_prefix_does_not_carry_the_raw_error_text(): void
    {
        $origin = app(MartOrigin::class);

        $this->assertNoLeaks((string) $origin->note(true), 'администратор (ответ)');
        $this->assertNoLeaks((string) $origin->note(false), 'пользователь (ответ)');
    }

    public function test_the_chat_datasets_payload_hides_the_error_from_a_non_admin(): void
    {
        $response = $this->actingAs($this->user('client'))->getJson('/chat/datasets')->assertOk();

        $response->assertJsonPath('connected.sync.state', 'failed');
        $response->assertJsonPath('connected.sync.message', MartOrigin::FAILED_PUBLIC_MESSAGE);
        $this->assertNoLeaks((string) $response->getContent(), 'client (datasets)');
    }

    public function test_the_admin_sees_the_details_on_the_one_c_page(): void
    {
        $this->actingAs($this->user('admin'))
            ->getJson(route('one-c.sync-status'))
            ->assertOk()
            ->assertJsonPath('sync.state', 'failed')
            ->assertJsonPath('sync.message', mb_substr(self::RAW, 0, 500));
    }

    public function test_the_one_c_page_status_is_closed_to_other_roles(): void
    {
        $this->actingAs($this->user('client'))->getJson(route('one-c.sync-status'))->assertForbidden();
    }

    public function test_the_full_text_goes_to_the_log(): void
    {
        Log::spy();

        app(MartSync::class)->begin('test');
        app(MartSync::class)->fail(self::RAW);

        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message, array $context = []): bool => ($context['error'] ?? null) === self::RAW,
        )->once();
    }

    public function test_the_last_refresh_failure_text_is_hidden_from_a_non_admin(): void
    {
        Cache::put(MartRefresher::LAST_KEY, ['state' => 'failed', 'message' => self::RAW, 'at' => now()->toIso8601String()], 600);

        $client = $this->actingAs($this->user('client'))->getJson('/chat/datasets')->assertOk();
        $this->assertNoLeaks((string) $client->getContent(), 'client (refresh)');

        $admin = $this->actingAs($this->user('admin'))->getJson('/chat/datasets')->assertOk();
        $admin->assertJsonPath('connected.refresh.last.message', self::RAW);
    }
}
