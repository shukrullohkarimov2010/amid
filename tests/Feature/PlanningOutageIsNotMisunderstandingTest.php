<?php

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Analytics\SourceHealth;
use App\Services\Data\ClickHouseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Сбой чтения справочника при разборе вопроса не должен превращаться в «не понял вопрос» или в уточнение.
 *
 * Живой прогон показал: один и тот же вопрос от одной роли в спокойном процессе получал честный отказ по
 * правам, а под нагрузкой — «Что именно показать по «Мандарин»?». Вопрос был понят полностью, не ответил
 * источник, а поиск сущности проглотил отказ и продолжил как «такой сущности нет».
 */
beforeEach(function () {
    Cache::flush();
    app(SourceHealth::class)->begin();
});

test('a source outage while resolving the subject is reported as an outage, not as a misunderstanding', function () {
    Http::fake(fn () => Http::response('Service Unavailable', 503));

    $user = User::factory()->create();
    $user->assignRole('admin');

    $text = app(AgentService::class)->processQuery('выручка категории «Мандарин» за ноябрь', $user)->content;

    expect($text)->not->toContain('Что именно показать')
        ->and($text)->not->toContain('Я не понял')
        ->and($text)->not->toContain('Не совсем понял');
});

test('the same outage is reported the same way on the streaming path', function () {
    Http::fake(fn () => Http::response('Service Unavailable', 503));

    $user = User::factory()->create();
    $user->assignRole('admin');

    $text = '';

    foreach (app(AgentService::class)->streamQuery('выручка категории «Мандарин» за ноябрь', $user) as $chunk) {
        $text .= $chunk;
    }

    expect($text)->not->toContain('Что именно показать')
        ->and($text)->not->toContain('Я не понял')
        ->and($text)->not->toContain('Не совсем понял');
});

test('lookups that fail twice in a row give an honest outage answer, not a guess about the question', function () {
    $requests = 0;

    Http::fake(function () use (&$requests) {
        $requests++;

        return $requests <= 4 ? Http::response('Service Unavailable', 503) : Http::response('');
    });

    $user = User::factory()->create();
    $user->assignRole('admin');

    $text = app(AgentService::class)->processQuery('выручка категории «Мандарин» за ноябрь', $user)->content;

    expect($text)->toContain('Проверить не удалось')
        ->and($text)->toContain('не значит, что данных нет')
        ->and($text)->not->toContain('Не удалось сохранить отбор')
        ->and($text)->not->toContain('Что именно показать');
});

test('one random failure is retried and does not change the meaning of the answer', function () {
    $requests = 0;

    Http::fake(function () use (&$requests) {
        $requests++;

        return $requests === 1 ? Http::response('Service Unavailable', 503) : Http::response('');
    });

    $health = app(SourceHealth::class);
    $health->begin();

    $rows = app(ClickHouseService::class)->readQuery('SELECT 1 AS x FROM analytics.sales LIMIT 1');

    expect($rows)->toBe([])
        ->and($requests)->toBe(2)
        ->and($health->hadFailure())->toBeFalse();
});

test('a timed out query is not retried and is remembered as a timeout', function () {
    $requests = 0;

    Http::fake(function () use (&$requests) {
        $requests++;

        return Http::response('Code: 159. DB::Exception: Timeout exceeded. (TIMEOUT_EXCEEDED)', 500);
    });

    $health = app(SourceHealth::class);
    $health->begin();

    expect(fn () => app(ClickHouseService::class)->readQuery('SELECT 1 AS x FROM analytics.sales LIMIT 1'))
        ->toThrow(DataSourceUnavailableException::class);

    expect($requests)->toBe(1)
        ->and($health->onlyTimeouts())->toBeTrue();
});

test('a failure of the previous question is not carried into the next one', function () {
    $health = app(SourceHealth::class);
    $health->note(DataSourceUnavailableException::clickHouse());

    expect($health->hadFailure())->toBeTrue();

    $health->begin();

    expect($health->hadFailure())->toBeFalse();
});
