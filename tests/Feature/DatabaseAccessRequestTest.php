<?php

declare(strict_types=1);

use App\Contracts\ProbesTheSqlSource;
use App\Enums\DatabaseAccessStatus;
use App\Models\DatabaseAccessRequest;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Analytics\MartSyncLauncher;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Запросы на подключение базы данных.
 *
 * Реальная СУБД в тестах не нужна: проверка подключения подменяется
 * через контейнер (ProbesTheSqlSource), и она же запоминает, что ей передали.
 */
const DB_ACCESS_SECRET = 'S3cretPassw0rd!';

function dbAccessUser(string $role): User
{
    // Права ролей — те, что выдаёт сидер: право на запрос подключения теперь право, а не список имён ролей.
    app(RoleAndPermissionSeeder::class)->run();

    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate($role));

    return $user;
}

function dbAccessAdmin(): User
{
    return dbAccessUser('admin');
}

function dbAccessEmployee(string $role = 'category-manager'): User
{
    return dbAccessUser($role);
}

/**
 * Подменить проверку подключения.
 *
 * @param  array<string, mixed>  $result
 * @return object{calls: list<OneCSetting>, result: array<string, mixed>}
 */
function dbAccessFakeProbe(array $result = []): object
{
    $fake = new class implements ProbesTheSqlSource
    {
        /** @var list<OneCSetting> */
        public array $calls = [];

        /** @var array<string, mixed> */
        public array $result = [];

        public function probe(OneCSetting $settings): array
        {
            $this->calls[] = $settings;

            return $this->result;
        }
    };

    $fake->result = array_merge([
        'success' => true,
        'message' => 'Соединение установлено. СУБД 8.0, таблиц в базе «exchange_db»: 12.',
        'details' => ['tables_total' => 12, 'account_write_privileges' => []],
    ], $result);

    app()->instance(ProbesTheSqlSource::class, $fake);

    return $fake;
}

function dbAccessCurrentSetting(array $overrides = []): OneCSetting
{
    return OneCSetting::create(array_merge([
        'base_url' => 'https://one-c.test/hs/exchange',
        'odata_url' => 'https://one-c.test/odata/standard.odata',
        'username' => 'exchange',
        'password' => 'http-secret',
        'test_path' => '/ping',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'stock_endpoint' => 'Register_Custom',
        'currency' => 'TJS',
        'is_active' => true,
    ], $overrides));
}

/** @return array<string, mixed> */
function dbAccessApprovePayload(array $overrides = []): array
{
    return array_merge([
        'username' => 'reader',
        'password' => DB_ACCESS_SECRET,
        'comment' => 'Согласовано.',
    ], $overrides);
}

// ---------------------------------------------------------------- доступ

test('a guest is sent to the login page', function () {
    $request = DatabaseAccessRequest::factory()->create();

    $this->get(route('db-access.index'))->assertRedirect(route('login'));
    $this->get(route('db-access.create'))->assertRedirect(route('login'));
    $this->post(route('db-access.store'), [])->assertRedirect(route('login'));
    $this->get(route('db-access.show', $request))->assertRedirect(route('login'));
    $this->post(route('db-access.approve', $request), [])->assertRedirect(route('login'));
});

