<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Monitoring\ProductionReadiness;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReadinessAndHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_the_database_and_nothing_else(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJsonStructure(['status', 'database', 'timestamp'])
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database', 'up');
    }

    public function test_readiness_is_for_administrators_only(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $client = User::factory()->create();
        $client->assignRole('client');
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->getJson('/api/v1/system/readiness')->assertUnauthorized();
        $this->actingAs($client)->getJson('/api/v1/system/readiness')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/v1/system/readiness')
            ->assertOk()
            ->assertJsonStructure(['ok', 'failed', 'warnings', 'checks' => [['id', 'status', 'message']]]);
    }

    public function test_an_unsafe_production_setup_is_reported_as_a_failure(): void
    {
        config([
            'app.debug' => true,
            'session.secure' => false,
            'app.url' => 'http://example.test',
        ]);
        $this->app['env'] = 'production';

        $byId = collect(app(ProductionReadiness::class)->checks())->keyBy('id');

        $this->assertSame('fail', $byId['app_debug']['status']);
        $this->assertSame('fail', $byId['session_cookie_secure']['status']);
        $this->assertSame('fail', $byId['app_url_https']['status']);
    }

    public function test_a_privileged_database_account_is_reported_as_a_failure(): void
    {
        $original = config('database.default');

        try {
            config([
                'database.connections.qa_mysql' => ['driver' => 'mysql', 'username' => 'root', 'database' => 'x'],
                'database.default' => 'qa_mysql',
            ]);

            $check = collect(app(ProductionReadiness::class)->checks())->firstWhere('id', 'database_user');

            $this->assertSame('fail', $check['status']);
            $this->assertStringContainsString('root', $check['message']);

            config(['database.connections.qa_mysql.username' => 'amid_app']);

            $this->assertSame('ok', collect(app(ProductionReadiness::class)->checks())->firstWhere('id', 'database_user')['status']);
        } finally {
            config(['database.default' => $original]);
        }
    }

    public function test_the_report_never_contains_secret_values(): void
    {
        config(['app.key' => 'base64:SECRETKEYVALUE', 'services.openai.api_key' => 'sk-secret-value', 'services.llm.driver' => 'openai']);

        $report = json_encode(app(ProductionReadiness::class)->summary());

        $this->assertStringNotContainsString('SECRETKEYVALUE', (string) $report);
        $this->assertStringNotContainsString('sk-secret-value', (string) $report);
    }

    public function test_every_response_carries_the_security_headers(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('Strict-Transport-Security');

        $this->getJson('/api/v1/health')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_hsts_is_sent_only_over_https_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    }
}
