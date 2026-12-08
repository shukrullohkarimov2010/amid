<?php

declare(strict_types=1);

use App\Contracts\GrantsReadAccess;
use App\Contracts\ProbesTheSqlSource;
use App\Models\DatabaseAccessRequest;
use App\Models\OneCSetting;
use App\Models\User;
use App\Services\Data\MysqlReadGrantExecutor;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\SqlGrantAdvisor;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;

/**
 * «Выдать права здесь»: подсказка с SQL при отказе в правах и выдача SELECT
 * учётной записью администратора СУБД, введённой один раз.
 *
 * Настоящей СУБД в тестах нет: исполнитель и проверка подключения подменяются через контейнер.
 */
const GRANT_ADMIN_SECRET = 'Adm1n-DB-Secret!';
const GRANT_READER_SECRET = 'Reader-Secret-1';

function grantUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate($role));

    return $user;
}

/**
 * Исполнитель, который запоминает, что ему передали.
 *
 * @param  array{ok: bool, code: string, flushed: bool}  $result
 */
function grantFakeExecutor(array $result = ['ok' => true, 'code' => 'ok', 'flushed' => true]): object
{
    $fake = new class implements GrantsReadAccess
    {
        /** @var list<array<string, mixed>> */
        public array $calls = [];

        /** @var array{ok: bool, code: string, flushed: bool} */
        public array $result = ['ok' => true, 'code' => 'ok', 'flushed' => true];

        public function grantSelect(
            string $host,
            int $port,
            string $database,
            string $targetUser,
            string $accountHost,
            string $adminUser,
            #[SensitiveParameter] string $adminPassword,
        ): array {
            $this->calls[] = compact('host', 'port', 'database', 'targetUser', 'accountHost', 'adminUser', 'adminPassword');

            return $this->result;
        }
    };

    $fake->result = $result;
    app()->instance(GrantsReadAccess::class, $fake);

    return $fake;
}

/**
 * Проверка подключения: подменяется, чтобы не ходить в сеть.
 *
 * @param  array<string, mixed>  $result
 */
function grantFakeProbe(array $result): object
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

    $fake->result = $result;
    app()->instance(ProbesTheSqlSource::class, $fake);

    return $fake;
}

/** @return array<string, mixed> */
function grantDeniedProbe(?string $accountHost = '10.0.0.7'): array
{
    return [
        'success' => false,
        'message' => "СУБД отказала: Access denied for user 'one_c_reader'@'10.0.0.7' to database 'trade' in C:\\secret\\path.php",
        'details' => ['access_denied' => true, 'account_host' => $accountHost],
    ];
}

function grantStoredSetting(array $overrides = []): OneCSetting
{
    return OneCSetting::create(array_merge([
        'base_url' => 'http://localhost/1c/hs',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'sql_driver' => 'mysql',
        'mysql_host' => '10.0.0.5',
        'mysql_port' => 3307,
        'mysql_database' => 'trade',
        'mysql_username' => 'one_c_reader',
        'mysql_password' => GRANT_READER_SECRET,
        'is_active' => true,
    ], $overrides));
}

/** @return array<string, mixed> */
function grantPayload(array $overrides = []): array
{
    return array_merge([
        'admin_username' => 'root',
        'admin_password' => GRANT_ADMIN_SECRET,
        'target_username' => 'one_c_reader',
        'account_host' => 'localhost',
        'confirm' => true,
    ], $overrides);
}

const GRANT_EXPECTED_SQL = "GRANT SELECT ON `trade`.* TO 'one_c_reader'@'localhost';\nFLUSH PRIVILEGES;";

// ------------------------------------------------------ подсказка при отказе

