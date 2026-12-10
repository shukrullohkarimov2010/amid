<?php

declare(strict_types=1);

use App\Services\Tools\DataDictionaryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Перечень значений обрезается по числу строк. «Сколько категорий» отвечалось числом обрезки («100»), а перечень
 * назывался полным: категорий в витрине больше тысячи.
 */

beforeEach(function (): void {
    Cache::flush();
    config(['testing.distinct_total' => 1135]);

    Http::fake(function (Request $request) {
        if (str_contains($request->body(), 'uniqExact')) {
            return Http::response(json_encode(['total' => config('testing.distinct_total')], JSON_THROW_ON_ERROR));
        }

        return Http::response(implode("\n", array_map(
            static fn (string $name): string => json_encode(['value' => $name, 'rows' => 10], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ['Колы', 'Банан', 'Кефир'],
        )));
    });
});

it('reports the real number of categories and says the shown list is not complete', function (): void {
    $data = app(DataDictionaryTool::class)->execute(['list_values_of' => 'category'])['data'];

    expect($data['count'])->toBe(1135)
        ->and($data['shown'])->toBe(3)
        ->and($data['truncated'])->toBeTrue()
        ->and($data['conclusion'])->toContain('В данных 1135')
        ->and($data['conclusion'])->toContain('НЕ полный перечень')
        ->and($data['conclusion'])->not->toContain('в системе не существует');
});

it('keeps calling the list complete when it is', function (): void {
    config(['testing.distinct_total' => 3]);

    $data = app(DataDictionaryTool::class)->execute(['list_values_of' => 'category'])['data'];

    expect($data['count'])->toBe(3)
        ->and($data['truncated'])->toBeFalse()
        ->and($data['conclusion'])->toContain('Это полный перечень');
});
