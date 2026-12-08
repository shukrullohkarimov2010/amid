<?php

declare(strict_types=1);

use App\Rules\SecureUrl;
use Illuminate\Support\Facades\Validator;

/*
 * Адрес 1С не может указывать во внутреннюю сеть — какой бы записью он ни был
 * написан.
 *
 * Правило проверяло адрес, разобрав хост как есть. Хост в квадратных скобках
 * («[fd00::1]») не распознавался ни как IP, ни как имя и оставался
 * непроверенным; IPv4 внутри IPv6 («::ffff:10.0.0.5») не сравнивался с
 * диапазонами вовсе; а весь loopback, кроме 127.0.0.1, вообще не считался
 * внутренним. Каждый из этих адресов позволял настроить «1С» так, чтобы
 * сервер ходил по внутренним службам от своего имени.
 */

dataset('internalAddresses', [
    'IPv6 частный в скобках' => ['https://[fd00::1]/hs'],
    'IPv6 локальный в скобках' => ['https://[fe80::1]/hs'],
    'IPv4 внутри IPv6, частный' => ['https://[::ffff:10.0.0.5]/hs'],
    'IPv4 внутри IPv6, метаданные облака' => ['https://[::ffff:169.254.169.254]/hs'],
    'loopback не 127.0.0.1' => ['https://127.0.0.2/hs'],
    'loopback, вся сеть' => ['https://127.1.2.3/hs'],
    'CGNAT' => ['https://100.64.0.1/hs'],
    'метаданные облака' => ['https://169.254.169.254/latest/meta-data'],
    'частная 10.x' => ['https://10.1.2.3/hs'],
    'частная 172.16.x' => ['https://172.16.0.1/hs'],
    'частная 192.168.x' => ['https://192.168.1.10/hs'],
    'нулевая сеть' => ['https://0.0.0.0/hs'],
]);

test('an internal address is refused in every spelling', function (string $url) {
    config(['one-c.allowed_private_ips' => []]);

    $validator = Validator::make(['base_url' => $url], ['base_url' => [new SecureUrl]]);

    expect($validator->fails())->toBeTrue("{$url} прошёл проверку");
})->with('internalAddresses');

test('an address explicitly allowed by the operator still passes', function () {
    config(['one-c.allowed_private_ips' => ['192.168.137.1']]);

    $validator = Validator::make(['base_url' => 'http://192.168.137.1:8314/storeai'], ['base_url' => [new SecureUrl]]);

    expect($validator->passes())->toBeTrue();
});

test('localhost stays usable in the development environment', function () {
    config(['app.env' => 'testing', 'one-c.allowed_private_ips' => []]);

    $validator = Validator::make(['base_url' => 'http://localhost/1c/hs'], ['base_url' => [new SecureUrl]]);

    expect($validator->passes())->toBeTrue();
});