test('a denied check on the one c page offers the grant sql to the admin', function () {
    grantStoredSetting();
    grantFakeProbe(grantDeniedProbe());

    $response = $this->actingAs(grantUser('admin'))
        ->postJson(route('one-c.mysql-test'))
        ->assertOk()
        ->assertJson([
            'success' => false,
            'needs_grant' => true,
            'grant' => [
                'driver' => 'mysql',
                'database' => 'trade',
                'username' => 'one_c_reader',
                'account_host' => '10.0.0.7',
            ],
        ]);

    $sql = $response->json('grant.sql');

    expect($sql)->toContain("GRANT SELECT ON `trade`.* TO 'one_c_reader'@'10.0.0.7';")
        ->toContain('FLUSH PRIVILEGES;')
        ->toContain('CREATE USER')
        ->not->toContain('ALL PRIVILEGES')
        ->not->toContain('GRANT OPTION')
        ->not->toContain('*.*');

    // Служебные подробности отказа наружу не выходят, пароль тоже.
    expect($response->getContent())->not->toContain('details')->not->toContain(GRANT_READER_SECRET);
});

test('other answers carry no grant advice', function (array $probe) {
    grantStoredSetting();
    grantFakeProbe($probe);

    $this->actingAs(grantUser('admin'))
        ->postJson(route('one-c.mysql-test'))
        ->assertOk()
        ->assertJson(['needs_grant' => false])
        ->assertJsonMissingPath('grant');
})->with([
    'успех' => [['success' => true, 'message' => 'Соединение установлено.', 'details' => ['tables_total' => 3, 'account_write_privileges' => []]]],
    'сервер недоступен' => [['success' => false, 'message' => 'СУБД отказала: Connection refused', 'details' => ['access_denied' => false, 'account_host' => null]]],
    'текст про отказ без признака кода' => [['success' => false, 'message' => "СУБД отказала: Access denied for user 'x'@'y'"]],
]);

test('no advice is made from names that fail the identifier check', function () {
    grantStoredSetting(['mysql_database' => 'tra`de']);
    grantFakeProbe(grantDeniedProbe());

    $this->actingAs(grantUser('admin'))
        ->postJson(route('one-c.mysql-test'))
        ->assertOk()
        ->assertJson(['needs_grant' => false])
        ->assertJsonMissingPath('grant');
});

test('a denied check in a db access request offers the grant sql', function () {
    grantFakeProbe(grantDeniedProbe('172.17.0.1'));
    $request = DatabaseAccessRequest::factory()->create(['host' => 'db.example.test', 'database' => 'trade']);

    $response = $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.test', $request), ['username' => 'reader', 'password' => GRANT_READER_SECRET])
        ->assertOk()
        ->assertJson(['ok' => false, 'needs_grant' => true, 'grant' => ['driver' => 'mysql', 'database' => 'trade', 'username' => 'reader', 'account_host' => '172.17.0.1']]);

    expect($response->json('grant.sql'))->toContain("GRANT SELECT ON `trade`.* TO 'reader'@'172.17.0.1';")
        ->and($response->getContent())->not->toContain('secret')->not->toContain(GRANT_READER_SECRET);
});

test('a db access check that is not a denial has needs_grant false', function () {
    grantFakeProbe(['success' => false, 'message' => 'СУБД отказала: Unknown database', 'details' => ['access_denied' => false, 'account_host' => null]]);

    $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.test', DatabaseAccessRequest::factory()->create()), ['username' => 'reader', 'password' => 'x'])
        ->assertOk()
        ->assertJson(['ok' => false, 'needs_grant' => false])
        ->assertJsonMissingPath('grant');
});

// ------------------------------------------------- генератор SQL и разбор кодов

