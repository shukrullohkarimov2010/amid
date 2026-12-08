<?php

use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Analytics\ConnectedSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function connectedSettings(array $overrides = []): OneCSetting
{
    return OneCSetting::create(array_merge([
        'base_url' => 'http://onec.example.test/storeai/hs',
        'username' => 'reader',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'password' => 'секрет-один-с',
        'is_active' => true,
        'sql_driver' => 'mysql',
        'mysql_host' => '10.1.2.3',
        'mysql_port' => 3300,
        'mysql_database' => 'one_c_supermarkets',
        'mysql_username' => 'root',
        'mysql_password' => 'секрет-базы',
    ], $overrides));
}

function sourceWithMart(?array $recorded): ConnectedSource
{
    // Отметка происхождения читается через кэш: кладём её туда, а не подменяем класс.
    Cache::put('analytics:mart-origin', $recorded ?? ['finished_at' => '', 'base_url' => '', 'sales_rows' => 0], 60);

    return app(ConnectedSource::class);
}

test('the label names the database type and its name', function () {
    connectedSettings();

    $described = sourceWithMart(null)->describe(User::factory()->create());

    expect($described['configured'])->toBeTrue()
        ->and($described['label'])->toBe('MySQL / MariaDB · one_c_supermarkets')
        ->and($described['connections'])->toHaveCount(2)
        ->and($described['connections'][1]['type'])->toBe('1С');
});

test('only an administrator sees the server address and nobody sees a password', function () {
    connectedSettings();

    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $client = User::factory()->create();
    $client->assignRole('client');

    $forAdmin = sourceWithMart(null)->describe($admin);
    $forClient = sourceWithMart(null)->describe($client);

    expect($forAdmin['connections'][0]['server'])->toBe('10.1.2.3:3300')
        ->and($forClient['connections'][0]['server'])->toBeNull();

    $json = json_encode([$forAdmin, $forClient], JSON_UNESCAPED_UNICODE);

    expect($json)->not->toContain('секрет')->not->toContain('root')->not->toContain('reader');
});

test('a mart exported from another database is reported as a mismatch', function () {
    connectedSettings();

    $described = sourceWithMart(
        ['finished_at' => '2026-09-01 09:32:58', 'base_url' => 'mysql://127.0.0.1:3300/one_c_probe', 'sales_rows' => 2],
    )->describe(User::factory()->create());

    expect($described['mismatched'])->toBeTrue()
        ->and($described['mart']['name'])->toBe('one_c_probe')
        ->and($described['mart']['type'])->toBe('MySQL / MariaDB')
        ->and($described['mart']['server'])->toBeNull();
});

test('without any settings the chat says the base is not connected', function () {
    config(['services.one_c.base_url' => '']);

    $described = sourceWithMart(null)->describe(User::factory()->create());

    expect($described['configured'])->toBeFalse()
        ->and($described['label'])->toBe('База не подключена');
});

test('the datasets endpoint carries the connected source for the header', function () {
    connectedSettings();

    $user = User::factory()->create();
    $user->assignRole('client');

    $this->actingAs($user)
        ->getJson('/chat/datasets')
        ->assertOk()
        ->assertJsonPath('connected.label', 'MySQL / MariaDB · one_c_supermarkets')
        ->assertJsonPath('connected.connections.0.server', null);
});
