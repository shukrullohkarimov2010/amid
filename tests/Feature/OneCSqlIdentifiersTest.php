<?php

declare(strict_types=1);

use App\Models\DatabaseAccessRequest;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Data\OneCMysqlProbe;
use Spatie\Permission\Models\Role;

/**
 * Имена базы и пользователя не должны дописывать параметры в строку подключения,
 * а драйвер СУБД не должен сбрасываться при сохранении страницы «1С».
 */
function sqlIdentifiersAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('admin'));

    return $user;
}

/** @return array<string, mixed> */
function sqlIdentifiersPayload(array $overrides = []): array
{
    return array_merge([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => 1,
        'mysql_host' => '127.0.0.1',
        'mysql_database' => 'one_c_probe',
        'mysql_username' => 'one_c_reader',
    ], $overrides);
}

test('the one c page refuses unsafe database and user names', function (array $override, string $field) {
    $this->actingAs(sqlIdentifiersAdmin())
        ->put(route('one-c.update'), sqlIdentifiersPayload($override))
        ->assertSessionHasErrors($field);

    expect(OneCSetting::count())->toBe(0);
})->with([
    'подмена хоста в базе' => [['mysql_database' => 'db;host=evil.test'], 'mysql_database'],
    'точка с запятой в базе' => [['mysql_database' => 'db;'], 'mysql_database'],
    'равно в базе' => [['mysql_database' => 'a=b'], 'mysql_database'],
    'пробел в базе' => [['mysql_database' => 'my db'], 'mysql_database'],
    // Перевод строки в конце срезает TrimStrings; внутри имени он остаётся и отклоняется.
    'перевод строки внутри базы' => [['mysql_database' => "db\nhost=evil"], 'mysql_database'],
    'кавычка в базе' => [['mysql_database' => "db'x"], 'mysql_database'],
    'база длиннее 64' => [['mysql_database' => str_repeat('a', 65)], 'mysql_database'],
    'точка с запятой у пользователя' => [['mysql_username' => 'reader;host=evil'], 'mysql_username'],
    'пробел у пользователя' => [['mysql_username' => 'one c'], 'mysql_username'],
    'пользователь длиннее 128' => [['mysql_username' => str_repeat('u', 129)], 'mysql_username'],
    'подмена хоста' => [['mysql_host' => 'db;host=evil'], 'mysql_host'],
]);

test('the one c page returns 422 for json clients with an injected database name', function () {
    $this->actingAs(sqlIdentifiersAdmin())
        ->putJson(route('one-c.update'), sqlIdentifiersPayload(['mysql_database' => 'db;host=evil.test']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('mysql_database');
});

test('ordinary project names are accepted', function (string $database, string $username) {
    $this->actingAs(sqlIdentifiersAdmin())
        ->put(route('one-c.update'), sqlIdentifiersPayload(['mysql_database' => $database, 'mysql_username' => $username]))
        ->assertSessionHasNoErrors();

    expect(OneCSetting::getActive()->mysql_database)->toBe($database)
        ->and(OneCSetting::getActive()->mysql_username)->toBe($username);
})->with([
    ['amid-ai', 'one_c_reader'],
    ['distributor_warehouse_test', 'one_c_reader'],
    ['Exchange.DB$1', 'amid-reader'],
    [str_repeat('d', 64), str_repeat('u', 128)],
]);

test('the one c page keeps the driver of the current version', function () {
    $admin = sqlIdentifiersAdmin();

    OneCSetting::create([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'sql_driver' => 'pgsql',
        'mysql_host' => '10.0.0.5',
        'mysql_port' => 5432,
        'mysql_database' => 'trade',
        'is_active' => true,
    ]);

    // Форма драйвер не передаёт.
    $this->actingAs($admin)
        ->put(route('one-c.update'), sqlIdentifiersPayload(['mysql_host' => '10.0.0.5', 'mysql_port' => 5432, 'mysql_database' => 'trade']))
        ->assertSessionHasNoErrors();

    expect(OneCSetting::getActive()->sqlDriver())->toBe('pgsql')
        ->and(OneCSetting::count())->toBe(2);

    // Явно выбранный драйвер из закрытого списка сохраняется.
    $this->actingAs($admin)
        ->put(route('one-c.update'), sqlIdentifiersPayload(['sql_driver' => 'sqlsrv']))
        ->assertSessionHasNoErrors();

    expect(OneCSetting::getActive()->sqlDriver())->toBe('sqlsrv');

    $this->actingAs($admin)
        ->put(route('one-c.update'), sqlIdentifiersPayload(['sql_driver' => 'oracle']))
        ->assertSessionHasErrors('sql_driver');
});

test('the driver defaults to mysql when no version exists', function () {
    $this->actingAs(sqlIdentifiersAdmin())
        ->put(route('one-c.update'), sqlIdentifiersPayload())
        ->assertSessionHasNoErrors();

    expect(OneCSetting::getActive()->sqlDriver())->toBe('mysql');
});

test('the probe refuses a connection string with injected parameters', function (string $host, string $database) {
    $settings = OneCSetting::create([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'mysql_host' => $host,
        'mysql_database' => $database,
        'is_active' => true,
    ]);

    $probe = app(OneCMysqlProbe::class);
    $result = $probe->probe($settings);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('недопустимые символы');

    // Остальные читающие пути закрыты так же: до СУБД дело не доходит.
    expect(fn () => $probe->columns($settings, 'T'))->toThrow(InvalidArgumentException::class);
})->with([
    'подмена хоста в базе' => ['127.0.0.1', 'db;host=evil'],
    'равно в базе' => ['127.0.0.1', 'a=b'],
    'пробел в базе' => ['127.0.0.1', 'my db'],
    'слишком длинная база' => ['127.0.0.1', str_repeat('a', 65)],
    'точка с запятой в хосте' => ['127.0.0.1;port=1', 'db'],
    'пробел в хосте' => ['db host', 'db'],
]);

test('a database access request refuses injected names too', function () {
    $employee = User::factory()->create();
    $employee->assignRole(Role::findOrCreate('category-manager'));

    $this->actingAs($employee)
        ->post(route('db-access.store'), ['db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'db;host=evil'])
        ->assertSessionHasErrors('database');

    $this->actingAs($employee)
        ->post(route('db-access.store'), ['db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'amid-ai'])
        ->assertSessionHasNoErrors();

    expect(DatabaseAccessRequest::count())->toBe(1);
});

test('approving and testing refuse an injected user name', function () {
    $admin = sqlIdentifiersAdmin();
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), ['username' => 'reader;host=evil', 'password' => 'x'])
        ->assertSessionHasErrors('username');

    $this->actingAs($admin)
        ->postJson(route('db-access.test', $request), ['username' => 'reader;host=evil', 'password' => 'x'])
        ->assertStatus(422)
        ->assertJson(['ok' => false]);

    expect(OneCSetting::count())->toBe(0);
});

test('the identifier pattern does not let a trailing newline through', function () {
    expect(preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, 'db
'))->toBe(0)
        ->and(preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, 'amid-ai'))->toBe(1)
        ->and(preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, 'distributor_warehouse_test'))->toBe(1)
        ->and(preg_match(OneCMysqlProbe::IDENTIFIER_PATTERN, 'one_c_reader'))->toBe(1);
});