test('only working roles can request a database', function (string $role, bool $allowed) {
    $user = dbAccessUser($role);

    expect($user->can('request-db-access'))->toBe($allowed);

    $this->actingAs($user)->get(route('db-access.create'))->assertStatus($allowed ? 200 : 403);
    $this->actingAs($user)
        ->post(route('db-access.store'), ['db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'x'])
        ->assertStatus($allowed ? 302 : 403);

    expect(DatabaseAccessRequest::count())->toBe($allowed ? 1 : 0);
})->with([
    'категорийный менеджер' => ['category-manager', true],
    'маркетолог' => ['marketer', true],
    'финансовый аналитик' => ['financial-analyst', true],
    'заказчик' => ['client', false],
    'администратор' => ['admin', false],
]);

// --------------------------------------------------------------- создание

test('a request is created pending for fourteen days without any password', function () {
    $employee = dbAccessEmployee();

    $response = $this->actingAs($employee)->post(route('db-access.store'), [
        'db_driver' => 'pgsql',
        'host' => 'Db.Example.Test',
        'port' => 5432,
        'database' => 'exchange_db',
        'purpose' => 'Нужна выгрузка продаж',
    ]);

    $created = DatabaseAccessRequest::query()->firstOrFail();

    $response->assertRedirect(route('db-access.show', $created))->assertSessionHas('status');

    expect($created->requester_id)->toBe($employee->getKey())
        ->and($created->status)->toBe(DatabaseAccessStatus::Pending)
        ->and($created->db_driver)->toBe('pgsql')
        ->and($created->port)->toBe(5432)
        ->and($created->expires_at->isBetween(now()->addDays(14)->subMinute(), now()->addDays(14)->addMinute()))->toBeTrue();

    foreach (Schema::getColumnListing('database_access_requests') as $column) {
        expect($column)->not->toContain('password')->not->toContain('secret');
    }
});

test('the request form rejects unsafe or malformed input', function (array $override, string $field) {
    $this->actingAs(dbAccessEmployee())
        ->post(route('db-access.store'), array_merge([
            'db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'exchange_db',
        ], $override))
        ->assertSessionHasErrors($field);

    expect(DatabaseAccessRequest::count())->toBe(0);
})->with([
    'неизвестная СУБД' => [['db_driver' => 'oracle'], 'db_driver'],
    'link-local' => [['host' => '169.254.169.254'], 'host'],
    'нулевой адрес' => [['host' => '0.0.0.0'], 'host'],
    'схема в адресе' => [['host' => 'mysql://db.example.test'], 'host'],
    'порт в адресе' => [['host' => 'db.example.test:3306'], 'host'],
    'порт ноль' => [['port' => 0], 'port'],
    'порт слишком большой' => [['port' => 70000], 'port'],
    'пустая база' => [['database' => ''], 'database'],
    'параметры в имени базы' => [['database' => 'x;host=evil.test'], 'database'],
    'длинная цель' => [['purpose' => str_repeat('a', 1001)], 'purpose'],
]);

test('creating requests is throttled per user', function () {
    $employee = dbAccessEmployee();
    $payload = ['db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'exchange_db'];

    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($employee)->post(route('db-access.store'), $payload)->assertRedirect();
    }

    $this->actingAs($employee)->post(route('db-access.store'), $payload)->assertStatus(429);
    expect(DatabaseAccessRequest::count())->toBe(5);
});

test('creating a request is logged without secrets', function () {
    Log::spy();

    $this->actingAs(dbAccessEmployee())->post(route('db-access.store'), [
        'db_driver' => 'mysql', 'host' => 'db.example.test', 'port' => 3306, 'database' => 'exchange_db',
    ]);

    Log::shouldHaveReceived('info')->withArgs(
        fn (string $message, array $context = []): bool => str_contains($message, 'создан')
            && isset($context['request_id'], $context['user_id']),
    )->once();
});

// ----------------------------------------------------------------- списки

test('an employee sees only his own requests and an admin is sent to the inbox', function () {
    $employee = dbAccessEmployee();
    $other = dbAccessEmployee('marketer');

    DatabaseAccessRequest::factory()->count(2)->create(['requester_id' => $employee->getKey()]);
    DatabaseAccessRequest::factory()->count(3)->create(['requester_id' => $other->getKey()]);

    $this->actingAs($employee)->get(route('db-access.index'))
        ->assertOk()
        ->assertViewHas('canRequest', true)
        ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 2
            && $requests->every(fn (DatabaseAccessRequest $r): bool => $r->requester_id === $employee->getKey()));

    $this->actingAs(dbAccessAdmin())->get(route('db-access.index'))->assertRedirect(route('db-access.inbox'));
});

test('my requests are paginated by fifteen newest first', function () {
    $employee = dbAccessEmployee();
    DatabaseAccessRequest::factory()->count(17)->create(['requester_id' => $employee->getKey()]);

    $this->actingAs($employee)->get(route('db-access.index'))
        ->assertViewHas('requests', fn ($requests): bool => $requests->perPage() === 15
            && $requests->total() === 17
            && $requests->first()->getKey() > $requests->last()->getKey());
});

test('a client sees the page but cannot request', function () {
    $this->actingAs(dbAccessUser('client'))->get(route('db-access.index'))
        ->assertOk()
        ->assertViewHas('canRequest', false);
});

test('the inbox is for admins only and filters by status with counts', function () {
    DatabaseAccessRequest::factory()->count(2)->create();
    DatabaseAccessRequest::factory()->approved()->create();
    DatabaseAccessRequest::factory()->rejected()->create();
    DatabaseAccessRequest::factory()->overdue()->create();

    $this->actingAs(dbAccessEmployee())->get(route('db-access.inbox'))->assertForbidden();

    $admin = dbAccessAdmin();

    $this->actingAs($admin)->get(route('db-access.inbox'))
        ->assertOk()
        ->assertViewHas('status', 'pending')
        ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 2 && $requests->perPage() === 20)
        ->assertViewHas('counts', fn (array $counts): bool => $counts['pending'] === 2
            && $counts['approved'] === 1
            && $counts['rejected'] === 1
            && $counts['expired'] === 1
            && $counts['all'] === 5)
        ->assertViewHas('currentConnection', null);

    $this->actingAs($admin)->get(route('db-access.inbox', ['status' => 'approved']))
        ->assertViewHas('status', 'approved')
        ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 1);

    $this->actingAs($admin)->get(route('db-access.inbox', ['status' => 'all']))
        ->assertViewHas('requests', fn ($requests): bool => $requests->total() === 5);

    $this->actingAs($admin)->get(route('db-access.inbox', ['status' => 'bogus']))
        ->assertViewHas('status', 'pending');
});

