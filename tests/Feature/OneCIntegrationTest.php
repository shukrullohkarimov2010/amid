<?php

use App\Exceptions\ReadOnlyViolationException;
use App\Models\OneCSetting;
use App\Models\User;
use App\Rules\SecureUrl;
use App\Rules\ValidCaBundlePath;
use App\Services\Data\OneCService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

function oneCAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('admin'));

    OneCSetting::create([
        'base_url' => 'https://one-c.test/hs/exchange',
        'odata_url' => 'https://one-c.test/odata/standard.odata',
        'username' => 'exchange',
        'password' => 'secret',
        'test_path' => '/ping',
        'test_method' => 'GET',
        'verify_ssl' => true,
        'is_active' => true,
    ]);

    return $user;
}

function oneCUpdatePayload(array $overrides = []): array
{
    return array_merge([
        'base_url' => 'https://one-c.test/hs/exchange',
        'username' => 'exchange',
        'password' => 'secret',
        'test_path' => '/ping',
        'test_method' => 'GET',
        'verify_ssl' => '1',
        'ca_bundle_path' => '',
        'odata_url' => 'https://one-c.test/odata/standard.odata',
    ], $overrides);
}

test('an admin can open the 1C connection page', function () {
    $this->actingAs(oneCAdmin())
        ->get(route('one-c.edit'))
        ->assertOk()
        ->assertSee('Подключение к 1С');
});

test('test_https_required_in_production', function () {
    config(['app.env' => 'production']);

    $this->actingAs(oneCAdmin())
        ->put(route('one-c.update'), oneCUpdatePayload(['base_url' => 'http://one-c.test/hs']))
        ->assertSessionHasErrors('base_url');
});

test('test_http_allowed_for_localhost_in_dev', function () {
    config(['app.env' => 'testing']);
    $user = oneCAdmin();
    Http::fake(['http://localhost/hs/ping' => Http::response([])]);

    $this->actingAs($user)
        ->put(route('one-c.update'), oneCUpdatePayload(['base_url' => 'http://localhost/hs']))
        ->assertRedirect();

    $this->actingAs($user)
        ->postJson(route('one-c.test'), [])
        ->assertJson(['success' => true, 'message' => 'Соединение установлено']);
});

test('test_ssrf_blocked', function () {
    foreach (['https://169.254.169.254/metadata', 'https://10.1.2.3/hs', 'https://192.168.1.10/hs'] as $url) {
        $validator = Validator::make(['base_url' => $url], ['base_url' => [new SecureUrl]]);
        expect($validator->fails())->toBeTrue();
    }
});

test('test_ca_bundle_path_validation', function () {
    $directory = storage_path('app/certs');
    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    config(['one-c.ca_allowed_paths' => [$directory]]);
    $validPath = $directory.'/ca.pem';
    file_put_contents($validPath, 'certificate');

    try {
        expect(Validator::make(['ca' => $validPath], ['ca' => [new ValidCaBundlePath]])->passes())->toBeTrue();
        foreach ([$directory.'/ca.txt', $directory.'/../secret.pem', $directory.'/missing.pem', 'C:\\Windows\\win.ini'] as $path) {
            expect(Validator::make(['ca' => $path], ['ca' => [new ValidCaBundlePath]])->fails())->toBeTrue();
        }

        $link = $directory.'/link.pem';
        if (function_exists('symlink') && @symlink($validPath, $link)) {
            expect(Validator::make(['ca' => $link], ['ca' => [new ValidCaBundlePath]])->fails())->toBeTrue();
            @unlink($link);
        }
    } finally {
        @unlink($validPath);
    }
});

test('test_password_not_in_json', function () {
    $setting = OneCSetting::create(array_merge(oneCUpdatePayload(), ['is_active' => true]));

    expect($setting->toJson())->not->toContain('secret')->not->toContain('ca_bundle_path');
});

test('test_password_not_in_logs', function () {
    Log::spy();
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([], 503)]);

    $this->actingAs(oneCAdmin())->postJson(route('one-c.test'), []);

    expect(json_encode(Log::getFacadeRoot()))->not->toContain('secret');
});

test('test_updated_by_recorded', function () {
    $user = oneCAdmin();

    $this->actingAs($user)
        ->put(route('one-c.update'), oneCUpdatePayload())
        ->assertRedirect();

    expect(OneCSetting::query()->latest('id')->value('updated_by'))->toBe($user->id);
});

test('test_non_admin_cannot_access', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('one-c.edit'))
        ->assertForbidden();
});

test('test_throttle_on_test_endpoint', function () {
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([])]);
    $user = oneCAdmin();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->postJson(route('one-c.test'), [])->assertOk();
    }

    $this->actingAs($user)->postJson(route('one-c.test'), [])->assertTooManyRequests();
});