test('the sql is generated per driver with correct quoting', function () {
    $advisor = new SqlGrantAdvisor;

    $mysql = $advisor->advice('mysql', 'trade', 'reader', 'localhost');
    expect($mysql['sql'])->toBe("-- Если пользователя ещё нет, сначала создайте его: CREATE USER 'reader'@'localhost' IDENTIFIED BY '<ПАРОЛЬ>';\nGRANT SELECT ON `trade`.* TO 'reader'@'localhost';\nFLUSH PRIVILEGES;");

    $pgsql = $advisor->advice('pgsql', 'trade', 'reader', null);
    expect($pgsql['sql'])->toBe("GRANT CONNECT ON DATABASE \"trade\" TO \"reader\";\nGRANT USAGE ON SCHEMA public TO \"reader\";\nGRANT SELECT ON ALL TABLES IN SCHEMA public TO \"reader\";");

    $mssql = $advisor->advice('sqlsrv', 'trade', 'reader', null);
    expect($mssql['sql'])->toBe("USE [trade];\nCREATE USER [reader] FOR LOGIN [reader];\nALTER ROLE db_datareader ADD MEMBER [reader];");

    expect($advisor->advice('oracle', 'trade', 'reader', null))->toBeNull()
        ->and($advisor->advice('mysql', 'tra;de', 'reader', null))->toBeNull()
        ->and($advisor->advice('mysql', 'trade', "re'ader", null))->toBeNull();
});

test('quoting doubles the closing characters', function () {
    $advisor = new SqlGrantAdvisor;
    $call = fn (string $method, string $value): string => (new ReflectionMethod($advisor, $method))->invoke($advisor, $value);

    expect($call('backtick', 'a`b'))->toBe('`a``b`')
        ->and($call('mysqlString', "a'b\\c"))->toBe("'a\\'b\\\\c'")
        ->and($call('doubleQuote', 'a"b'))->toBe('"a""b"')
        ->and($call('bracket', 'a]b'))->toBe('[a]]b]');
});

test('the account host comes from the error or from the server address', function () {
    $advisor = new SqlGrantAdvisor;

    expect($advisor->accountHost('10.0.0.7'))->toBe('10.0.0.7')
        ->and($advisor->accountHost('%.corp.test'))->toBe('%.corp.test')
        ->and($advisor->accountHost("x'; DROP", 'localhost'))->toBe('localhost')
        ->and($advisor->accountHost(null, '127.0.0.1'))->toBe('localhost')
        ->and($advisor->accountHost(null, 'db.example.test'))->toBe('%')
        ->and($advisor->accountHost(str_repeat('a', 61), 'db.example.test'))->toBe('%');
});

test('the mysql statements are exactly a select grant and a flush', function () {
    [$grant, $flush] = (new SqlGrantAdvisor)->mysqlStatements('trade', 'reader', 'localhost');

    expect($grant)->toBe("GRANT SELECT ON `trade`.* TO 'reader'@'localhost'")
        ->and($flush)->toBe('FLUSH PRIVILEGES')
        ->and($grant)->not->toContain('ALL')->not->toContain('*.*')->not->toContain('OPTION')->not->toContain(';');

    foreach ([['tra;de', 'reader', 'localhost'], ['trade', 'rea der', 'localhost'], ['trade', 'reader', "lo'cal"], ['', 'reader', 'localhost']] as $bad) {
        expect(fn () => (new SqlGrantAdvisor)->mysqlStatements(...$bad))->toThrow(InvalidArgumentException::class);
    }
});