test('the inbox shows the current connection without a password', function () {
    dbAccessCurrentSetting([
        'mysql_host' => '10.0.0.5', 'mysql_port' => 3307, 'mysql_database' => 'trade',
        'mysql_username' => 'reader', 'mysql_password' => DB_ACCESS_SECRET,
    ]);

    $response = $this->actingAs(dbAccessAdmin())->get(route('db-access.inbox'))
        ->assertOk()
        ->assertViewHas('currentConnection', fn (array $c): bool => $c['host'] === '10.0.0.5'
            && $c['database'] === 'trade'
            && $c['username'] === 'reader'
            && ! array_key_exists('password', $c));

    expect($response->getContent())->not->toContain(DB_ACCESS_SECRET);
});

// ------------------------------------------------------------------- show

test('a request is visible to the admin and the author but not to others', function () {
    $author = dbAccessEmployee();
    $stranger = dbAccessEmployee('marketer');
    $request = DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);

    $this->actingAs($author)->get(route('db-access.show', $request))
        ->assertOk()
        ->assertViewHas('canCancel', true)
        ->assertViewHas('canAnswer', false)
        ->assertViewHas('canRevoke', false)
        ->assertViewHas('currentConnection', null);

    $this->actingAs(dbAccessAdmin())->get(route('db-access.show', $request))
        ->assertOk()
        ->assertViewHas('canAnswer', true)
        ->assertViewHas('canCancel', false)
        ->assertViewHas('drivers', fn (array $drivers): bool => array_keys($drivers) === ['mysql', 'pgsql', 'sqlsrv']);

    $this->actingAs($stranger)->get(route('db-access.show', $request))->assertNotFound();
    $this->actingAs(dbAccessUser('client'))->get(route('db-access.show', $request))->assertNotFound();
});

test('opening an answer marks it as seen only for the author', function () {
    $author = dbAccessEmployee();
    $request = DatabaseAccessRequest::factory()->rejected()->create(['requester_id' => $author->getKey()]);

    $this->actingAs(dbAccessAdmin())->get(route('db-access.show', $request));
    expect($request->fresh()->requester_seen_at)->toBeNull();

    $this->actingAs($author)->get(route('db-access.show', $request));
    expect($request->fresh()->requester_seen_at)->not->toBeNull();
});

test('opening a pending request does not mark it as seen', function () {
    $author = dbAccessEmployee();
    $request = DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);

    $this->actingAs($author)->get(route('db-access.show', $request));

    expect($request->fresh()->requester_seen_at)->toBeNull();
});

test('a non numeric id is not found', function () {
    $this->actingAs(dbAccessAdmin())->get('/db-access/abc')->assertNotFound();
});

// ------------------------------------------------------------------- test

test('the test endpoint checks the connection and returns no secrets', function () {
    $probe = dbAccessFakeProbe();
    $request = DatabaseAccessRequest::factory()->create(['host' => 'db.example.test', 'port' => 3307, 'database' => 'trade']);

    $response = $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', $request), ['username' => 'reader', 'password' => DB_ACCESS_SECRET])
        ->assertOk()
        ->assertJson(['ok' => true, 'hasWritePrivileges' => false, 'tables' => 12, 'warnings' => []]);

    expect($response->getContent())->not->toContain(DB_ACCESS_SECRET);
    expect($probe->calls)->toHaveCount(1);
    expect($probe->calls[0]->mysql_host)->toBe('db.example.test')
        ->and($probe->calls[0]->mysql_port)->toBe(3307)
        ->and($probe->calls[0]->mysql_database)->toBe('trade')
        ->and($probe->calls[0]->mysql_username)->toBe('reader')
        ->and($probe->calls[0]->mysql_password)->toBe(DB_ACCESS_SECRET);

    // Проверка ничего не сохраняет.
    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Pending);
});

test('the test endpoint warns about write privileges', function () {
    dbAccessFakeProbe(['details' => ['tables_total' => 3, 'account_write_privileges' => ['INSERT', 'UPDATE']]]);

    $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', DatabaseAccessRequest::factory()->create()), ['username' => 'reader', 'password' => 'x'])
        ->assertOk()
        ->assertJson(['ok' => true, 'hasWritePrivileges' => true])
        ->assertJsonPath('warnings.0', fn (string $warning): bool => str_contains($warning, 'INSERT'));
});

