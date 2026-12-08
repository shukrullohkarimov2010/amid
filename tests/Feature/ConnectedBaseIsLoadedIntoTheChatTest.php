<?php

use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Analytics\ConnectedSource;
use App\Services\Analytics\MartSync;
use App\Services\Analytics\MartSyncLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/**
 * Сохранённое на странице «1С» подключение должно доходить до чата, а не
 * только называться в его шапке: чат отвечает по витрине, и без выгрузки
 * смена базы оставляла прежние цифры под новой подписью.
 */
function adminUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('admin');

    return $user;
}

/**
 * Запуск выгрузки, который считает вызовы и не поднимает процесс.
 */
function fakeLauncher(): MartSyncLauncher
{
    $launcher = new class(app(MartSync::class)) extends MartSyncLauncher
    {
        public int $starts = 0;

        public function start(?string $resumeFrom = null): string
        {
            $this->starts++;

            return 'process';
        }
    };

    app()->instance(MartSyncLauncher::class, $launcher);

    return $launcher;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function settingsForm(array $overrides = []): array
{
    return array_merge([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => 1,
        'mysql_host' => '127.0.0.1',
        'mysql_port' => 3300,
        'mysql_database' => 'one_c_probe',
        'mysql_username' => 'one_c_reader',
        'mysql_password' => 'secret-password',
    ], $overrides);
}

beforeEach(function () {
    config(['one-c-exchange.auto_sync' => true]);
    Cache::flush();
});

test('saving a different database starts the load into the chat', function () {
    $launcher = fakeLauncher();
    $admin = adminUser();

    $this->actingAs($admin)->put(route('one-c.update'), settingsForm());
    expect($launcher->starts)->toBe(1);

    $this->actingAs($admin)->put(route('one-c.update'), settingsForm(['mysql_database' => 'one_c_supermarkets']));
    expect($launcher->starts)->toBe(2);
});

test('saving the same database again does not reload it', function () {
    $launcher = fakeLauncher();
    $admin = adminUser();

    $this->actingAs($admin)->put(route('one-c.update'), settingsForm());
    // Меняется только пароль: данные те же, выгрузка не нужна.
    $this->actingAs($admin)->put(route('one-c.update'), settingsForm(['mysql_password' => 'another-password']));

    expect($launcher->starts)->toBe(1);
});

test('the automatic load can be switched off', function () {
    $launcher = fakeLauncher();
    config(['one-c-exchange.auto_sync' => false]);

    $this->actingAs(adminUser())->put(route('one-c.update'), settingsForm());

    expect($launcher->starts)->toBe(0);
});

test('an administrator can start the load by hand and a client cannot', function () {
    $launcher = fakeLauncher();

    $this->actingAs(adminUser())->put(route('one-c.update'), settingsForm());
    expect($launcher->starts)->toBe(1);

    $this->actingAs(adminUser())->postJson(route('one-c.sync'))->assertStatus(202);
    expect($launcher->starts)->toBe(2);

    $client = User::factory()->create();
    $client->assignRole('client');

    $this->actingAs($client)->postJson(route('one-c.sync'))->assertForbidden();
    expect($launcher->starts)->toBe(2);
});

test('a second load does not start while one is running', function () {
    $launcher = fakeLauncher();
    $this->actingAs(adminUser())->put(route('one-c.update'), settingsForm());

    $sync = app(MartSync::class);
    expect($sync->begin('MySQL · one_c_probe'))->toBeTrue()
        ->and($sync->begin('MySQL · one_c_probe'))->toBeFalse();

    $this->actingAs(adminUser())->postJson(route('one-c.sync'))
        ->assertOk()
        ->assertJsonPath('message', 'Загрузка уже идёт.');

    expect($launcher->starts)->toBe(1);

    $sync->fail('остановлено в тесте');
    expect($sync->isRunning())->toBeFalse();
});

test('a load whose process stopped giving signs of life is shown as stopped and can be restarted', function () {
    $launcher = fakeLauncher();
    $sync = app(MartSync::class);
    $sync->begin('MySQL · one_c_supermarkets');

    // Пульса нет дольше положенного: процесс погиб, не успев сообщить об этом.
    $status = $sync->status();
    Cache::put('mart-sync:status', [...$status, 'heartbeat_at' => now()->subMinutes(30)->toIso8601String(), 'started_at' => now()->subMinutes(40)->toIso8601String()], 3600);

    expect($sync->isRunning())->toBeFalse()
        ->and($sync->isStalled())->toBeTrue();

    OneCSetting::create([
        'base_url' => 'http://localhost/1c/hs', 'test_method' => 'GET', 'verify_ssl' => true, 'sql_driver' => 'mysql',
        'mysql_host' => '127.0.0.1', 'mysql_port' => 3300, 'mysql_database' => 'one_c_supermarkets', 'is_active' => true,
    ]);

    $described = app(ConnectedSource::class)->describe(adminUser());

    expect($described['sync']['state'])->toBe('failed')
        ->and($described['sync']['message'])->toContain('продолжится с того места');

    // Кнопка не отвечает «уже идёт» на выгрузку, которой давно нет.
    $this->actingAs(adminUser())->postJson(route('one-c.sync'))->assertStatus(202);
    expect($launcher->starts)->toBe(1);

    // И следующая выгрузка забирает замок мёртвой.
    expect($sync->begin('MySQL · one_c_supermarkets'))->toBeTrue();
    $sync->fail('остановлено в тесте');
});

test('the chat header reports the progress of the load', function () {
    OneCSetting::create([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'sql_driver' => 'mysql',
        'mysql_host' => '127.0.0.1',
        'mysql_port' => 3300,
        'mysql_database' => 'one_c_supermarkets',
        'is_active' => true,
    ]);

    $sync = app(MartSync::class);
    $sync->begin('MySQL · one_c_supermarkets');
    $sync->progress('продажи: 30 из 730 дней');

    $admin = adminUser();
    $described = app(ConnectedSource::class)->describe($admin);

    expect($described['sync']['state'])->toBe('running')
        ->and($described['sync']['stage'])->toBe('продажи: 30 из 730 дней')
        ->and($described['can_sync'])->toBeTrue();

    $client = User::factory()->create();
    $client->assignRole('client');

    expect(app(ConnectedSource::class)->describe($client)['can_sync'])->toBeFalse();

    $sync->fail('остановлено в тесте');
});

test('a finished load reports that it was checked against the source', function () {
    OneCSetting::create([
        'base_url' => 'http://localhost/1c/hs', 'test_method' => 'GET', 'verify_ssl' => true, 'sql_driver' => 'mysql',
        'mysql_host' => '127.0.0.1', 'mysql_port' => 3300, 'mysql_database' => 'one_c_supermarkets', 'is_active' => true,
    ]);

    $sync = app(MartSync::class);
    $sync->begin('MySQL · one_c_supermarkets');
    $sync->finish(100, 'MySQL · one_c_supermarkets', ['verified' => true, 'summary' => 'Загружено и сверено с источником: 100 продаж.']);

    $described = app(ConnectedSource::class)->describe(adminUser());

    expect($described['sync']['state'])->toBe('done')
        ->and($described['sync']['verified'])->toBeTrue()
        ->and($described['sync']['summary'])->toContain('сверено');
});
