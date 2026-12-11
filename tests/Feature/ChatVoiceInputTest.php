<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;

/**
 * Микрофон в чате: кнопка на странице, разрешение браузера и сам модуль голосового ввода.
 */
uses(RefreshDatabase::class);

test('the chat form has a microphone button next to the send button', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/chat')
        ->assertOk()
        ->assertSee('id="mic-button"', false)
        ->assertSee('aria-label="Голосовой ввод"', false)
        ->assertSeeInOrder(['id="mic-button"', 'id="send-button"'], false);
});

test('the microphone is allowed for the site itself while the camera and location stay closed', function (): void {
    $policy = $this->actingAs(User::factory()->create())
        ->get('/chat')
        ->headers->get('Permissions-Policy');

    expect($policy)->toContain('microphone=(self)')
        ->and($policy)->toContain('camera=()')
        ->and($policy)->toContain('geolocation=()');
});

test('the nginx config of the project does not shut the microphone for its own site', function (): void {
    $nginx = file_get_contents(base_path('docker/nginx/default.conf'));

    expect($nginx)->toContain('microphone=(self)')
        ->and($nginx)->not->toContain('microphone=()');
});

test('the voice input module behaves as described', function (): void {
    if (Process::run('node --version')->failed()) {
        $this->markTestSkipped('Node.js не найден: модуль голосового ввода не проверить.');
    }

    $result = Process::path(base_path())->run('node --test "tests/js/*.test.mjs"');

    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
});