test('access denial is read from the pdo error code and not from the text', function () {
    $make = function (string $message, int|string $code, ?array $info = null): PDOException {
        $exception = new PDOException($message, is_int($code) ? $code : 0);
        $exception->errorInfo = $info;

        return $exception;
    };

    $denied1045 = $make("SQLSTATE[HY000] [1045] Access denied for user 'u'@'10.0.0.7' (using password: YES)", 1045);
    $denied1044 = $make("SQLSTATE[HY000] [1044] Access denied for user 'u'@'h' to database 'x'", 1044, ['HY000', 1044, 'x']);
    $refusedWithDeniedText = $make('SQLSTATE[HY000] [2002] Connection refused: Access denied', 2002);
    $unknownDb = $make("SQLSTATE[HY000] [1049] Unknown database 'x'", 1049, ['HY000', 1049, 'x']);

    expect(OneCMysqlProbe::isAccessDenied($denied1045, 'mysql'))->toBeTrue()
        ->and(OneCMysqlProbe::isAccessDenied($denied1044, 'mysql'))->toBeTrue()
        ->and(OneCMysqlProbe::isAccessDenied($make('x', '28000', ['28000', 1045, 'x']), 'mysql'))->toBeTrue()
        ->and(OneCMysqlProbe::isAccessDenied($refusedWithDeniedText, 'mysql'))->toBeFalse()
        ->and(OneCMysqlProbe::isAccessDenied($unknownDb, 'mysql'))->toBeFalse()
        ->and(OneCMysqlProbe::isAccessDenied($make('x', 0, ['28P01', 7, 'x']), 'pgsql'))->toBeTrue()
        ->and(OneCMysqlProbe::isAccessDenied($make('x', 0, ['08006', 7, 'x']), 'pgsql'))->toBeFalse()
        ->and(OneCMysqlProbe::isAccessDenied($make('x', 0, ['28000', 18456, 'x']), 'sqlsrv'))->toBeTrue()
        ->and(OneCMysqlProbe::accountHostIn($denied1045))->toBe('10.0.0.7')
        ->and(OneCMysqlProbe::accountHostIn($refusedWithDeniedText))->toBeNull()
        ->and(OneCMysqlProbe::accountHostIn($make("Access denied for user 'u'@'a b;c'", 1045)))->toBeNull();
});

test('the real executor refuses unsafe values before any connection', function () {
    $executor = new MysqlReadGrantExecutor(new SqlGrantAdvisor);

    foreach ([
        ['127.0.0.1', 3306, 'tra;de', 'reader', 'localhost'],
        ['127.0.0.1', 3306, 'trade', "re'ader", 'localhost'],
        ['127.0.0.1', 3306, 'trade', 'reader', "lo'calhost"],
        ['127.0.0.1;host=evil', 3306, 'trade', 'reader', 'localhost'],
        ['db host', 3306, 'trade', 'reader', 'localhost'],
        ['127.0.0.1', 0, 'trade', 'reader', 'localhost'],
    ] as [$host, $port, $database, $user, $accountHost]) {
        expect($executor->grantSelect($host, $port, $database, $user, $accountHost, 'root', GRANT_ADMIN_SECRET))
            ->toBe(['ok' => false, 'code' => 'failed', 'flushed' => false]);
    }
});

// -------------------------------------------------------------- доступ

test('the grant routes are for admins only', function (string $routeName, array $params) {
    $executor = grantFakeExecutor();
    grantStoredSetting();
    $request = DatabaseAccessRequest::factory()->create();
    $url = fn () => route($routeName, $params === [] ? [] : ['databaseAccessRequest' => $request]);

    foreach (['category-manager', 'marketer', 'financial-analyst', 'client'] as $role) {
        $this->actingAs(grantUser($role))->postJson($url(), grantPayload())->assertForbidden();
    }

    // Автор запроса — тоже не администратор.
    $this->actingAs($request->requester)->postJson($url(), grantPayload())->assertForbidden();

    expect($executor->calls)->toBeEmpty();
})->with([
    'страница «1С»' => ['one-c.grant', []],
    'запрос' => ['db-access.grant', ['request']],
]);

test('a guest is sent to the login page', function () {
    $request = DatabaseAccessRequest::factory()->create();

    $this->post(route('one-c.grant'), grantPayload())->assertRedirect(route('login'));
    $this->post(route('db-access.grant', $request), grantPayload())->assertRedirect(route('login'));
});

// ---------------------------------------------------------- проверка полей