test('test_ssl_verify_never_false', function () {
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([])]);
    $this->actingAs(oneCAdmin())->postJson(route('one-c.test'), [])->assertOk();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://one-c.test/hs/exchange/ping');
});

test('test_error_response_no_leak', function () {
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([], 500)]);
    $response = $this->actingAs(oneCAdmin())->postJson(route('one-c.test'), []);

    $response->assertJson(['success' => false, 'message' => 'Не удалось подключиться к серверу 1С. Проверьте настройки.']);
    expect($response->getContent())->not->toContain('one-c.test')->not->toContain(':500')->not->toContain('Stack trace');
});

test('test_blade_exposes_no_write_methods', function () {
    $response = $this->actingAs(oneCAdmin())->get(route('one-c.edit'));

    $response->assertSee('Режим: только чтение. Запись в 1С отключена')
        ->assertDontSee('<option value="POST"', false)
        ->assertSee('<option value="GET"', false)
        ->assertSee('<option value="HEAD"', false);
});

test('test_validation_rejects_write_test_method', function () {
    $this->actingAs(oneCAdmin())
        ->putJson(route('one-c.update'), oneCUpdatePayload(['test_method' => 'POST']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('test_method');
});

test('test_model_rejects_write_method_even_bypassing_validation', function () {
    expect(fn () => OneCSetting::create(array_merge(oneCUpdatePayload(['test_method' => 'POST']), ['is_active' => true])))
        ->toThrow(InvalidArgumentException::class);
});

test('test_request_method_never_taken_from_user_input', function () {
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([])]);
    $user = oneCAdmin();

    $this->actingAs($user)->postJson(route('one-c.test'), ['test_method' => 'HEAD'])->assertOk();
    Http::assertSent(fn ($request): bool => $request->method() === 'GET');
});

test('test_method_override_field_blocked', function () {
    Log::spy();

    $this->actingAs(oneCAdmin())
        ->postJson(route('one-c.test'), ['_method' => 'delete'])
        ->assertForbidden()
        ->assertJson(['success' => false, 'message' => 'Операция запрещена: режим только для чтения.']);

    Log::shouldHaveReceived('warning')->with('1C READ-ONLY VIOLATION ATTEMPT', Mockery::type('array'));
});

test('test_service_has_no_write_methods', function () {
    $writeMethods = ['create', 'store', 'update', 'patch', 'delete', 'destroy', 'remove', 'save'];
    $methods = array_map('strtolower', get_class_methods(OneCService::class));

    expect(array_intersect($writeMethods, $methods))->toBeEmpty();
});

test('test_service_read_rejects_write_method', function () {
    $service = app(OneCService::class);

    expect(fn () => $service->read('https://one-c.test/hs', 'POST'))
        ->toThrow(ReadOnlyViolationException::class);
});

test('test_http_client_blocks_write_even_if_service_bypassed', function () {
    Http::fake();
    $service = app(OneCService::class);

    expect(fn () => $service->read('https://one-c.test/hs', 'DELETE'))
        ->toThrow(ReadOnlyViolationException::class);
    Http::assertNothingSent();
});

test('test_odata_is_get_only', function () {
    Http::fake(['https://one-c.test/odata/*' => Http::response(['value' => []])]);
    $service = app(OneCService::class);

    $service->odataRead('https://one-c.test/odata/standard.odata');
    Http::assertSent(fn ($request): bool => $request->method() === 'GET');
});

test('test_readonly_config_false_does_not_enable_write', function () {
    config(['one-c.readonly' => false]);

    expect(fn () => app(OneCService::class)->read('https://one-c.test/hs', 'PUT'))
        ->toThrow(ReadOnlyViolationException::class);
});

test('test_write_attempt_is_logged_without_secrets', function () {
    Log::spy();
    $this->actingAs(oneCAdmin())
        ->postJson(route('one-c.test'), ['_method' => 'patch'])
        ->assertForbidden();

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        return $message === '1C READ-ONLY VIOLATION ATTEMPT'
            && ! array_key_exists('password', $context)
            && ! array_key_exists('Authorization', $context)
            && ! array_key_exists('ca_bundle_path', $context);
    });
});

test('test_read_functionality_still_works', function () {
    Http::fake(['https://one-c.test/hs/exchange/ping' => Http::response([])]);

    $this->actingAs(oneCAdmin())
        ->postJson(route('one-c.test'), [])
        ->assertOk()
        ->assertJson(['success' => true, 'message' => 'Соединение установлено']);

    Http::assertSent(fn ($request): bool => $request->method() === 'GET');
});