test('the test endpoint hides internal details of a failed connection', function () {
    dbAccessFakeProbe([
        'success' => false,
        'message' => "СУБД отказала: Access denied for user 'reader'@'10.1.2.3' (using password: YES) in C:\\OSPanel\\x.php",
    ]);

    $response = $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', DatabaseAccessRequest::factory()->create()), ['username' => 'reader', 'password' => DB_ACCESS_SECRET])
        ->assertOk()
        ->assertJson(['ok' => false, 'message' => 'Доступ отклонён: проверьте логин и пароль.', 'tables' => null]);

    expect($response->getContent())->not->toContain('10.1.2.3')->not->toContain('OSPanel')->not->toContain(DB_ACCESS_SECRET);
});

test('an exception inside the probe becomes a generic message', function () {
    $fake = new class implements ProbesTheSqlSource
    {
        public function probe(OneCSetting $settings): array
        {
            throw new RuntimeException('SQLSTATE[HY000] secret internals C:\\path');
        }
    };
    app()->instance(ProbesTheSqlSource::class, $fake);

    $response = $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', DatabaseAccessRequest::factory()->create()), ['username' => 'reader', 'password' => 'x'])
        ->assertOk()
        ->assertJson(['ok' => false]);

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('path');
});

test('the test endpoint is for admins and for open requests only', function () {
    dbAccessFakeProbe();
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs(dbAccessEmployee())
        ->postJson(route('db-access.test', $request), ['username' => 'r', 'password' => 'x'])
        ->assertForbidden();

    $this->actingAs($request->requester)
        ->postJson(route('db-access.test', $request), ['username' => 'r', 'password' => 'x'])
        ->assertForbidden();

    $closed = DatabaseAccessRequest::factory()->rejected()->create();

    $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', $closed), ['username' => 'r', 'password' => 'x'])
        ->assertStatus(409)
        ->assertJson(['ok' => false]);
});

test('the test endpoint validates its fields as json', function () {
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.test', $request), ['username' => '', 'password' => ''])
        ->assertStatus(422)
        ->assertJson(['ok' => false]);
});

test('the test endpoint is throttled', function () {
    dbAccessFakeProbe();
    $admin = dbAccessAdmin();
    $request = DatabaseAccessRequest::factory()->create();

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($admin)->postJson(route('db-access.test', $request), ['username' => 'r', 'password' => 'x'])->assertOk();
    }

    $this->actingAs($admin)->postJson(route('db-access.test', $request), ['username' => 'r', 'password' => 'x'])->assertStatus(429);
});

// ---------------------------------------------------------------- approve

test('approving saves a new connection version and keeps the other settings', function () {
    $this->mock(MartSyncLauncher::class, fn ($mock) => $mock->shouldNotReceive('start'));
    $probe = dbAccessFakeProbe();
    $previous = dbAccessCurrentSetting();
    $admin = dbAccessAdmin();
    $request = DatabaseAccessRequest::factory()->create(['db_driver' => 'pgsql', 'host' => 'db.example.test', 'port' => 5432, 'database' => 'trade']);

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertRedirect(route('db-access.show', $request))
        ->assertSessionHas('status')
        ->assertSessionHasNoErrors();

    $active = OneCSetting::getActive();

    expect(OneCSetting::count())->toBe(2)
        ->and($active->getKey())->not->toBe($previous->getKey())
        ->and($previous->fresh()->is_active)->toBeFalse()
        ->and($active->sqlDriver())->toBe('pgsql')
        ->and($active->mysql_host)->toBe('db.example.test')
        ->and($active->mysql_port)->toBe(5432)
        ->and($active->mysql_database)->toBe('trade')
        ->and($active->mysql_username)->toBe('reader')
        ->and($active->mysql_password)->toBe(DB_ACCESS_SECRET)
        ->and($active->updated_by)->toBe($admin->getKey())
        // Остальные поля версии перенесены как были.
        ->and($active->base_url)->toBe('https://one-c.test/hs/exchange')
        ->and($active->odata_url)->toBe('https://one-c.test/odata/standard.odata')
        ->and($active->username)->toBe('exchange')
        ->and($active->password)->toBe('http-secret')
        ->and($active->stock_endpoint)->toBe('Register_Custom')
        ->and($active->currency)->toBe('TJS')
        ->and($active->verify_ssl)->toBeTrue();

    // Пароль в таблице лежит зашифрованным.
    $stored = (string) DB::table('one_c_settings')->where('id', $active->getKey())->value('mysql_password');
    expect($stored)->not->toBe(DB_ACCESS_SECRET)->not->toBeEmpty();

    $fresh = $request->fresh();
    expect($fresh->status)->toBe(DatabaseAccessStatus::Approved)
        ->and($fresh->decided_by)->toBe($admin->getKey())
        ->and($fresh->decided_at)->not->toBeNull()
        ->and($fresh->decision_comment)->toBe('Согласовано.')
        ->and($fresh->one_c_setting_id)->toBe($active->getKey())
        ->and($fresh->requester_seen_at)->toBeNull();

    expect($probe->calls)->toHaveCount(1);
});