test('the grant needs an explicit confirmation and safe fields', function (array $override, string $field) {
    $executor = grantFakeExecutor();
    grantStoredSetting();
    $admin = grantUser('admin');
    $request = DatabaseAccessRequest::factory()->create();

    $this->actingAs($admin)->postJson(route('one-c.grant'), grantPayload($override))
        ->assertStatus(422)->assertJsonValidationErrors($field)->assertJson(['ok' => false]);

    $this->actingAs($admin)->postJson(route('db-access.grant', $request), grantPayload($override))
        ->assertStatus(422)->assertJsonValidationErrors($field)->assertJson(['ok' => false]);

    expect($executor->calls)->toBeEmpty();
})->with([
    'нет подтверждения' => [['confirm' => false], 'confirm'],
    'подтверждение не принято' => [['confirm' => 'no'], 'confirm'],
    'нет логина администратора' => [['admin_username' => ''], 'admin_username'],
    'нет пароля администратора' => [['admin_password' => ''], 'admin_password'],
    'управляющий символ в логине' => [['admin_username' => "ro\x00ot"], 'admin_username'],
    'точка с запятой у пользователя' => [['target_username' => 'reader;DROP'], 'target_username'],
    'равно у пользователя' => [['target_username' => 'a=b'], 'target_username'],
    'пробел у пользователя' => [['target_username' => 'rea der'], 'target_username'],
    'кавычка у пользователя' => [['target_username' => "re'ader"], 'target_username'],
    'длинный пользователь' => [['target_username' => str_repeat('u', 129)], 'target_username'],
    'кавычка в адресе записи' => [['account_host' => "local'host"], 'account_host'],
    'пробел в адресе записи' => [['account_host' => 'local host'], 'account_host'],
    'длинный адрес записи' => [['account_host' => str_repeat('a', 61)], 'account_host'],
    'нет адреса записи' => [['account_host' => ''], 'account_host'],
]);

test('an unsafe server address in the request is refused before connecting', function (string $host) {
    $executor = grantFakeExecutor();
    $request = DatabaseAccessRequest::factory()->create(['host' => $host]);

    $this->actingAs(grantUser('admin'))->postJson(route('db-access.grant', $request), grantPayload())
        ->assertStatus(422)
        ->assertJson(['ok' => false]);

    expect($executor->calls)->toBeEmpty();
})->with(['169.254.169.254', '0.0.0.0', 'db;host=evil', 'db host']);

test('the one c grant needs a saved connection', function () {
    $executor = grantFakeExecutor();

    $this->actingAs(grantUser('admin'))->postJson(route('one-c.grant'), grantPayload())
        ->assertStatus(422)
        ->assertJson(['ok' => false]);

    expect($executor->calls)->toBeEmpty();
});

// -------------------------------------------------------------- выполнение

test('the grant runs exactly the expected statements for a request and then checks the connection', function () {
    $executor = grantFakeExecutor();
    grantFakeProbe(['success' => true, 'message' => 'x', 'details' => ['tables_total' => 12, 'account_write_privileges' => []]]);
    $request = DatabaseAccessRequest::factory()->create(['host' => 'db.example.test', 'port' => 3307, 'database' => 'trade']);

    $response = $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', $request), grantPayload(['password' => GRANT_READER_SECRET, 'host' => 'evil.test', 'database' => 'other']))
        ->assertOk()
        ->assertJson([
            'ok' => true,
            'executed_sql' => GRANT_EXPECTED_SQL,
            'probe' => ['ok' => true],
        ]);

    expect($executor->calls)->toHaveCount(1)
        ->and($executor->calls[0])->toMatchArray([
            // Адрес, порт и база берутся из запроса, а не из полей формы.
            'host' => 'db.example.test',
            'port' => 3307,
            'database' => 'trade',
            'targetUser' => 'one_c_reader',
            'accountHost' => 'localhost',
            'adminUser' => 'root',
        ]);

    $sql = $response->json('executed_sql');
    expect($sql)->not->toContain('ALL')->not->toContain('GRANT OPTION')->not->toContain('*.*')->not->toContain('CREATE')
        ->and(substr_count($sql, ';'))->toBe(2);

    // Выдача ничего не сохраняет и не закрывает запрос.
    expect(OneCSetting::count())->toBe(0)
        ->and($request->fresh()->status->value)->toBe('pending');
});

