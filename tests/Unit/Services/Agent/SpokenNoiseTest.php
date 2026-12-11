<?php

declare(strict_types=1);

use App\Services\Agent\SpokenNoise;

/**
 * Слова живой речи снимаются до разбора, а смысл фразы остаётся нетронутым.
 */
it('strips spoken fillers around the question', function (string $spoken, string $expected): void {
    expect(SpokenNoise::strip($spoken))->toBe($expected);
})->with([
    'приставка и вежливость' => ['слушай, скажи пожалуйста, сколько продали за ноябрь', 'сколько продали за ноябрь'],
    'ну вот интересно' => ['ну вот интересно, какая выручка за октябрь?', 'какая выручка за октябрь?'],
    'вежливость в конце' => ['выручка за ноябрь, пожалуйста?', 'выручка за ноябрь?'],
    'если честно в конце' => ['сколько магазинов, если честно?', 'сколько магазинов?'],
    '«вообще» посередине' => ['сколько мы вообще продали за ноябрь', 'сколько мы продали за ноябрь'],
    'хочу узнать' => ['хочу узнать, какая выручка за август', 'какая выручка за август'],
    'слово оканчивается на «р»' => ['слушай, скажи пожалуйста, у какого магазина самая низкая выручка на метр', 'у какого магазина самая низкая выручка на метр'],
]);

it('leaves a question without fillers as it was', function (string $question): void {
    expect(SpokenNoise::strip($question))->toBe($question);
})->with([
    'обычный вопрос' => 'какая выручка за ноябрь?',
    'уточнение с «а»' => 'а за июнь?',
    'слово «вот» внутри слова' => 'сколько товаров на воротах',
]);

it('does not touch a name written in quotes', function (): void {
    expect(SpokenNoise::strip('сколько продали «Ну погоди» за ноябрь'))->toBe('сколько продали «Ну погоди» за ноябрь');
});

it('gives the original back when nothing is left after stripping', function (string $question): void {
    expect(SpokenNoise::strip($question))->toBe($question);
})->with([
    'только приставка' => 'ну',
    'пустая строка' => '',
]);