test('approving works when no settings exist yet', function () {
    dbAccessFakeProbe();
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs(dbAccessAdmin())
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertRedirect(route('db-access.show', $request));

    expect(OneCSetting::getActive()?->hasMysqlConnection())->toBeTrue();
});

test('replacing an existing connection needs explicit confirmation', function () {
    dbAccessFakeProbe();
    dbAccessCurrentSetting(['mysql_host' => '10.0.0.5', 'mysql_database' => 'old_db', 'mysql_username' => 'old', 'mysql_password' => 'old-secret']);
    $request = DatabaseAccessRequest::factory()->create();
    $admin = dbAccessAdmin();

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertSessionHasErrors('confirm_replace');

    expect(OneCSetting::count())->toBe(1)
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Pending);

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), dbAccessApprovePayload(['confirm_replace' => 1]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('db-access.show', $request));

    expect(OneCSetting::getActive()->mysql_database)->toBe('exchange_db')
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Approved);
});

test('write privileges need an explicit risk confirmation', function () {
    dbAccessFakeProbe(['details' => ['tables_total' => 5, 'account_write_privileges' => ['INSERT', 'DELETE']]]);
    $request = DatabaseAccessRequest::factory()->create();
    $admin = dbAccessAdmin();

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertSessionHasErrors('accept_write_risk')
        ->assertSessionHas('connectionWarnings', fn (array $warnings): bool => $warnings !== []);

    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Pending);

    $this->actingAs($admin)
        ->post(route('db-access.approve', $request), dbAccessApprovePayload(['accept_write_risk' => 1]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('db-access.show', $request));

    expect($request->fresh()->status)->toBe(DatabaseAccessStatus::Approved);
});

test('write privileges refusal is a 422 for json clients', function () {
    dbAccessFakeProbe(['details' => ['tables_total' => 5, 'account_write_privileges' => ['UPDATE']]]);

    $this->actingAs(dbAccessAdmin())
        ->postJson(route('db-access.approve', DatabaseAccessRequest::factory()->create()), dbAccessApprovePayload())
        ->assertStatus(422)
        ->assertJsonValidationErrors('accept_write_risk');
});

test('a failed connection check saves nothing', function () {
    dbAccessFakeProbe(['success' => false, 'message' => 'СУБД отказала: Unknown database']);
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs(dbAccessAdmin())
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertSessionHasErrors(['connection' => 'Базы с таким именем на сервере нет.']);

    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Pending);
});

test('approving needs credentials', function () {
    dbAccessFakeProbe();

    $this->actingAs(dbAccessAdmin())
        ->post(route('db-access.approve', DatabaseAccessRequest::factory()->create()), ['username' => '', 'password' => ''])
        ->assertSessionHasErrors(['username', 'password']);
});

test('a closed request cannot be answered again', function (string $state) {
    dbAccessFakeProbe();
    $request = DatabaseAccessRequest::factory()->{$state}()->create();
    $before = $request->fresh();
    $admin = dbAccessAdmin();

    $this->actingAs($admin)->post(route('db-access.approve', $request), dbAccessApprovePayload())->assertStatus(409);
    $this->actingAs($admin)->post(route('db-access.reject', $request), ['comment' => 'нет'])->assertStatus(409);

    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status)->toBe($before->status);
})->with(['approved', 'rejected', 'cancelled', 'revoked', 'expired']);

test('an overdue request cannot be approved and becomes expired', function () {
    $probe = dbAccessFakeProbe();
    $request = DatabaseAccessRequest::factory()->overdue()->create();

    $this->actingAs(dbAccessAdmin())
        ->post(route('db-access.approve', $request), dbAccessApprovePayload())
        ->assertStatus(409);

    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Expired)
        ->and($probe->calls)->toBeEmpty();
});

test('only an admin can approve reject revoke', function () {
    dbAccessFakeProbe();
    $employee = dbAccessEmployee();
    $own = DatabaseAccessRequest::factory()->create(['requester_id' => $employee->getKey()]);

    foreach (['approve', 'reject', 'revoke'] as $action) {
        $this->actingAs($employee)->post(route("db-access.{$action}", $own), dbAccessApprovePayload())->assertForbidden();
        $this->actingAs(dbAccessEmployee('marketer'))->post(route("db-access.{$action}", $own), dbAccessApprovePayload())->assertForbidden();
        $this->actingAs(dbAccessUser('client'))->post(route("db-access.{$action}", $own), dbAccessApprovePayload())->assertForbidden();
    }

    expect($own->fresh()->status)->toBe(DatabaseAccessStatus::Pending)
        ->and(OneCSetting::count())->toBe(0);
});

