<?php

declare(strict_types=1);

use App\Rules\SafeDatabaseHost;
use Illuminate\Support\Facades\Validator;

function safeHostPasses(string $host): bool
{
    return Validator::make(['host' => $host], ['host' => [new SafeDatabaseHost]])->passes();
}

test('ordinary hosts and local addresses pass', function (string $host) {
    expect(safeHostPasses($host))->toBeTrue();
})->with([
    'localhost',
    'LocalHost',
    '127.0.0.1',
    '127.0.0.5',
    '10.0.0.5',
    '192.168.1.10',
    '8.8.8.8',
    'db',
    'db.example.test',
    'db-1.internal.example.com',
    'sql_server.corp',
    'db.example.test.',
    '::1',
    '2001:db8::1',
    'fd00::1',
    '::ffff:10.0.0.5',
]);

test('unsafe or malformed hosts are refused', function (string $host) {
    expect(safeHostPasses($host))->toBeFalse();
})->with([
    'link-local 169.254.169.254' => '169.254.169.254',
    'link-local 169.254.0.1' => '169.254.0.1',
    'нулевой адрес' => '0.0.0.0',
    'сеть «этот хост»' => '0.1.2.3',
    'мультикаст' => '224.0.0.1',
    'мультикаст 239' => '239.255.255.250',
    'широковещательный' => '255.255.255.255',
    'ipv6 link-local' => 'fe80::1',
    'ipv6 link-local верхний' => 'febf::1',
    'ipv6 неопределённый' => '::',
    'ipv6 мультикаст' => 'ff02::1',
    'ipv4 в ipv6 link-local' => '::ffff:169.254.169.254',
    'ipv6 с зоной' => 'fe80::1%eth0',
    'схема' => 'mysql://db.example.test',
    'путь' => 'db.example.test/mydb',
    'обратная косая' => 'db.example.test\\x',
    'порт' => 'db.example.test:3306',
    'порт у ip' => '10.0.0.5:3306',
    'ipv6 в скобках' => '[::1]',
    'логин в адресе' => 'user@db.example.test',
    'пробел' => 'db example',
    'пробел по краям' => ' db.example.test',
    'перевод строки' => "db.example.test\n",
    'запрос' => 'db.example.test?x=1',
    'точка с запятой' => 'db;host=evil',
    'пустая метка' => 'db..example',
    'дефис в начале' => '-db.example',
    'число вместо адреса' => '2852039166',
    'шестнадцатеричная запись' => '0xa9fea9fe',
    'сокращённый ipv4' => '127.1',
    'неверный ipv4' => '999.1.1.1',
    'слишком длинное имя' => str_repeat('a', 64).'.test',
]);

test('a non string value is refused', function () {
    expect(Validator::make(['host' => ['x']], ['host' => [new SafeDatabaseHost]])->passes())->toBeFalse();
});

test('an empty allow list means no restriction beyond the bans', function () {
    config(['one-c.sql_allowed_hosts' => []]);

    expect(safeHostPasses('anything.example.test'))->toBeTrue()
        ->and(safeHostPasses('169.254.1.1'))->toBeFalse();
});

test('an allow list restricts hosts to exact names and masks', function () {
    config(['one-c.sql_allowed_hosts' => ['db.corp.test', '*.internal.test', '10.1.2.3']]);

    expect(safeHostPasses('db.corp.test'))->toBeTrue()
        ->and(safeHostPasses('DB.CORP.TEST'))->toBeTrue()
        ->and(safeHostPasses('10.1.2.3'))->toBeTrue()
        ->and(safeHostPasses('sales.internal.test'))->toBeTrue()
        ->and(safeHostPasses('a.b.internal.test'))->toBeTrue()
        ->and(safeHostPasses('internal.test'))->toBeFalse()
        ->and(safeHostPasses('evilinternal.test'))->toBeFalse()
        ->and(safeHostPasses('other.corp.test'))->toBeFalse()
        ->and(safeHostPasses('10.1.2.4'))->toBeFalse()
        ->and(safeHostPasses('localhost'))->toBeFalse();
});

test('an allow list given as csv text works and never lifts the bans', function () {
    config(['one-c.sql_allowed_hosts' => 'db.corp.test, 169.254.169.254 ,*.lan']);

    expect(safeHostPasses('db.corp.test'))->toBeTrue()
        ->and(safeHostPasses('x.lan'))->toBeTrue()
        ->and(safeHostPasses('169.254.169.254'))->toBeFalse();
});

test('the allow list is read from the environment as csv', function () {
    $config = require base_path('config/one-c.php');

    expect($config['sql_allowed_hosts'])->toBe([])
        ->and($config['sql_allowed_hosts'])->toBeArray();
});