test('without the reader password the check after the grant is skipped', function () {
    grantFakeExecutor();
    $probe = grantFakeProbe(['success' => true, 'message' => 'x']);

    $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', DatabaseAccessRequest::factory()->create(['database' => 'trade'])), grantPayload())
        ->assertOk()
        ->assertJson(['ok' => true, 'probe' => null]);

    expect($probe->calls)->toBeEmpty();
});

test('the one c grant uses the saved connection and checks it afterwards', function () {
    $executor = grantFakeExecutor();
    $probe = grantFakeProbe(['success' => true, 'message' => 'x', 'details' => ['tables_total' => 4, 'account_write_privileges' => []]]);
    grantStoredSetting();

    $this->actingAs(grantUser('admin'))
        ->postJson(route('one-c.grant'), grantPayload(['host' => 'evil.test', 'database' => 'other', 'port' => 1]))
        ->assertOk()
        ->assertJson(['ok' => true, 'executed_sql' => GRANT_EXPECTED_SQL, 'probe' => ['ok' => true]]);

    expect($executor->calls[0])->toMatchArray(['host' => '10.0.0.5', 'port' => 3307, 'database' => 'trade'])
        ->and($probe->calls)->toHaveCount(1)
        ->and($probe->calls[0]->mysql_password)->toBe(GRANT_READER_SECRET);
});

test('the one c check after the grant is skipped for another account', function () {
    grantFakeExecutor();
    $probe = grantFakeProbe(['success' => true, 'message' => 'x']);
    grantStoredSetting();

    $this->actingAs(grantUser('admin'))
        ->postJson(route('one-c.grant'), grantPayload(['target_username' => 'someone_else']))
        ->assertOk()
        ->assertJson(['ok' => true, 'probe' => null]);

    expect($probe->calls)->toBeEmpty();
});

test('postgres and sql server are refused with a manual sql hint', function (string $driver, string $expectedStart) {
    $executor = grantFakeExecutor();
    $request = DatabaseAccessRequest::factory()->create(['db_driver' => $driver, 'database' => 'trade']);

    $response = $this->actingAs(grantUser('admin'))->postJson(route('db-access.grant', $request), grantPayload())
        ->assertStatus(422)
        ->assertJson(['ok' => false, 'executed_sql' => null]);

    expect($response->json('message'))->toContain('вручную')
        ->and($response->json('grant.sql'))->toStartWith($expectedStart)
        ->and($executor->calls)->toBeEmpty();

    // То же на странице «1С».
    OneCSetting::query()->delete();
    grantStoredSetting(['sql_driver' => $driver]);
    $this->actingAs(grantUser('admin'))->postJson(route('one-c.grant'), grantPayload())->assertStatus(422);
    expect($executor->calls)->toBeEmpty();
})->with([
    'postgres' => ['pgsql', 'GRANT CONNECT ON DATABASE "trade"'],
    'sql server' => ['sqlsrv', 'USE [trade];'],
]);

test('a closed request cannot get grants', function () {
    $executor = grantFakeExecutor();

    $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', DatabaseAccessRequest::factory()->rejected()->create()), grantPayload())
        ->assertStatus(409);

    expect($executor->calls)->toBeEmpty();
});

test('failures are explained in plain words', function (string $code, string $fragment) {
    grantFakeExecutor(['ok' => false, 'code' => $code, 'flushed' => false]);

    $response = $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', DatabaseAccessRequest::factory()->create()), grantPayload())
        ->assertOk()
        ->assertJson(['ok' => false, 'executed_sql' => null]);

    expect($response->json('message'))->toContain($fragment);
})->with([
    ['login_failed', 'логин и пароль'],
    ['no_grant_privilege', 'нет права выдавать'],
    ['unreachable', 'недоступен'],
    ['failed', 'вручную'],
]);

test('a missing account gets a create user template with a placeholder password', function () {
    grantFakeExecutor(['ok' => false, 'code' => 'user_missing', 'flushed' => false]);

    $response = $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', DatabaseAccessRequest::factory()->create()), grantPayload())
        ->assertOk()
        ->assertJson(['ok' => false, 'needs_create_user' => true]);

    expect($response->json('create_user_sql'))->toBe("CREATE USER 'one_c_reader'@'localhost' IDENTIFIED BY '<ПАРОЛЬ>';")
        ->and($response->getContent())->not->toContain(GRANT_ADMIN_SECRET);
});