test('the password never reaches logs responses or the session', function () {
    dbAccessFakeProbe(['details' => ['tables_total' => 5, 'account_write_privileges' => ['INSERT']]]);

    $logged = [];
    Log::shouldReceive('info', 'warning', 'error', 'debug', 'notice')->andReturnUsing(function (...$arguments) use (&$logged): void {
        $logged[] = json_encode($arguments, JSON_UNESCAPED_UNICODE);
    });

    $request = DatabaseAccessRequest::factory()->create();
    $admin = dbAccessAdmin();

    // Отказ из-за прав записи, затем успех.
    $refused = $this->actingAs($admin)->post(route('db-access.approve', $request), dbAccessApprovePayload());
    $refused->assertSessionHasErrors('accept_write_risk');

    expect(json_encode(session()->all()))->not->toContain(DB_ACCESS_SECRET);
    expect(session()->getOldInput('password'))->toBeNull();
    expect($refused->getContent())->not->toContain(DB_ACCESS_SECRET);

    $approved = $this->actingAs($admin)->post(route('db-access.approve', $request), dbAccessApprovePayload(['accept_write_risk' => 1]));
    $approved->assertRedirect();

    expect($approved->getContent())->not->toContain(DB_ACCESS_SECRET);

    $page = $this->actingAs($admin)->get(route('db-access.show', $request));
    expect($page->getContent())->not->toContain(DB_ACCESS_SECRET);

    expect($logged)->not->toBeEmpty();

    foreach ($logged as $entry) {
        expect($entry)->not->toContain(DB_ACCESS_SECRET);
    }

    expect(json_encode(DatabaseAccessRequest::query()->get()->toArray()))->not->toContain(DB_ACCESS_SECRET);
});

// ----------------------------------------------------------------- reject

test('rejecting records the comment and closes the request', function () {
    $request = DatabaseAccessRequest::factory()->create();
    $admin = dbAccessAdmin();

    $this->actingAs($admin)
        ->post(route('db-access.reject', $request), ['comment' => 'Этот сервер не нужен.'])
        ->assertRedirect(route('db-access.show', $request))
        ->assertSessionHas('status');

    $fresh = $request->fresh();

    expect($fresh->status)->toBe(DatabaseAccessStatus::Rejected)
        ->and($fresh->decision_comment)->toBe('Этот сервер не нужен.')
        ->and($fresh->decided_by)->toBe($admin->getKey())
        ->and($fresh->requester_seen_at)->toBeNull()
        ->and(OneCSetting::count())->toBe(0);
});

test('rejecting needs no comment but caps its length', function () {
    $admin = dbAccessAdmin();

    $this->actingAs($admin)->post(route('db-access.reject', DatabaseAccessRequest::factory()->create()))->assertRedirect();

    $this->actingAs($admin)
        ->post(route('db-access.reject', DatabaseAccessRequest::factory()->create()), ['comment' => str_repeat('я', 1001)])
        ->assertSessionHasErrors('comment');
});

// ----------------------------------------------------------------- cancel

test('an author can cancel his own pending request', function () {
    $author = dbAccessEmployee();
    $request = DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);

    $this->actingAs($author)
        ->post(route('db-access.cancel', $request))
        ->assertRedirect(route('db-access.show', $request));

    expect($request->fresh()->status)->toBe(DatabaseAccessStatus::Cancelled);
});

test('cancelling is only for the author and only while pending', function () {
    $author = dbAccessEmployee();
    $request = DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);

    // Чужой запрос неотличим от несуществующего.
    $this->actingAs(dbAccessEmployee('marketer'))->post(route('db-access.cancel', $request))->assertNotFound();
    $this->actingAs(dbAccessAdmin())->post(route('db-access.cancel', $request))->assertNotFound();
    expect($request->fresh()->status)->toBe(DatabaseAccessStatus::Pending);

    foreach (['approved', 'rejected', 'cancelled', 'revoked', 'expired', 'overdue'] as $state) {
        $closed = DatabaseAccessRequest::factory()->{$state}()->create(['requester_id' => $author->getKey()]);
        $status = $closed->status;

        $this->actingAs($author)->post(route('db-access.cancel', $closed))->assertStatus(409);

        if ($state !== 'overdue') {
            expect($closed->fresh()->status)->toBe($status);
        }
    }
});

