<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

/*
 * Радар показывал только сетку и подписи: ряды рисовались без обводки, точек и заливки.
 * Подсказки радара и круговых диаграмм при этом писали «не число».
 * Правила выполняются под Node: поиск по тексту не отличил бы видимый ряд от невидимого.
 */

function evaluateRadarModule(string $expression): mixed
{
    if (! Process::run(['node', '--version'])->successful()) {
        test()->markTestSkipped('Node не найден — выполнить модуль нечем.');
    }

    $module = 'file:///'.ltrim(str_replace('\\', '/', base_path('resources/js/ai-radar.js')), '/');
    $result = Process::run([
        'node',
        '--input-type=module',
        '-e',
        "import * as radar from '{$module}'; console.log(JSON.stringify({$expression}));",
    ]);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode(trim($result->output()), true);
}

it('draws a radar series with an outline, points and a fill', function () {
    $series = evaluateRadarModule(
        "radar.radarDataset({label: 'revenue', data: [3, 2, 1]}, {line: '#347f24', fill: 'rgba(52, 127, 36, 0.10)'}, '#ffffff')",
    );

    expect($series['data'])->toBe([3, 2, 1])
        ->and($series['borderColor'])->toBe('#347f24')
        ->and($series['borderWidth'])->toBeGreaterThan(0)
        ->and($series['pointRadius'])->toBeGreaterThan(0)
        ->and($series['fill'])->toBeTrue()
        ->and($series['backgroundColor'])->toBe('rgba(52, 127, 36, 0.10)');
});

it('reads the hovered value from every chart shape', function () {
    $values = evaluateRadarModule(
        '[radar.parsedValue(5), radar.parsedValue({r: 7}), radar.parsedValue({r: 0}),'
        .' radar.parsedValue({x: 1, y: 9}), radar.parsedValue({x: 11, y: 1}, true)]',
    );

    expect($values)->toBe([5, 7, 0, 9, 11]);
});

it('is what the chart widgets actually use', function () {
    $widgets = (string) file_get_contents(base_path('resources/js/ai-widgets.js'));

    expect($widgets)->toContain('return radarDataset(dataset, c, theme().surface);')
        ->toContain('parsedValue(item.parsed, spec.horizontal)');
});