test('a failed flush does not cancel the grant', function () {
    grantFakeExecutor(['ok' => true, 'code' => 'ok', 'flushed' => false]);

    $this->actingAs(grantUser('admin'))
        ->postJson(route('db-access.grant', DatabaseAccessRequest::factory()->create()), grantPayload())
        ->assertOk()
        ->assertJson(['ok' => true])
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'сбросить кэш'));
});

// ------------------------------------------------------ пароль администратора

test('the admin database password never leaves the call', function () {
    $executor = grantFakeExecutor();
    grantFakeProbe(['success' => true, 'message' => 'x', 'details' => ['tables_total' => 2, 'account_write_privileges' => []]]);
    grantStoredSetting();

    $logged = [];
    $capture = function (...$arguments) use (&$logged): void {
        $logged[] = json_encode($arguments, JSON_UNESCAPED_UNICODE);
    };
    Log::shouldReceive('notice', 'info', 'warning', 'error', 'debug')->andReturnUsing($capture);

    $admin = grantUser('admin');
    $request = DatabaseAccessRequest::factory()->create();
    $responses = [];

    $responses[] = $this->actingAs($admin)->postJson(route('one-c.grant'), grantPayload());
    $responses[] = $this->actingAs($admin)->postJson(route('db-access.grant', $request), grantPayload(['password' => GRANT_READER_SECRET]));
    // Отказ по проверке полей — самый частый путь утечки через старый ввод.
    $responses[] = $this->actingAs($admin)->post(route('db-access.grant', $request), grantPayload(['confirm' => false]));
    $responses[] = $this->actingAs($admin)->post(route('one-c.grant'), grantPayload(['target_username' => 'bad;name']));

    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain(GRANT_ADMIN_SECRET)->not->toContain(GRANT_READER_SECRET);
    }

    expect(json_encode(session()->all()))->not->toContain(GRANT_ADMIN_SECRET)
        ->and(session()->getOldInput('admin_password'))->toBeNull();

    // В журнале — кто, куда, кому и итог.
    $notices = array_values(array_filter($logged, fn (string $entry): bool => str_contains($entry, 'Выдача права чтения')));
    expect($notices)->not->toBeEmpty();

    foreach ($logged as $entry) {
        expect($entry)->not->toContain(GRANT_ADMIN_SECRET)->not->toContain(GRANT_READER_SECRET);
    }

    expect($notices[0])->toContain('"target_user":"one_c_reader"')->toContain('"user_id":'.$admin->getKey())->toContain('"result":"ok"');

    // Единственный, кому пароль передан, — исполнитель, и только на время вызова.
    expect($executor->calls)->toHaveCount(2)
        ->and($executor->calls[0]['adminPassword'])->toBe(GRANT_ADMIN_SECRET);

    // В таблицах приложения его нет.
    foreach (['one_c_settings', 'database_access_requests', 'sessions', 'cache', 'jobs'] as $table) {
        if (Schema::hasTable($table)) {
            expect(json_encode(DB::table($table)->get()))->not->toContain(GRANT_ADMIN_SECRET);
        }
    }
});

// ------------------------------------------------------------------ частота

test('the grant endpoints are throttled', function (string $routeName) {
    grantFakeExecutor();
    grantFakeProbe(['success' => true, 'message' => 'x']);
    grantStoredSetting();
    $admin = grantUser('admin');
    $url = $routeName === 'one-c.grant' ? route($routeName) : route($routeName, DatabaseAccessRequest::factory()->create());

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($admin)->postJson($url, grantPayload())->assertOk();
    }

    $this->actingAs($admin)->postJson($url, grantPayload())->assertStatus(429);
})->with(['one-c.grant', 'db-access.grant']);