// ----------------------------------------------------------------- revoke

test('revoking writes a new version without sql access and keeps the rest', function () {
    $this->mock(MartSyncLauncher::class, fn ($mock) => $mock->shouldNotReceive('start'));
    dbAccessFakeProbe();
    dbAccessCurrentSetting();
    $admin = dbAccessAdmin();
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs($admin)->post(route('db-access.approve', $request), dbAccessApprovePayload())->assertRedirect();
    $approvedSetting = OneCSetting::getActive();

    $this->actingAs($admin)
        ->get(route('db-access.show', $request))
        ->assertViewHas('canRevoke', true);

    $this->actingAs($admin)
        ->post(route('db-access.revoke', $request), ['comment' => 'Доступ больше не нужен.'])
        ->assertRedirect(route('db-access.show', $request))
        ->assertSessionHas('status');

    $active = OneCSetting::getActive();

    expect(OneCSetting::count())->toBe(3)
        ->and($active->getKey())->not->toBe($approvedSetting->getKey())
        ->and($approvedSetting->fresh()->is_active)->toBeFalse()
        ->and($active->hasMysqlConnection())->toBeFalse()
        ->and($active->mysql_host)->toBeNull()
        ->and($active->mysql_database)->toBeNull()
        ->and($active->mysql_username)->toBeNull()
        ->and($active->mysql_password)->toBeNull()
        ->and($active->base_url)->toBe('https://one-c.test/hs/exchange')
        ->and($active->password)->toBe('http-secret')
        ->and($active->stock_endpoint)->toBe('Register_Custom')
        ->and($active->currency)->toBe('TJS');

    $fresh = $request->fresh();

    expect($fresh->status)->toBe(DatabaseAccessStatus::Revoked)
        ->and($fresh->decision_comment)->toBe('Доступ больше не нужен.')
        ->and($fresh->requester_seen_at)->toBeNull();

    $this->actingAs($admin)->get(route('db-access.show', $request))->assertViewHas('canRevoke', false);
});

test('a connection changed elsewhere cannot be revoked', function () {
    dbAccessFakeProbe();
    $admin = dbAccessAdmin();
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs($admin)->post(route('db-access.approve', $request), dbAccessApprovePayload())->assertRedirect();

    // Кто-то сохранил страницу «1С»: действует уже другая версия.
    OneCSetting::where('is_active', true)->update(['is_active' => false]);
    $other = dbAccessCurrentSetting(['mysql_host' => '10.9.9.9', 'mysql_database' => 'other', 'mysql_username' => 'x', 'mysql_password' => 'y']);

    $this->actingAs($admin)->get(route('db-access.show', $request))->assertViewHas('canRevoke', false);
    $this->actingAs($admin)->post(route('db-access.revoke', $request))->assertStatus(409);

    expect(OneCSetting::getActive()->getKey())->toBe($other->getKey())
        ->and($request->fresh()->status)->toBe(DatabaseAccessStatus::Approved);
});

test('only an approved request can be revoked', function (string $state) {
    $request = DatabaseAccessRequest::factory()->{$state}()->create();

    $this->actingAs(dbAccessAdmin())->post(route('db-access.revoke', $request))->assertStatus(409);
})->with(['pending', 'rejected', 'cancelled', 'revoked', 'expired']);

// ----------------------------------------------------------------- expiry

test('an overdue pending request is read as expired', function () {
    $author = dbAccessEmployee();
    $overdue = DatabaseAccessRequest::factory()->overdue()->create(['requester_id' => $author->getKey()]);
    $fresh = DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);

    $this->actingAs($author)->get(route('db-access.show', $overdue))
        ->assertOk()
        ->assertViewHas('requestModel', fn (DatabaseAccessRequest $r): bool => $r->status === DatabaseAccessStatus::Expired)
        ->assertViewHas('canCancel', false)
        ->assertViewHas('canAnswer', false);

    expect($overdue->fresh()->status)->toBe(DatabaseAccessStatus::Expired)
        ->and($fresh->fresh()->status)->toBe(DatabaseAccessStatus::Pending);

    $this->actingAs($author)->get(route('db-access.index'))
        ->assertViewHas('requests', fn ($requests): bool => $requests->every(
            fn (DatabaseAccessRequest $r): bool => $r->status === ($r->is($overdue) ? DatabaseAccessStatus::Expired : DatabaseAccessStatus::Pending),
        ));
});

