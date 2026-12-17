<?php

declare(strict_types=1);

use App\Services\Agent\LanguageChoice;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Явный выбор языка ответа («отвечай по-английски», «на таджикском», «answer in Russian», «ба забони русӣ ҷавоб деҳ»):
 * просьба узнаётся на трёх языках, вырезается из вопроса, а обычный вопрос с названием языка её не вызывает.
 */
test('a request for a language is recognised and cut out of the question', function (string $text, string $language, string $rest) {
    $found = LanguageChoice::in($text);

    expect($found)->not->toBeNull()
        ->and($found['language'])->toBe($language)
        ->and($found['rest'])->toBe($rest)
        ->and($found['only'])->toBe($rest === '');
})->with([
    'ru english with colon' => ['Отвечай по-английски: какая выручка за вчера?', 'en', 'какая выручка за вчера?'],
    'ru english without hyphen' => ['ответь по английски выручка за неделю', 'en', 'выручка за неделю'],
    'ru english spelled out' => ['пиши на английском языке, остатки по складам', 'en', 'остатки по складам'],
    'ru tajik' => ['Отвечай на таджикском: топ 5 товаров', 'tg', 'топ 5 товаров'],
    'ru tajik only' => ['ответь на таджикском языке, пожалуйста', 'tg', ''],
    'ru tajik spoken' => ['говори по-таджикски', 'tg', ''],
    'ru russian' => ['ответь по-русски', 'ru', ''],
    'ru russian after the question part' => ['пожалуйста, на русском отвечай. выручка за неделю', 'ru', 'выручка за неделю'],
    'ru back to the language of the question' => ['отвечай на языке вопроса', 'auto', ''],
    'ru my language' => ['отвечай на моём языке', 'auto', ''],
    'ru bare' => ['на английском', 'en', ''],
    'ru bare with a lead' => ['а теперь по-английски', 'en', ''],
    'ru bare with a conjunction' => ['и на таджикском', 'tg', ''],
    'en answer in tajik' => ['answer in Tajik', 'tg', ''],
    'en reply with a question' => ['reply in Tajik please: revenue yesterday', 'tg', 'revenue yesterday'],
    'en russian' => ['please answer in russian: revenue last week', 'ru', 'revenue last week'],
    'en switch' => ['switch to English', 'en', ''],
    'en write' => ['write in english', 'en', ''],
    'en bare' => ['in English please', 'en', ''],
    'en language of the question' => ['answer in the language of my question', 'auto', ''],
    'tg russian with a question' => ['ба забони русӣ ҷавоб деҳ: даромад дирӯз', 'ru', 'даромад дирӯз'],
    'tg english' => ['бо забони англисӣ нависед', 'en', ''],
    'tg tajik' => ['Лутфан бо забони тоҷикӣ ҷавоб диҳед. даромади дирӯз', 'tg', 'даромади дирӯз'],
    'tg bare' => ['ва ҳоло ба русӣ', 'ru', ''],
]);

test('a question that merely names a language is not a request', function (string $text) {
    expect(LanguageChoice::in($text))->toBeNull();
})->with([
    'ru product name' => ['название товара на русском'],
    'ru translation of a measure' => ['выручка по-английски'],
    'ru plain question' => ['какая выручка за вчера'],
    'ru follow-up by category' => ['а по категориям?'],
    'ru follow-up with a conjunction' => ['и по магазинам'],
    'ru mentions the language inside a question' => ['выручка и на русском'],
    'en plain question' => ['show revenue in english'],
    'en mentions the language' => ['what is the revenue of tajik products'],
    'tg plain question' => ['даромади дирӯз'],
    'ru russian word as a filter' => ['продажи русского сыра'],
]);

test('only the three answer languages are accepted as a stored choice', function (mixed $value, ?string $expected) {
    expect(LanguageChoice::valid($value))->toBe($expected);
})->with([
    ['en', 'en'],
    ['tg', 'tg'],
    ['ru', 'ru'],
    ['auto', null],
    ['de', null],
    ['', null],
    [null, null],
    [5, null],
]);