test('the scheduled command marks overdue requests as expired', function () {
    $overdue = DatabaseAccessRequest::factory()->overdue()->count(2)->create();
    $alive = DatabaseAccessRequest::factory()->create();
    $approved = DatabaseAccessRequest::factory()->approved()->create(['expires_at' => now()->subDays(30)]);

    $this->artisan('db-access:expire')->assertSuccessful();

    expect(DatabaseAccessRequest::where('status', 'expired')->count())->toBe(2)
        ->and($alive->fresh()->status)->toBe(DatabaseAccessStatus::Pending)
        ->and($approved->fresh()->status)->toBe(DatabaseAccessStatus::Approved);
});

test('the lifetime of a new request is fourteen days', function () {
    expect(DatabaseAccessRequest::LIFETIME_DAYS)->toBe(14);
});

// ------------------------------------------------------------------ badge

test('the badge counts pending requests for an admin and unseen answers for an author', function () {
    $author = dbAccessEmployee();
    $other = dbAccessEmployee('marketer');

    DatabaseAccessRequest::factory()->count(2)->create();
    DatabaseAccessRequest::factory()->overdue()->create();
    DatabaseAccessRequest::factory()->approved()->create(['requester_id' => $author->getKey()]);
    DatabaseAccessRequest::factory()->rejected()->create(['requester_id' => $author->getKey()]);
    DatabaseAccessRequest::factory()->revoked()->create(['requester_id' => $author->getKey()]);
    DatabaseAccessRequest::factory()->rejected()->create(['requester_id' => $author->getKey(), 'requester_seen_at' => now()]);
    DatabaseAccessRequest::factory()->cancelled()->create(['requester_id' => $author->getKey()]);
    DatabaseAccessRequest::factory()->create(['requester_id' => $author->getKey()]);
    DatabaseAccessRequest::factory()->approved()->create(['requester_id' => $other->getKey()]);

    expect(DatabaseAccessRequest::badgeCountFor(null))->toBe(0)
        ->and(DatabaseAccessRequest::badgeCountFor(dbAccessAdmin()))->toBe(3)
        ->and(DatabaseAccessRequest::badgeCountFor($author))->toBe(3)
        ->and(DatabaseAccessRequest::badgeCountFor(dbAccessUser('client')))->toBe(0);
});

test('the badge is shared with layouts and is zero for guests', function () {
    $guestView = view('layouts.guest');
    app('view')->callComposer($guestView);

    expect($guestView->getData()['dbAccessBadgeCount'])->toBe(0);

    DatabaseAccessRequest::factory()->count(3)->create();
    $this->actingAs(dbAccessAdmin());
    // Вне HTTP-запроса у request() нет определителя пользователя — как при настоящем запросе, его задаёт rebinding.
    app()->instance('request', Request::create('/'));

    $appView = view('layouts.app');
    app('view')->callComposer($appView);

    expect($appView->getData()['dbAccessBadgeCount'])->toBe(3);
});

test('the badge is one count query per request', function () {
    DatabaseAccessRequest::factory()->count(2)->create();
    $admin = dbAccessAdmin();

    DB::enableQueryLog();
    DatabaseAccessRequest::badgeCountFor($admin);
    DatabaseAccessRequest::badgeCountFor($admin);
    DatabaseAccessRequest::badgeCountFor($admin);

    $counts = collect(DB::getQueryLog())->filter(
        fn (array $query): bool => str_contains($query['query'], 'database_access_requests') && str_contains($query['query'], 'count('),
    );

    expect($counts)->toHaveCount(1);
});

test('the badge disappears after the author opens the answer', function () {
    $author = dbAccessEmployee();
    $request = DatabaseAccessRequest::factory()->approved()->create(['requester_id' => $author->getKey()]);

    expect(DatabaseAccessRequest::badgeCountFor($author))->toBe(1);

    $this->actingAs($author)->get(route('db-access.show', $request))->assertOk();

    expect($request->fresh()->requester_seen_at)->not->toBeNull();

    // Новый запрос страницы — новый подсчёт.
    $this->app['request']->attributes->replace([]);
    expect(DatabaseAccessRequest::badgeCountFor($author))->toBe(0);
});

// -------------------------------------------------------- страница «1С»

test('the one c page refuses unsafe database hosts but keeps local ones', function (string $host, bool $accepted) {
    $admin = dbAccessAdmin();

    $response = $this->actingAs($admin)->put(route('one-c.update'), [
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => 1,
        'mysql_host' => $host,
        'mysql_database' => 'probe',
    ]);

    if ($accepted) {
        $response->assertSessionHasNoErrors();
    } else {
        $response->assertSessionHasErrors('mysql_host');
    }
})->with([
    'localhost' => ['localhost', true],
    'loopback' => ['127.0.0.1', true],
    'частная сеть' => ['10.0.0.5', true],
    'имя' => ['db.example.test', true],
    'link-local' => ['169.254.169.254', false],
    'нулевой' => ['0.0.0.0', false],
    'со схемой' => ['mysql://db', false],
]);
